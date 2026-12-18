<?php

namespace go\modules\community\documentserver\agent;

use go\modules\community\documentserver\model\Audit;
use go\modules\community\documentserver\model\Author;
use go\modules\community\documentserver\model\Document;
use go\modules\community\documentserver\model\DocumentAgentJob;
use go\modules\community\documentserver\model\DocumentInvite;
use go\modules\community\documentserver\model\EditSession;
use go\modules\community\documentserver\model\Settings;
use go\modules\community\documentserver\Module;
use go\modules\community\documentserver\service\DocumentService;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;

/**
 * Lets the AI assistant of a user read and change a text document
 *
 * The assistant works on behalf of the user. Where the work is done depends on who has the document open:
 *
 * 1. The user: in the user's own editor, by the editor plugin. That's the live document, and the changes reach the
 *    other people in the document at once.
 * 2. Nobody: with the Document Builder of the document server, on the stored file.
 * 3. Only other people: refused. The assistant can't change a document that only others are working in.
 *
 * Every change is a tracked change with the assistant as author, and every comment has the assistant as author. The
 * assistant never gets more than the user may do with the file. Every call is logged in the {@see Audit} log.
 */
class AgentService
{
	/**
	 * Editor types, see {@see Document::getDocumentType()}
	 */
	public const WORD = 'word';
	public const CELL = 'cell';
	public const SLIDE = 'slide';

	/**
	 * Seconds that a call waits for the editor of the user
	 */
	public const TAB_TIMEOUT = DocumentAgentJob::TIMEOUT;

	/**
	 * Entity name of a document in the active item of the web client, with the id {fileId}. The editor sets it, so an
	 * assistant finds the document the user works in with get_active_item. See {@see \go\core\util\ActiveItem}.
	 */
	public const ACTIVE_ITEM_ENTITY = 'Document';

	/**
	 * Seconds without activity after which an open editing session that nobody is connected to counts as closed
	 */
	private const IDLE_SESSION = 300;

	/**
	 * Seconds that a lock of the editor lasts, see {@see \GO\Files\Model\File::lock()}
	 */
	private const EDITOR_LOCK_LENGTH = 1800;

	/**
	 * Seconds after which an unfinished job of a file no longer blocks a new one
	 */
	private const STALE_JOB = 60;

	/**
	 * The plugin of the editor, see plugin/assistant
	 */
	public const PLUGIN_GUID = 'asc.{8c2b9a3e-6d1f-4f7a-9c55-3a0e7d2b1f60}';

	/**
	 * Whether the AI assistant of the current user can work in documents: the MCP module is available, the user may use
	 * it, and the editor allows plugins
	 */
	public static function isAvailable(): bool
	{
		return \go\modules\community\mcp\Module::get()->isAvailable()
			&& \go\core\model\Module::isAvailableFor('community', 'mcp')
			&& Settings::get()->customizationPlugins;
	}

	/**
	 * The "plugins" of the editor config of a user, to let the assistant work in their editor
	 */
	public static function editorPlugins(): array
	{
		return [
			'autostart' => [self::PLUGIN_GUID],
			'pluginsData' => [go()->getAuthState()->getPageUrl() . '/community/documentserver/assistant/config.json']
		];
	}

	/**
	 * Absolute URL of the folder of this module, with the host of the request, so the plugin has the origin of the
	 * editor page
	 */
	public static function moduleUrl(): string
	{
		return preg_replace('#/api/page\.php$#', '', go()->getAuthState()->getPageUrl()) . '/go/modules/community/documentserver/';
	}

	/**
	 * @param int $userId The user the assistant works for
	 * @param int|null $keyId The MCP key of the assistant
	 * @param string $name The name of the assistant, like the name of the MCP key
	 */
	public function __construct(
		private readonly int $userId,
		private readonly ?int $keyId,
		private readonly string $name
	) {
	}

	/**
	 * The editor user id of the assistant
	 */
	public function authorId(): string
	{
		return Author::agent($this->keyId ?? 0, $this->userId);
	}

	/**
	 * The name of the assistant in the document: "<name> (for <user>)", so it's clear on whose behalf it works
	 */
	public function label(): string
	{
		$user = \go\core\model\User::findById($this->userId, ['id', 'displayName']);
		$name = trim(preg_replace('/[\p{C}]+/u', ' ', $this->name) ?? '');
		if ($name === '') {
			$name = 'Assistant';
		}
		return mb_substr($name, 0, 80) . ' (for ' . ($user ? $user->displayName : '?') . ')';
	}

	/**
	 * Read a document: for a text document its text as Markdown, its elements with their index, comments and tracked
	 * changes; for a spreadsheet the cells of a range and the comments; for a presentation the text of the slides,
	 * their notes and the comments
	 *
	 * @param string $editor The editor type that the file must have: word, cell or slide
	 * @param array[] $options For a spreadsheet the range to read, from {@see SpreadsheetOperations::read()}
	 * @throws AgentError
	 */
	public function read(FileInfo $file, string $editor = self::WORD, array $options = []): array
	{
		$this->checkFile($file, false, $editor);
		return $this->run($file, DocumentAgentJob::KIND_READ, $editor === self::CELL ? $options : []);
	}

	/**
	 * Change a document or comment on it
	 *
	 * @param array $operations From the AI client, see {@see Operations}, {@see SpreadsheetOperations} and
	 *   {@see PresentationOperations}
	 * @param string $editor The editor type that the file must have: word, cell or slide
	 * @throws AgentError
	 */
	public function edit(FileInfo $file, array $operations, string $editor = self::WORD): array
	{
		try {
			$operations = match ($editor) {
				self::CELL => SpreadsheetOperations::check($operations),
				self::SLIDE => PresentationOperations::check($operations),
				default => Operations::check($operations),
			};
		} catch (\InvalidArgumentException $e) {
			throw new AgentError($e->getMessage());
		}

		$this->checkFile($file, true, $editor);

		try {
			$operations = Images::resolve($operations, $this->userId);
		} catch (AgentError $e) {
			$this->refuse((int) $file->id, ['kind' => DocumentAgentJob::KIND_EDIT], 'image', $e->getMessage());
			throw $e;
		}

		return $this->run($file, DocumentAgentJob::KIND_EDIT, $operations);
	}

	/**
	 * Check that the user may read or change the file in the editor
	 *
	 * @throws AgentError
	 */
	private function checkFile(FileInfo $file, bool $change, string $editor): void
	{
		$fileId = (int) $file->id;
		$audit = ['kind' => $change ? DocumentAgentJob::KIND_EDIT : DocumentAgentJob::KIND_READ];

		if (Document::getDocumentType($file) !== $editor) {
			$this->refuse($fileId, $audit, 'not a ' . $editor . ' document');
			throw new AgentError(match ($editor) {
				self::CELL => '"' . $file->name . '" isn\'t a spreadsheet',
				self::SLIDE => '"' . $file->name . '" isn\'t a presentation',
				default => 'Only text documents are supported, not "' . $file->name . '"',
			} . '. Use document_read for text documents, spreadsheet_read for spreadsheets and presentation_read for presentations.');
		}

		$max = DocumentInvite::maxPermission($fileId, $this->userId);
		if ($max === null) {
			$this->refuse($fileId, $audit, 'no permission');
			throw new AgentError('File ' . $file->id . ' wasn\'t found');
		}

		if (!$change) {
			return;
		}

		if ($max !== DocumentInvite::PERMISSION_EDIT) {
			$this->refuse($fileId, $audit, 'read only');
			throw new AgentError('You may not change "' . $file->name . '" in the editor');
		}
		if ($file->isLockedForCurrentUser() && $file->lock->id !== Module::LOCK_ID) {
			$this->refuse($fileId, $audit, 'locked');
			throw new AgentError('"' . $file->name . '" is locked by someone, so it can\'t be changed now');
		}
	}

	/**
	 * Who has the document open, from the callbacks of the document server or its answer to "info"
	 *
	 * @return array{0: ?EditSession, 1: string[]} The open session and the editor user ids in it
	 */
	private function openSession(int $fileId): array
	{
		$session = EditSession::findOpen($fileId);
		if (!$session) {
			return [null, []];
		}

		// The document server tells who connects and disconnects with a callback
		$users = $session->getConnectedUsers();
		try {
			// Euro-Office also names them in the answer. ONLYOFFICE answers error 1, "no document with this key", while
			// the document is open, so that doesn't mean it's closed.
			$info = $this->documentServerInfo($session->docKey);
			if ($info['error'] === 0 && isset($info['users']) && is_array($info['users'])) {
				$users = array_values(array_filter($info['users'], 'is_string'));
			}
		} catch (\Exception $e) {
			// Use the users of the callbacks
		}

		return [$session, $users];
	}

	/**
	 * Ask the document server who is in a document
	 *
	 * @return array The answer of the "info" command, with "error" 0 and "users", or "error" 1 when it isn't open
	 * @throws \Exception When the document server can't be reached
	 */
	protected function documentServerInfo(string $docKey): array
	{
		return (new DocumentService())->command('info', ['key' => $docKey]);
	}

	/**
	 * @throws AgentError
	 */
	private function run(FileInfo $file, string $kind, array $operations): array
	{
		$fileId = (int) $file->id;
		$audit = ['kind' => $kind, 'operations' => count($operations)];

		[$session, $users] = $this->openSession($fileId);
		if (in_array((string) $this->userId, $users, true)) {
			return $this->runInTab($file, $kind, $operations, $session, $audit);
		}

		if (!empty($users)) {
			$this->refuse($fileId, $audit, 'open by others');
			throw new AgentError('This document is open in the editor by other people. Open it yourself, or try again when it\'s closed.');
		}

		if (!$this->isClosed($file, $session)) {
			$this->refuse($fileId, $audit, 'closing');
			throw new AgentError('"' . $file->name . '" was just closed in the editor, which may still be saving it. Try again in a few minutes, or open it in the editor of GroupOffice.');
		}

		return $this->runWithBuilder($file, $kind, $operations, $session, $audit);
	}

	/**
	 * Whether nobody works in the file in the editor, so the Document Builder may change it
	 *
	 * Nobody is connected to it, and nothing happened in its session for a while: after the last person leaves, the
	 * document server saves the document after some seconds.
	 */
	private function isClosed(FileInfo $file, ?EditSession $session): bool
	{
		if ($session && $session->lastActivityAt() > new \DateTime('-' . self::IDLE_SESSION . ' seconds')) {
			return false;
		}

		// The editor locks the file while people work in it
		try {
			$lock = FilesService::system()->getFile($file->id)->lock;
		} catch (\go\core\exception\NotFound) {
			return false;
		}
		if ($lock && $lock->id === Module::LOCK_ID) {
			return false;
		}

		// The editor keeps a lock that the user set with "Lock" in the menu. Then the session tells: the document server
		// closes it when it saved the document. Just as the lock of the editor, it counts for as long as that lock lasts.
		return !($lock && $lock->isUserLock() && $session && $session->lastActivityAt() > new \DateTime('-' . self::EDITOR_LOCK_LENGTH . ' seconds'));
	}

	/**
	 * Do the job on the stored file with the Document Builder
	 *
	 * @throws AgentError
	 */
	private function runWithBuilder(FileInfo $file, string $kind, array $operations, ?EditSession $session, array $audit): array
	{
		$fileId = (int) $file->id;
		$audit['path'] = DocumentAgentJob::PATH_BUILDER;
		$action = $kind === DocumentAgentJob::KIND_READ ? Audit::AGENT_READ : Audit::AGENT_EDIT;

		$this->checkBusy($fileId);

		$job = DocumentAgentJob::make($fileId, $this->userId, $this->keyId, $this->authorId(), $this->label(), $kind, $operations, DocumentAgentJob::PATH_BUILDER, $session ? $session->id : null);
		$job->status = DocumentAgentJob::STATUS_RUNNING;
		if (!$job->save()) {
			throw new AgentError('The job couldn\'t be started');
		}
		$audit['job'] = (int) $job->id;

		try {
			$result = $this->builderJob()->run($file, $job, function () use ($fileId, $file): bool {
				[$session, $users] = $this->openSession($fileId);
				return empty($users) && $this->isClosed($file, $session);
			});
		} catch (AgentError $e) {
			DocumentAgentJob::finish((int) $job->id, ['ok' => false, 'error' => $e->getMessage()]);
			Audit::log($action, $fileId, null, $this->authorId(), $audit + ['status' => DocumentAgentJob::STATUS_FAILED, 'error' => mb_substr($e->getMessage(), 0, 500)]);
			throw $e;
		}

		DocumentAgentJob::finish((int) $job->id, $result);
		$audit['status'] = !empty($result['ok']) ? DocumentAgentJob::STATUS_DONE : DocumentAgentJob::STATUS_FAILED;
		$audit['applied'] = $result['applied'] ?? null;
		$audit['saved'] = !empty($result['saved']);
		if (isset($result['error'])) {
			$audit['error'] = mb_substr((string) $result['error'], 0, 500);
		}
		Audit::log($action, $fileId, null, $this->authorId(), $audit);

		if (empty($result['ok'])) {
			$error = is_string($result['error'] ?? null) ? $result['error'] : 'The document server couldn\'t do it.';
			throw new AgentError($error . ($kind === DocumentAgentJob::KIND_EDIT ? ' Nothing was changed.' : ''));
		}

		if ($kind === DocumentAgentJob::KIND_READ) {
			return ['fileId' => (string) $fileId, 'name' => $file->name, 'source' => 'file'] + (is_array($result['data'] ?? null) ? $result['data'] : []);
		}

		return [
			'fileId' => (string) $fileId,
			'applied' => (int) ($result['applied'] ?? 0),
			'message' => Operations::changeContent($operations)
				? 'Nobody had the document open, so the changes are saved in a new version of the file, as tracked changes by "' . $job->label . '". The user can accept or reject them.'
				: 'Nobody had the document open, so the comments are saved in a new version of the file, by "' . $job->label . '".'
		];
	}

	/**
	 * Does jobs with the Document Builder
	 */
	protected function builderJob(): BuilderJob
	{
		return new BuilderJob();
	}

	/**
	 * Let the editor of the user do the job, and wait for it
	 *
	 * @throws AgentError
	 */
	private function runInTab(FileInfo $file, string $kind, array $operations, EditSession $session, array $audit): array
	{
		$fileId = (int) $file->id;
		$audit['path'] = DocumentAgentJob::PATH_TAB;

		if (!Settings::get()->customizationPlugins) {
			$this->refuse($fileId, $audit, 'plugins disabled');
			throw new AgentError('The administrator turned off plugins in the editor, so the assistant can\'t work in the document.');
		}

		$this->checkBusy($fileId);

		$job = DocumentAgentJob::make($fileId, $this->userId, $this->keyId, $this->authorId(), $this->label(), $kind, $operations, DocumentAgentJob::PATH_TAB, $session->id);
		if (!$job->save()) {
			throw new AgentError('The job couldn\'t be started');
		}

		$job = $this->wait((int) $job->id);
		$result = $job->getResult();

		$audit['job'] = (int) $job->id;
		$audit['status'] = $job->status;
		$action = $kind === DocumentAgentJob::KIND_READ ? Audit::AGENT_READ : Audit::AGENT_EDIT;

		if ($job->status === DocumentAgentJob::STATUS_EXPIRED) {
			Audit::log($action, $fileId, null, $this->authorId(), $audit);
			throw new AgentError('The editor didn\'t respond in time. ' . ($kind === DocumentAgentJob::KIND_EDIT
				? 'Read the document before you try again: the changes may have been made.'
				: 'Make sure the document is open in the editor, then try again.'));
		}

		$audit['applied'] = $result['applied'] ?? null;
		if (isset($result['error'])) {
			$audit['error'] = mb_substr((string) $result['error'], 0, 500);
		}
		Audit::log($action, $fileId, null, $this->authorId(), $audit);

		if (empty($result['ok'])) {
			$error = is_string($result['error'] ?? null) ? $result['error'] : 'The editor couldn\'t do it';
			if (!empty($result['applied'])) {
				$error .= ' The first ' . (int) $result['applied'] . ' operations were made.';
			}
			throw new AgentError($error);
		}

		if ($kind === DocumentAgentJob::KIND_READ) {
			return ['fileId' => (string) $fileId, 'name' => $file->name, 'source' => 'editor'] + (is_array($result['data'] ?? null) ? $result['data'] : []);
		}

		return [
			'fileId' => (string) $fileId,
			'applied' => (int) ($result['applied'] ?? 0),
			'message' => Operations::changeContent($operations)
				? 'The changes are tracked changes by "' . $job->label . '". The user can accept or reject them.'
				: 'The comments are by "' . $job->label . '".'
		];
	}

	/**
	 * Only one job per file at a time
	 *
	 * @throws AgentError
	 */
	private function checkBusy(int $fileId): void
	{
		$unfinished = DocumentAgentJob::findUnfinished($fileId);
		if (!$unfinished) {
			return;
		}

		if ($unfinished->createdAt > (new \DateTime())->modify('-' . self::STALE_JOB . ' seconds')) {
			throw new AgentError('An assistant is already working in this document. Try again in a moment.');
		}
		DocumentAgentJob::expire((int) $unfinished->id);
	}

	/**
	 * Wait until the job is finished, or expire it
	 */
	protected function wait(int $id): DocumentAgentJob
	{
		// The request must outlive the wait
		set_time_limit(self::TAB_TIMEOUT + 30);
		$until = microtime(true) + self::TAB_TIMEOUT;
		while (microtime(true) < $until) {
			$status = go()->getDbConnection()->selectSingleValue('status')->from('documentserver_agent_job')->where(['id' => $id])->single();
			if (in_array($status, [DocumentAgentJob::STATUS_DONE, DocumentAgentJob::STATUS_FAILED, DocumentAgentJob::STATUS_EXPIRED], true)) {
				return DocumentAgentJob::findById($id);
			}
			usleep(250000);
		}

		DocumentAgentJob::expire($id);
		return DocumentAgentJob::findById($id);
	}

	private function refuse(int $fileId, array $audit, string $reason, ?string $error = null): void
	{
		if (isset($error)) {
			$audit['error'] = mb_substr($error, 0, 500);
		}
		Audit::log(Audit::AGENT_REFUSED, $fileId, null, $this->authorId(), $audit + ['reason' => $reason]);
	}
}
