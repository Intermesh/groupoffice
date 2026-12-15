<?php

namespace go\modules\community\documentserver\model;

use go\core\jmap\Entity;
use go\core\model\Acl;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;

/**
 * Work of a user's AI assistant in a document: reading it, or changes and comments
 *
 * The assistant works on behalf of the user who authorised it. When the user has the document open, the job is done
 * in the user's own editor: the editor page claims it ({@see claim()}), the editor plugin makes the changes, and the
 * page stores the result ({@see complete()}). Only the user of the job can see and do that.
 *
 * Jobs are only created on the server, see {@see \go\modules\community\documentserver\agent\AgentService}.
 */
class DocumentAgentJob extends Entity
{
	public const KIND_READ = 'read';
	public const KIND_EDIT = 'edit';

	/**
	 * Done in the user's editor
	 */
	public const PATH_TAB = 'tab';

	/**
	 * Done with the Document Builder of the document server, when nobody has the document open
	 */
	public const PATH_BUILDER = 'builder';

	public const STATUS_PENDING = 'pending';
	public const STATUS_RUNNING = 'running';
	public const STATUS_DONE = 'done';
	public const STATUS_FAILED = 'failed';
	public const STATUS_EXPIRED = 'expired';

	/**
	 * Seconds that the server waits for the editor of the user to do a job
	 */
	public const TIMEOUT = 30;

	/**
	 * A tab doesn't claim a job with less time left than this, in seconds. It would make the changes after the server
	 * told the assistant that they weren't made.
	 */
	private const MIN_TIME_LEFT = 5;

	/**
	 * Maximum size of the result that a tab stores, in bytes
	 */
	public const MAX_RESULT_SIZE = 2 * 1024 * 1024;

	public ?string $id;

	public string $fileId;

	public string $userId;

	/**
	 * The MCP key the assistant used
	 */
	public ?string $keyId = null;

	/**
	 * The editor session, see {@see EditSession}
	 */
	public ?string $sessionId = null;

	/**
	 * The editor user id of the assistant, see {@see Author::agent()}
	 */
	public string $authorId;

	/**
	 * The name of the assistant in the document, like "Claude (for John Doe)"
	 */
	public string $label;

	public string $path = self::PATH_TAB;

	/**
	 * JSON: {"kind": "read"|"edit", "operations": [...]}
	 */
	protected string $operations;

	public string $status = self::STATUS_PENDING;

	/**
	 * JSON result of the editor
	 */
	protected ?string $result = null;

	/**
	 * Whether the job changed the content, not only comments
	 */
	public bool $changesDocument = false;

	protected ?string $tabId = null;

	public ?DateTime $createdAt;

	public ?DateTime $modifiedAt;

	public ?DateTime $finishedAt = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('documentserver_agent_job', 'daj');
	}

	/**
	 * Only the user of a job finds it
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		$query->andWhere('daj.userId', '=', (int) ($userId ?? go()->getUserId()));
		return $query;
	}

	/**
	 * Only the user of a job may see it. Nobody can change it through the API: see {@see claim()} and
	 * {@see complete()}.
	 */
	protected function internalGetPermissionLevel(): int
	{
		return isset($this->userId) && (int) $this->userId === (int) go()->getUserId() ? Acl::LEVEL_READ : 0;
	}

	/**
	 * Make a job
	 *
	 * @param string $kind KIND_READ or KIND_EDIT
	 * @param array $operations Checked operations, see {@see \go\modules\community\documentserver\agent\Operations}
	 */
	public static function make(int $fileId, int $userId, ?int $keyId, string $authorId, string $label, string $kind, array $operations, string $path = self::PATH_TAB, ?int $sessionId = null): self
	{
		$job = new self();
		$job->sessionId = isset($sessionId) ? (string) $sessionId : null;
		$job->fileId = (string) $fileId;
		$job->userId = (string) $userId;
		$job->keyId = isset($keyId) ? (string) $keyId : null;
		$job->authorId = $authorId;
		$job->label = mb_substr($label, 0, 190);
		$job->path = $path;
		$job->operations = json_encode(['kind' => $kind, 'operations' => $operations], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
		$job->changesDocument = $kind === self::KIND_EDIT && \go\modules\community\documentserver\agent\Operations::changeContent($operations);
		return $job;
	}

	public function getKind(): string
	{
		return json_decode($this->operations, true)['kind'] ?? self::KIND_READ;
	}

	/**
	 * @return array[]
	 */
	public function getOperations(): array
	{
		return json_decode($this->operations, true)['operations'] ?? [];
	}

	/**
	 * The result the editor stored, null when the job isn't finished
	 */
	public function getResult(): ?array
	{
		return isset($this->result) ? json_decode($this->result, true) : null;
	}

	/**
	 * Whether the job can't be claimed or completed anymore
	 */
	public function isFinished(): bool
	{
		return in_array($this->status, [self::STATUS_DONE, self::STATUS_FAILED, self::STATUS_EXPIRED], true);
	}

	/**
	 * Claim the oldest pending job of a user for a file, for one editor tab
	 *
	 * The tab that claims it first does it, so a job is done once when the user has the document open twice. A job that
	 * is about to expire isn't claimed.
	 *
	 * @param string $tabId A random id of the tab
	 * @return self|null The claimed job, null when there is none
	 */
	public static function claim(int $fileId, int $userId, string $tabId): ?self
	{
		$id = go()->getDbConnection()->selectSingleValue('id')
			->from('documentserver_agent_job')
			->where(['fileId' => $fileId, 'userId' => $userId, 'status' => self::STATUS_PENDING, 'path' => self::PATH_TAB])
			->andWhere('createdAt', '>', (new DateTime())->modify('-' . (self::TIMEOUT - self::MIN_TIME_LEFT) . ' seconds'))
			->orderBy(['id' => 'ASC'])
			->single();
		if (!$id) {
			return null;
		}

		$stmt = go()->getDbConnection()->update('documentserver_agent_job',
			['status' => self::STATUS_RUNNING, 'tabId' => $tabId, 'modifiedAt' => new DateTime()],
			['id' => $id, 'userId' => $userId, 'status' => self::STATUS_PENDING]);
		$stmt->execute();
		if ($stmt->rowCount() !== 1) {
			// Another tab claimed it
			return null;
		}

		return self::findById($id);
	}

	/**
	 * Store the result of a job that a tab claimed
	 *
	 * @param array $result The result of the editor plugin, with "ok"
	 * @return bool False when the job isn't running in this tab anymore, for example because it expired
	 */
	public static function complete(int $id, int $userId, string $tabId, array $result): bool
	{
		$json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($json === false || strlen($json) > self::MAX_RESULT_SIZE) {
			$json = json_encode(['ok' => false, 'error' => 'The result is too large']);
		}

		$stmt = go()->getDbConnection()->update('documentserver_agent_job', [
				'status' => !empty($result['ok']) ? self::STATUS_DONE : self::STATUS_FAILED,
				'result' => $json,
				'finishedAt' => new DateTime(),
				'modifiedAt' => new DateTime()
			],
			['id' => $id, 'userId' => $userId, 'tabId' => $tabId, 'status' => self::STATUS_RUNNING]);
		$stmt->execute();
		return $stmt->rowCount() === 1;
	}

	/**
	 * Store the result of a job that the server did itself, with the Document Builder
	 *
	 * @param array $result The result of the script, with "ok"
	 */
	public static function finish(int $id, array $result): void
	{
		$json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		if ($json === false || strlen($json) > self::MAX_RESULT_SIZE) {
			$json = json_encode(['ok' => false, 'error' => 'The result is too large']);
		}

		go()->getDbConnection()->update('documentserver_agent_job', [
				'status' => !empty($result['ok']) ? self::STATUS_DONE : self::STATUS_FAILED,
				'result' => $json,
				'finishedAt' => new DateTime(),
				'modifiedAt' => new DateTime()
			],
			['id' => $id, 'path' => self::PATH_BUILDER, 'status' => self::STATUS_RUNNING])->execute();
	}

	/**
	 * Expire a job that wasn't finished in time
	 *
	 * @return bool False when it was finished after all
	 */
	public static function expire(int $id): bool
	{
		$stmt = go()->getDbConnection()->update('documentserver_agent_job',
			['status' => self::STATUS_EXPIRED, 'finishedAt' => new DateTime(), 'modifiedAt' => new DateTime()],
			(new Query())->where('id', '=', $id)->andWhere('status', 'IN', [self::STATUS_PENDING, self::STATUS_RUNNING]));
		$stmt->execute();
		return $stmt->rowCount() === 1;
	}

	/**
	 * The job of a file that isn't finished, if any
	 */
	public static function findUnfinished(int $fileId): ?self
	{
		return self::find()
			->where(['fileId' => $fileId])
			->andWhere('status', 'IN', [self::STATUS_PENDING, self::STATUS_RUNNING])
			->single() ?: null;
	}

	/**
	 * Assistants whose changes in their user's editor are in a version that the document server saved
	 *
	 * The document server only knows the user, so the jobs tell which assistants changed the document.
	 *
	 * @param int $sessionId The editor session that was saved
	 * @param DateTime|null $since Only jobs finished after this time: the previous save of the session
	 * @return array<string, string> Editor user id of the assistant => name
	 */
	public static function authorsSince(int $sessionId, ?DateTime $since): array
	{
		$query = go()->getDbConnection()->select('authorId, label')
			->from('documentserver_agent_job')
			->where(['sessionId' => $sessionId, 'path' => self::PATH_TAB, 'status' => self::STATUS_DONE, 'changesDocument' => true]);
		if ($since) {
			$query->andWhere('finishedAt', '>', $since);
		}

		$authors = [];
		foreach ($query->all() as $row) {
			$authors[$row['authorId']] = $row['label'];
		}
		return $authors;
	}

	/**
	 * Delete jobs that finished more than 30 days ago. Their summary is in the {@see Audit} log.
	 */
	public static function collectGarbage(): void
	{
		go()->getDbConnection()->delete('documentserver_agent_job', (new Query())
			->where('createdAt', '<', (new DateTime())->modify('-30 days'))
		)->execute();
	}

	/**
	 * The job as the editor page passes it to the plugin
	 */
	public function toPluginJob(): array
	{
		return [
			'id' => (string) $this->id,
			'fileId' => (string) $this->fileId,
			'kind' => $this->getKind(),
			'label' => $this->label,
			'authorId' => $this->authorId,
			'operations' => $this->getOperations(),
			// Seconds the tab has to do it, after which the server stops waiting
			'timeout' => max(0, ($this->createdAt?->getTimestamp() ?? time()) + self::TIMEOUT - time() - 2)
		];
	}
}
