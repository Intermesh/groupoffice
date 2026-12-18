<?php
namespace go\modules\community\documentserver\agent;

use GO\Base\Model\Acl as LegacyAcl;
use GO\Files\Mcp\FilesToolProvider;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use go\core\model\User;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use go\modules\community\documentserver\mcp\DocumentToolProvider;
use go\modules\community\documentserver\mcp\CommentPresentation;
use go\modules\community\documentserver\mcp\CommentSpreadsheet;
use go\modules\community\documentserver\mcp\EditDocument;
use go\modules\community\documentserver\mcp\ReadDocument;
use go\modules\community\documentserver\mcp\ReadPresentation;
use go\modules\community\documentserver\mcp\ReadSpreadsheet;
use go\modules\community\documentserver\model\Audit;
use go\modules\community\documentserver\model\Author;
use go\modules\community\documentserver\model\DocumentAgentJob;
use go\modules\community\documentserver\model\EditSession;
use go\modules\community\documentserver\model\Settings;
use go\modules\community\documentserver\model\VersionAuthor;
use go\modules\community\documentserver\Module;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\tool\ToolError;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PresentationFile.php';

require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * The editor of the user does the work of the assistant, see {@see AgentService}. Without a document server or a
 * browser the tests answer for both: {@see TestAgentService} says who is in the document and plays the editor tab.
 */
class TestAgentService extends AgentService
{
	/** The answer of the document server to "info", null when it can't be reached */
	public ?array $info = null;

	/** Plays the editor tab of the user: gets the job id. Without it the tab doesn't respond. */
	public ?\Closure $tab = null;

	protected function documentServerInfo(string $docKey): array
	{
		if ($this->info === null) {
			throw new \Exception('Unreachable');
		}
		return $this->info;
	}

	protected function wait(int $id): DocumentAgentJob
	{
		if ($this->tab) {
			($this->tab)($id);
		} else {
			DocumentAgentJob::expire($id);
		}
		return DocumentAgentJob::findById($id);
	}

	/** Plays the Document Builder. Without it the document server can't be reached. */
	public ?TestBuilderJob $builder = null;

	protected function builderJob(): BuilderJob
	{
		return $this->builder ?? new TestBuilderJob();
	}
}

/**
 * Plays the Document Builder of the document server: returns the files that the script would have saved
 */
class TestBuilderJob extends BuilderJob
{
	/** The script URL it got, the script that the script page served for it and the job in it */
	public ?string $scriptUrl = null;
	public ?string $script = null;
	public ?array $job = null;

	/**
	 * @param array<string, string> $files The files the script saves: name => content. A result.txt starts with a
	 *   byte order mark, like the one of the document server.
	 * @param \Closure|null $during Runs while the document server works on the file
	 */
	public function __construct(public array $files = [], public ?\Closure $during = null)
	{
	}

	/**
	 * The files of a script that did the job
	 */
	public static function result(array $result, ?string $output = null, string $format = 'docx'): self
	{
		$files = ['result.txt' => "\xEF\xBB\xBF\n" . json_encode($result) . "\n"];
		if (isset($output)) {
			$files['output.' . $format] = $output;
		}
		return new self($files);
	}

	protected function build(string $scriptUrl): array
	{
		$this->scriptUrl = $scriptUrl;
		$this->script = self::fetchScript($scriptUrl);
		$this->job = self::jobOfScript($this->script);
		if ($this->during) {
			($this->during)();
		}
		if (empty($this->files)) {
			throw new AgentError('The document server couldn\'t do the job: unreachable.');
		}
		$urls = [];
		foreach (array_keys($this->files) as $name) {
			$urls[$name] = 'https://docs.example.com/cache/' . $name;
		}
		return $urls;
	}

	/**
	 * Get the script like the document server does: from the script page, with the token in the URL
	 */
	public static function fetchScript(string $scriptUrl): string
	{
		if (!preg_match('#/builder/(\d+)\?token=([^&]+)$#', $scriptUrl, $m)) {
			throw new \RuntimeException('Not a script URL: ' . $scriptUrl);
		}
		$state = go()->getAuthState();
		$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		$response = \go\core\http\Response::get();
		ob_start();
		try {
			$tokenState = Module::authenticateDocumentServer(\go\modules\community\documentserver\model\FileToken::PURPOSE_BUILDER, (int) $m[1], urldecode($m[2]));
			if (!$tokenState) {
				throw new \RuntimeException('The script token was refused');
			}
			go()->setAuthState($tokenState);
			\GO::session()->setCurrentUser($tokenState->getUserId());
			(new \ReflectionClass(\go\modules\community\documentserver\controller\BuilderController::class))->newInstanceWithoutConstructor()->script($m[1]);
		} finally {
			$script = (string) ob_get_clean();
			$response->removeHeader('Content-Type');
			$response->removeHeader('Cache-Control');
			Module::authenticateDocumentServer(\go\modules\community\documentserver\model\FileToken::PURPOSE_DOWNLOAD, (int) $m[1], '');
			\GO::$disableModelCache = $disableModelCache;
			go()->setAuthState($state);
			\GO::session()->setCurrentUser($state->getUserId());
		}
		return $script;
	}

	/**
	 * The job on its line of a script
	 */
	public static function jobOfScript(string $script): array
	{
		if (!preg_match('/^var goAssistantJob = (.*);$/m', $script, $m)) {
			throw new \RuntimeException('The script has no job');
		}
		return json_decode($m[1], true, 512, JSON_THROW_ON_ERROR);
	}

	/**
	 * The result.csv of a script for a spreadsheet: the JSON in parts that start with "#", in the first column, like
	 * builder-result-cell.js puts them and the document server saves them
	 */
	public static function csvResult(array $result): string
	{
		$csv = "\xEF\xBB\xBF";
		foreach (str_split(json_encode($result), 30000) as $part) {
			$csv .= '"' . str_replace('"', '""', '#' . $part) . "\"\n";
		}
		return $csv;
	}

	/**
	 * The result.pptx of a script for a presentation: the JSON in the only slide, like builder-result-slide.js puts it
	 */
	public static function presentationResult(array $result): string
	{
		return PresentationFile::make(json_encode($result));
	}

	protected function fetch(string $url): \GO\Base\Fs\File
	{
		$file = \GO\Base\Fs\File::tempFile();
		file_put_contents($file->path(), $this->files[basename($url)]);
		return $file;
	}
}

/**
 * An AI assistant only works in a document in the editor of its user, and never does more than that user may do
 */
class AgentServiceTest extends TestCase
{
	use DocumentServerFixtureTrait;
	use ModuleTablesTrait;

	private static ?User $writer = null;
	private static ?User $reader = null;
	private static ?User $stranger = null;
	private static ?File $sheet = null;
	private static ?File $slides = null;
	private static ?File $odt = null;
	private static ?File $rtf = null;
	private static bool $plugins = true;
	private static bool $disableModelCache = false;

	private $authState;

	public static function setUpBeforeClass(): void
	{
		self::$disableModelCache = \GO::$disableModelCache;
		// Cached models keep the permission level of the user that loaded them
		\GO::$disableModelCache = true;

		$state = go()->getAuthState();
		try {
			self::setUpDocumentServer();

			self::actAs(User::ID_SUPER_ADMIN);
			self::$writer = self::createUser('dsawriter');
			self::$reader = self::createUser('dsareader');
			self::$stranger = self::createUser('dsastranger');

			$ignoreAcl = \GO::$ignoreAclPermissions;
			\GO::$ignoreAclPermissions = true;
			$acl = LegacyAcl::model()->findByPk(self::$ownerFolder->acl_id);
			$acl->addGroup(self::$writer->getPersonalGroup()->id, LegacyAcl::WRITE_PERMISSION);
			$acl->addGroup(self::$reader->getPersonalGroup()->id, LegacyAcl::READ_PERMISSION);
			\GO::$ignoreAclPermissions = $ignoreAcl;

			self::actAs((int) self::$owner->id);
			file_put_contents(self::$ownerFolder->fsFolder->path() . '/sheet.xlsx', 'content');
			self::$sheet = self::$ownerFolder->addFile('sheet.xlsx', true);
			file_put_contents(self::$ownerFolder->fsFolder->path() . '/slides.pptx', 'slides');
			self::$slides = self::$ownerFolder->addFile('slides.pptx', true);
			file_put_contents(self::$ownerFolder->fsFolder->path() . '/notes.odt', 'odt content');
			self::$odt = self::$ownerFolder->addFile('notes.odt', true);
			file_put_contents(self::$ownerFolder->fsFolder->path() . '/letter.rtf', '{\\rtf1 Letter}');
			self::$rtf = self::$ownerFolder->addFile('letter.rtf', true);

			self::grantModuleRights([self::$owner, self::$writer, self::$reader, self::$stranger]);

			self::$plugins = (bool) Settings::get()->customizationPlugins;

			// For the tools, which use keys of the MCP module
			$mcpSql = go()->getEnvironment()->getInstallPath() . '/go/modules/community/mcp/install/install.sql';
			if (is_file($mcpSql)) {
				self::actAs(User::ID_SUPER_ADMIN);
				self::installModuleTables('community', 'mcp', $mcpSql);
			}
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($state);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$state = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);

		$settings = Settings::get();
		$settings->customizationPlugins = self::$plugins;
		$settings->save();

		$ids = array_filter([self::$writer?->id, self::$reader?->id, self::$stranger?->id]);
		$ignoreAcl = \GO::$ignoreAclPermissions;
		\GO::$ignoreAclPermissions = true;
		foreach ($ids as $id) {
			$home = Folder::model()->findByPath('users/' . User::findById($id, ['id', 'username'])->username);
			if ($home) {
				$home->delete(true);
			}
		}
		\GO::$ignoreAclPermissions = $ignoreAcl;
		if ($ids) {
			User::delete(['id' => array_values($ids)]);
		}
		self::$writer = self::$reader = self::$stranger = self::$sheet = self::$slides = self::$odt = self::$rtf = null;

		self::uninstallModuleTables();
		self::tearDownDocumentServer();
		\GO::$disableModelCache = self::$disableModelCache;
		go()->setAuthState($state);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$db = go()->getDbConnection();
		$ids = [self::$file->id, self::$sheet->id, self::$slides->id, self::$odt->id, self::$rtf->id];
		$db->delete('documentserver_agent_job', ['fileId' => $ids])->execute();
		$db->delete('documentserver_session', ['fileId' => $ids])->execute();
		$db->delete('documentserver_audit', ['fileId' => $ids])->execute();
		$db->delete('documentserver_version_author', ['fileId' => $ids])->execute();
		$db->update('fs_files', ['locked_user_id' => 0, 'lock_id' => null, 'lock_expires_at' => null], ['id' => $ids])->execute();
		$settings = Settings::get();
		if (!$settings->customizationPlugins) {
			$settings->customizationPlugins = true;
			$settings->save();
		}
		go()->setAuthState($this->authState);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => 'User ' . $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	private function service(User $user): TestAgentService
	{
		self::actAs((int) $user->id);
		return new TestAgentService((int) $user->id, 5, 'Claude');
	}

	private function file(?File $file = null): File
	{
		return File::model()->findByPk(($file ?? self::$file)->id, false, true);
	}

	/**
	 * The file as the files service returns it, which the assistant works with
	 */
	private function info(?File $file = null): FileInfo
	{
		return FilesService::system()->getFile((int) ($file ?? self::$file)->id);
	}

	/**
	 * Open the document in the editor of users
	 */
	private function openBy(User ...$users): EditSession
	{
		$session = EditSession::open((int) self::$file->id, 1000);
		$session->setConnectedUsers(array_map(fn(User $u) => Author::user((int) $u->id), $users));
		return $session;
	}

	/**
	 * A tab that claims the job as the user and completes it with a result
	 */
	private function tab(User $user, array $result, ?array &$job = null): \Closure
	{
		return function (int $id) use ($user, $result, &$job) {
			$claimed = DocumentAgentJob::claim((int) self::$file->id, (int) $user->id, 'tabTest01');
			$this->assertNotNull($claimed, 'The tab could not claim the job');
			$this->assertSame((string) $id, (string) $claimed->id);
			$job = $claimed->toPluginJob();
			$this->assertTrue(DocumentAgentJob::complete($id, (int) $user->id, 'tabTest01', $result));
		};
	}

	private function lastAudit(?File $file = null): array
	{
		return go()->getDbConnection()->select('action, userId, authorId, details')->from('documentserver_audit')
			->where(['fileId' => ($file ?? self::$file)->id])->orderBy(['id' => 'DESC'])->single();
	}

	private function assertAgentError(string $expected, callable $fn): void
	{
		try {
			$fn();
			$this->fail('No AgentError');
		} catch (AgentError $e) {
			$this->assertStringContainsString($expected, $e->getMessage());
		}
	}

	/**
	 * The last entry in the audit log of the file is a refusal for the reason
	 */
	private function assertRefused(string $reason): void
	{
		$audit = $this->lastAudit();
		$this->assertSame(Audit::AGENT_REFUSED, $audit['action']);
		$this->assertSame($reason, json_decode($audit['details'], true)['reason']);
	}

	private const EDIT = [['type' => 'replaceText', 'paragraph' => 0, 'find' => 'a', 'replace' => 'b']];

	public function testEditsInTheEditorOfTheUser(): void
	{
		$this->openBy(self::$writer, self::$reader);
		$service = $this->service(self::$writer);
		$job = null;
		$service->tab = $this->tab(self::$writer, ['ok' => true, 'applied' => 1, 'changed' => true], $job);

		$result = $service->edit($this->info(), self::EDIT);

		$this->assertSame(1, $result['applied']);
		$this->assertSame(self::EDIT, $job['operations']);
		$this->assertSame(Author::agent(5, (int) self::$writer->id), $job['authorId']);
		$this->assertSame('Claude (for ' . self::$writer->displayName . ')', $job['label']);
		$this->assertStringContainsString($job['label'], $result['message']);

		$audit = $this->lastAudit();
		$this->assertSame(Audit::AGENT_EDIT, $audit['action']);
		$this->assertSame((int) self::$writer->id, (int) $audit['userId']);
		$this->assertSame($job['authorId'], $audit['authorId']);
		$this->assertSame('done', json_decode($audit['details'], true)['status']);
	}

	public function testReadsInTheEditorOfTheUser(): void
	{
		$this->openBy(self::$reader);
		$service = $this->service(self::$reader);
		$service->tab = $this->tab(self::$reader, ['ok' => true, 'data' => ['markdown' => '# Title', 'elements' => []]]);

		$result = $service->read($this->info());

		$this->assertSame('editor', $result['source']);
		$this->assertSame('# Title', $result['markdown']);
		$this->assertSame(Audit::AGENT_READ, $this->lastAudit()['action']);
	}

	public function testDocumentServerNamesTheUsers(): void
	{
		// The callbacks didn't tell yet that the writer opened it
		$this->openBy();
		$service = $this->service(self::$writer);
		$service->info = ['error' => 0, 'users' => [Author::user((int) self::$writer->id)]];
		$service->tab = $this->tab(self::$writer, ['ok' => true, 'applied' => 1]);

		$this->assertSame(1, $service->edit($this->info(), self::EDIT)['applied']);
	}

	public function testRefusedWhenOnlyOthersHaveItOpen(): void
	{
		$this->openBy(self::$reader);
		$service = $this->service(self::$writer);
		$this->assertAgentError('open in the editor by other people', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertSame(Audit::AGENT_REFUSED, $this->lastAudit()['action']);
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('documentserver_agent_job')->where(['fileId' => self::$file->id])->single());
	}

	/**
	 * ONLYOFFICE answers "info" with error 1 while the document is open, so the callbacks count
	 */
	public function testCallbacksCountWhenTheDocumentServerDoesNotKnowTheKey(): void
	{
		$this->openBy(self::$writer);
		$service = $this->service(self::$writer);
		$service->info = ['error' => 1];
		$service->tab = $this->tab(self::$writer, ['ok' => true, 'data' => []]);
		$this->assertSame('editor', $service->read($this->info())['source']);
	}

	/**
	 * Euro-Office names the users in the answer, which is newer than the last callback
	 */
	public function testDocumentServerUsersCountOverCallbacks(): void
	{
		$this->openBy(self::$writer);
		$service = $this->service(self::$writer);
		$service->info = ['error' => 0, 'users' => [Author::user((int) self::$reader->id)]];
		$this->assertAgentError('open in the editor by other people', fn() => $service->edit($this->info(), self::EDIT));
	}

	/**
	 * The path of the job, its status and other details in the audit log
	 */
	private function auditDetails(?File $file = null): array
	{
		return json_decode($this->lastAudit($file)['details'], true);
	}

	private function lastJob(?File $file = null): DocumentAgentJob
	{
		$id = go()->getDbConnection()->selectSingleValue('id')->from('documentserver_agent_job')
			->where(['fileId' => ($file ?? self::$file)->id])->orderBy(['id' => 'DESC'])->single();
		$this->assertNotNull($id, 'No job was made');
		return DocumentAgentJob::findById($id);
	}

	private function content(?File $file = null): string
	{
		$path = $this->file($file)->fsFile->path();
		clearstatcache(true, $path);
		return (string) file_get_contents($path);
	}

	/**
	 * The lock of the file, as the editor of another user sees it
	 */
	private function lockId(?File $file = null): string
	{
		return (string) go()->getDbConnection()->selectSingleValue('lock_id')->from('fs_files')->where(['id' => ($file ?? self::$file)->id])->single();
	}

	/**
	 * A docx file with a tracked change without author, as the Document Builder of Euro-Office saves it
	 */
	private static function docxWithoutAuthor(): string
	{
		$path = tempnam(sys_get_temp_dir(), 'dsdocx');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
		$zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p>'
			. '<w:ins w:id="1" w:date="' . gmdate('Y-m-d\\TH:i:s\\Z') . '"><w:r><w:t>new</w:t></w:r></w:ins></w:p></w:body></w:document>');
		$zip->close();
		$content = (string) file_get_contents($path);
		unlink($path);
		return $content;
	}

	public function testReadsTheStoredFileWhenNobodyHasItOpen(): void
	{
		$service = $this->service(self::$reader);
		$service->builder = TestBuilderJob::result(['ok' => true, 'data' => ['markdown' => '# Stored', 'elements' => []]]);
		$service->builder->during = fn() => $this->assertSame('', $this->lockId(), 'Reading locked the file');

		$result = $service->read($this->info());

		$this->assertSame('file', $result['source']);
		$this->assertSame('# Stored', $result['markdown']);
		$this->assertSame(DocumentAgentJob::KIND_READ, $service->builder->job['kind']);

		// The script is served for this file and user only
		parse_str((string) parse_url($service->builder->scriptUrl, PHP_URL_QUERY), $query);
		$token = \go\modules\community\documentserver\model\FileToken::verify($query['token'] ?? '', \go\modules\community\documentserver\model\FileToken::PURPOSE_BUILDER, (int) self::$file->id);
		$this->assertNotNull($token);
		$this->assertSame((int) self::$reader->id, $token->userId);

		$this->assertSame(Audit::AGENT_READ, $this->lastAudit()['action']);
		$this->assertSame(DocumentAgentJob::PATH_BUILDER, $this->auditDetails()['path']);
		$this->assertSame(DocumentAgentJob::STATUS_DONE, $this->lastJob()->status);
	}

	public function testEditsTheStoredFileWhenNobodyHasItOpen(): void
	{
		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1, 'changed' => true], 'changed by the builder');
		$service->builder->during = fn() => $this->assertSame(Module::AGENT_LOCK_ID, $this->lockId(), 'The file wasn\'t locked');

		$result = $service->edit($this->info(), self::EDIT);

		$this->assertSame(1, $result['applied']);
		$this->assertStringContainsString('new version', $result['message']);
		$job = $service->builder->job;
		$this->assertSame(self::EDIT, $job['operations']);
		$this->assertSame(Author::agent(5, (int) self::$writer->id), $job['authorId']);
		$this->assertTrue($job['allowPlainTracking']);

		$this->assertSame('changed by the builder', $this->content());
		$this->assertSame('', $this->lockId());
		$file = $this->file();
		$this->assertSame([$job['authorId'] => $job['label']], VersionAuthor::find((int) $file->id, (int) $file->fsFile->mtime()));

		$details = $this->auditDetails();
		$this->assertSame(Audit::AGENT_EDIT, $this->lastAudit()['action']);
		$this->assertSame(DocumentAgentJob::STATUS_DONE, $details['status']);
		$this->assertTrue($details['saved']);
		$this->assertSame(DocumentAgentJob::STATUS_DONE, $this->lastJob()->status);
	}

	/**
	 * The user who locked the file with "Lock" in the menu may let the assistant change it. The lock stays.
	 */
	public function testEditKeepsTheMenuLockOfTheUser(): void
	{
		$lockId = uniqid('menu');
		go()->getDbConnection()->update('fs_files', ['locked_user_id' => self::$writer->id, 'lock_id' => $lockId, 'lock_expires_at' => null], ['id' => self::$file->id])->execute();

		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1, 'changed' => true], 'changed by the builder');
		$service->builder->during = fn() => $this->assertSame($lockId, $this->lockId(), 'The lock of the user was replaced');

		$this->assertSame(1, $service->edit($this->info(), self::EDIT)['applied']);
		$this->assertSame('changed by the builder', $this->content());

		$file = $this->file();
		$this->assertTrue($file->hasUserLock(), 'The lock of the user must stay after the job');
		$this->assertSame((int) self::$writer->id, (int) $file->locked_user_id);
		$this->assertSame($lockId, $file->lock_id);
	}

	/**
	 * Euro-Office makes tracked changes without author in the Document Builder. GroupOffice adds it.
	 */
	public function testNamesTheAssistantInTrackedChangesWithoutAuthor(): void
	{
		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1, 'plainTracking' => true], self::docxWithoutAuthor());
		$service->edit($this->info(), self::EDIT);

		$zip = new \ZipArchive();
		$this->assertTrue($zip->open($this->file()->fsFile->path()));
		$xml = $zip->getFromName('word/document.xml');
		$zip->close();
		$this->assertStringContainsString('w:author="Claude (for ' . htmlspecialchars(self::$writer->displayName) . ')"', $xml);
	}

	/**
	 * Only in a docx file can GroupOffice add the author
	 */
	public function testOdtWithoutAuthorIsRefused(): void
	{
		$before = $this->content(self::$odt);
		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1, 'plainTracking' => true], 'changed odt', 'odt');

		$this->assertAgentError('can\'t mark changes in odt files', fn() => $service->edit($this->info(self::$odt), self::EDIT));
		$this->assertSame($before, $this->content(self::$odt));
		$this->assertSame('', $this->lockId(self::$odt));
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, $this->auditDetails(self::$odt)['status']);
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, $this->lastJob(self::$odt)->status);
	}

	public function testOdtWithAuthorIsSaved(): void
	{
		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1], 'changed odt', 'odt');
		$service->edit($this->info(self::$odt), self::EDIT);
		$this->assertSame('changed odt', $this->content(self::$odt));
	}

	/**
	 * All or nothing: the file isn't saved when an operation failed
	 */
	public function testNothingIsSavedWhenAnOperationFails(): void
	{
		$before = $this->content();
		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => false, 'applied' => 1, 'error' => 'Operation 2: "x" wasn\'t found.'], 'half changed');

		$this->assertAgentError('wasn\'t found. Nothing was changed.', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertSame($before, $this->content());
		$this->assertSame('', $this->lockId());
		$this->assertFalse($this->auditDetails()['saved']);
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, $this->lastJob()->status);
	}

	public function testNothingIsSavedWhenTheFileChangedMeanwhile(): void
	{
		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1], 'changed by the builder');
		$service->builder->during = function () {
			file_put_contents($this->file()->fsFile->path(), 'saved by someone');
			touch($this->file()->fsFile->path(), time() + 5);
			// Saved through GroupOffice, which stores the new modification time
			$file = $this->file();
			$file->mtime = time() + 5;
			$file->ignoreLockChange = true;
			$this->assertTrue($file->save(true));
		};

		$this->assertAgentError('changed or opened', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertSame('saved by someone', $this->content());
		$this->assertSame('', $this->lockId());
	}

	public function testNothingIsSavedWhenSomeoneOpensItMeanwhile(): void
	{
		$before = $this->content();
		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1], 'changed by the builder');
		$service->builder->during = fn() => $this->openBy(self::$reader);

		$this->assertAgentError('changed or opened', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertSame($before, $this->content());
		$this->assertSame('', $this->lockId());
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, $this->auditDetails()['status']);
	}

	public function testDocumentServerFails(): void
	{
		$before = $this->content();
		$service = $this->service(self::$writer);
		$service->builder = new TestBuilderJob();

		$this->assertAgentError('The document server couldn\'t do the job: unreachable. Nothing was changed.', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertSame($before, $this->content());
		$this->assertSame('', $this->lockId());
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, $this->lastJob()->status);
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, $this->auditDetails()['status']);
	}

	/**
	 * Reading changes nothing, so the error doesn't say that nothing was changed
	 */
	public function testDocumentServerFailsToRead(): void
	{
		$service = $this->service(self::$reader);
		$service->builder = new TestBuilderJob();
		try {
			$service->read($this->info());
			$this->fail('No AgentError');
		} catch (AgentError $e) {
			$this->assertSame('The document server couldn\'t do the job: unreachable.', $e->getMessage());
		}
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, $this->lastJob()->status);
	}

	/**
	 * After the last person leaves, the document server saves the document. Until then the stored file is old.
	 */
	public function testRefusedWhileTheEditorMayStillSave(): void
	{
		$service = $this->service(self::$writer);
		$service->builder = new TestBuilderJob([], fn() => $this->fail('The builder was used'));

		// Just closed: open, but nobody is in it
		$this->openBy();
		$this->assertAgentError('was just closed in the editor', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertRefused('closing');

		// Locked by the editor
		go()->getDbConnection()->delete('documentserver_session', ['fileId' => self::$file->id])->execute();
		go()->getDbConnection()->update('fs_files', ['locked_user_id' => self::$owner->id, 'lock_id' => Module::LOCK_ID, 'lock_expires_at' => time() + 600], ['id' => self::$file->id])->execute();
		$this->assertAgentError('was just closed in the editor', fn() => $service->read($this->info()));
		$this->assertRefused('closing');

		// An expired lock of the editor doesn't count
		go()->getDbConnection()->update('fs_files', ['lock_expires_at' => time() - 1], ['id' => self::$file->id])->execute();
		$service->builder = TestBuilderJob::result(['ok' => true, 'data' => []]);
		$this->assertSame('file', $service->read($this->info())['source']);
	}

	/**
	 * The editor keeps a lock that the user set with "Lock" in the menu, so only the session tells that the document
	 * server may still save
	 */
	public function testRefusedWhileTheEditorMayStillSaveWithMenuLock(): void
	{
		go()->getDbConnection()->update('fs_files', ['locked_user_id' => self::$writer->id, 'lock_id' => uniqid('menu'), 'lock_expires_at' => null], ['id' => self::$file->id])->execute();
		$session = $this->openBy();
		go()->getDbConnection()->update('documentserver_session', ['createdAt' => new \go\core\util\DateTime('-10 minutes')], ['id' => $session->id])->execute();

		$service = $this->service(self::$writer);
		$service->builder = new TestBuilderJob([], fn() => $this->fail('The builder was used'));
		$this->assertAgentError('was just closed in the editor', fn() => $service->read($this->info()));
		$this->assertRefused('closing');

		// As long as a lock of the editor would last
		go()->getDbConnection()->update('documentserver_session', ['createdAt' => new \go\core\util\DateTime('-40 minutes')], ['id' => $session->id])->execute();
		$service->builder = TestBuilderJob::result(['ok' => true, 'data' => []]);
		$this->assertSame('file', $service->read($this->info())['source']);
	}

	public function testSessionWithoutActivityCountsAsClosed(): void
	{
		$session = $this->openBy();
		go()->getDbConnection()->update('documentserver_session', ['createdAt' => new \go\core\util\DateTime('-10 minutes')], ['id' => $session->id])->execute();

		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'data' => []]);
		$this->assertSame('file', $service->read($this->info())['source']);
		$this->assertSame((int) $session->id, (int) $this->lastJob()->sessionId);
	}

	/**
	 * An image is passed to the document server as data, and only one that the user may read
	 */
	public function testInsertsAnImageTheUserMayRead(): void
	{
		$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAADElEQVR4nGP4z8AAAAMBAQDJ/pLvAAAAAElFTkSuQmCC');
		self::actAs((int) self::$writer->id);
		$home = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$writer->id));
		file_put_contents($home->fsFolder->path() . '/own.png', $png);
		$own = $home->addFile('own.png', true);

		$service = $this->service(self::$writer);
		$service->builder = TestBuilderJob::result(['ok' => true, 'applied' => 1], 'with image');
		$service->edit($this->info(), [['type' => 'insertImage', 'after' => 0, 'fileId' => (string) $own->id, 'width' => 20]]);
		$op = $service->builder->job['operations'][0];
		$this->assertSame('data:image/png;base64,' . base64_encode($png), $op['src']);
		$this->assertSame([720000, 720000], [$op['widthEmu'], $op['heightEmu']]);

		// The owner may change the document, but can't read the writer's image
		$service = $this->service(self::$owner);
		$service->builder = new TestBuilderJob([], fn() => $this->fail('The builder was used'));
		$this->assertAgentError('Image file ' . $own->id . ' wasn\'t found', fn() => $service->edit($this->info(), [['type' => 'insertImage', 'after' => 0, 'fileId' => (string) $own->id]]));
		$this->assertRefused('image');
	}

	/**
	 * Other text documents can be read with the Document Builder, but not changed
	 */
	public function testOnlyDocxAndOdtAreChanged(): void
	{
		$service = $this->service(self::$writer);
		$service->builder = new TestBuilderJob([], fn() => $this->fail('The builder was used'));
		$this->assertAgentError('can only change docx and odt files', fn() => $service->edit($this->info(self::$rtf), self::EDIT));
		$this->assertSame('', $this->lockId(self::$rtf));

		$service->builder = TestBuilderJob::result(['ok' => true, 'data' => ['markdown' => 'Letter']]);
		$this->assertSame('Letter', $service->read($this->info(self::$rtf))['markdown']);
	}

	public function testReaderMayNotEdit(): void
	{
		$this->openBy(self::$reader);
		$service = $this->service(self::$reader);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('You may not change', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertRefused('read only');
	}

	public function testStrangerFindsNothing(): void
	{
		$this->openBy(self::$stranger);
		$service = $this->service(self::$stranger);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('wasn\'t found', fn() => $service->read($this->info()));
		$this->assertRefused('no permission');
	}

	public function testOnlyTextDocuments(): void
	{
		$service = $this->service(self::$writer);
		$this->assertAgentError('Only text documents', fn() => $service->read($this->info(self::$sheet)));
	}

	/**
	 * Each tool works in files of its own editor type only, and checks the operations of that type
	 */
	public function testFileMustHaveTheEditorType(): void
	{
		$service = $this->service(self::$writer);
		$service->tab = fn() => $this->fail('A job was made');
		$service->builder = new TestBuilderJob(during: fn() => $this->fail('The builder ran'));
		$sheet = $this->info(self::$sheet);

		$this->assertAgentError('isn\'t a spreadsheet', fn() => $service->read($this->info(), AgentService::CELL, SpreadsheetOperations::read(null, null)));
		$this->assertAgentError('isn\'t a presentation', fn() => $service->edit($this->info(), [['type' => 'addComment', 'slide' => 0, 'text' => 'x']], AgentService::SLIDE));
		$this->assertRefused('not a slide document');
		$this->assertAgentError('isn\'t a spreadsheet', fn() => $service->edit($this->info(self::$slides), [['type' => 'addComment', 'cell' => 'A1', 'text' => 'x']], AgentService::CELL));

		// Operations of text documents aren't operations of a spreadsheet
		$this->assertAgentError('"type" must be one of addComment', fn() => $service->edit($sheet, self::EDIT, AgentService::CELL));
		$this->assertAgentError('"type" must be one of addComment', fn() => $service->edit($this->info(self::$slides), [['type' => 'insertParagraphs', 'after' => 0, 'text' => 'x']], AgentService::SLIDE));
	}

	public function testReadsAStoredSpreadsheet(): void
	{
		$service = $this->service(self::$reader);
		// Parts of 30000 characters, with commas and quotes that CSV escapes
		$data = ['sheet' => 'Budget', 'values' => [['a, "b"', str_repeat('x', 40000)]], 'comments' => []];
		$service->builder = new TestBuilderJob(['result.csv' => TestBuilderJob::csvResult(['ok' => true, 'data' => $data])]);
		$service->builder->during = fn() => $this->assertSame('', $this->lockId(self::$sheet), 'Reading locked the file');

		$result = $service->read($this->info(self::$sheet), AgentService::CELL, SpreadsheetOperations::read('Budget', 'a1:$B$2'));

		$this->assertSame('file', $result['source']);
		$this->assertSame($data['values'], $result['values']);
		$this->assertSame([['type' => 'readCells', 'sheet' => 'Budget', 'range' => 'A1:B2', 'maxCells' => SpreadsheetOperations::MAX_READ_CELLS]], $service->builder->job['operations']);
		$this->assertStringContainsString('var goAssistantRunner = goAssistantRunCellJob;', $service->builder->script);
		$this->assertStringContainsString('builder.SaveFile("csv", "result.csv");', $service->builder->script);
	}

	public function testCommentsOnAStoredSpreadsheet(): void
	{
		$service = $this->service(self::$writer);
		$service->builder = new TestBuilderJob(['result.csv' => TestBuilderJob::csvResult(['ok' => true, 'applied' => 1]), 'output.xlsx' => 'commented sheet']);
		$service->builder->during = fn() => $this->assertSame(Module::AGENT_LOCK_ID, $this->lockId(self::$sheet), 'The file wasn\'t locked');

		$result = $service->edit($this->info(self::$sheet), [['type' => 'addComment', 'sheet' => 'Budget', 'cell' => 'b3', 'text' => 'Why?']], AgentService::CELL);

		$this->assertSame(1, $result['applied']);
		$this->assertStringContainsString('the comments are saved in a new version', $result['message']);
		$this->assertSame([['type' => 'addComment', 'sheet' => 'Budget', 'cell' => 'B3', 'text' => 'Why?']], $service->builder->job['operations']);
		$this->assertStringContainsString('builder.SaveFile("xlsx", "output.xlsx");', $service->builder->script);
		$this->assertSame('commented sheet', $this->content(self::$sheet));
		$this->assertSame('', $this->lockId(self::$sheet));
	}

	public function testReadsAndCommentsOnAStoredPresentation(): void
	{
		$service = $this->service(self::$writer);
		$data = ['slides' => [['index' => 0, 'shapes' => [['name' => 'Title', 'text' => "Q4 <review> & \"plans\""]]]], 'comments' => []];
		$service->builder = new TestBuilderJob(['result.pptx' => TestBuilderJob::presentationResult(['ok' => true, 'data' => $data])]);

		$result = $service->read($this->info(self::$slides), AgentService::SLIDE);

		$this->assertSame($data['slides'], $result['slides']);
		$this->assertSame([], $service->builder->job['operations']);
		$this->assertStringContainsString('var goAssistantRunner = goAssistantRunSlideJob;', $service->builder->script);

		$service->builder = new TestBuilderJob(['result.pptx' => TestBuilderJob::presentationResult(['ok' => true, 'applied' => 1]), 'output.pptx' => 'commented slides']);
		$result = $service->edit($this->info(self::$slides), [['type' => 'addComment', 'slide' => 0, 'text' => 'Add a chart']], AgentService::SLIDE);

		$this->assertSame(1, $result['applied']);
		$this->assertSame([['type' => 'addComment', 'slide' => 0, 'text' => 'Add a chart']], $service->builder->job['operations']);
		$this->assertSame('commented slides', $this->content(self::$slides));
	}

	public function testLockedByAnother(): void
	{
		$this->openBy(self::$writer);
		go()->getDbConnection()->update('fs_files', ['locked_user_id' => self::$owner->id, 'lock_id' => 'someone'], ['id' => self::$file->id])->execute();
		$service = $this->service(self::$writer);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('is locked', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertRefused('locked');
	}

	public function testInvalidOperations(): void
	{
		$service = $this->service(self::$writer);
		$this->assertAgentError('"type" must be one of', fn() => $service->edit($this->info(), [['type' => 'runMacro']]));
	}

	public function testRefusedWhenPluginsAreOff(): void
	{
		$this->openBy(self::$writer);
		$settings = Settings::get();
		$settings->customizationPlugins = false;
		$this->assertTrue($settings->save());

		$service = $this->service(self::$writer);
		$this->assertFalse(AgentService::isAvailable());
		$this->assertAgentError('turned off plugins', fn() => $service->read($this->info()));
	}

	public function testEditorDoesNotRespond(): void
	{
		$this->openBy(self::$writer);
		$service = $this->service(self::$writer);
		$this->assertAgentError('Read the document before you try again', fn() => $service->edit($this->info(), self::EDIT));
		$this->assertSame('expired', json_decode($this->lastAudit()['details'], true)['status']);
	}

	public function testPartialFailure(): void
	{
		$this->openBy(self::$writer);
		$service = $this->service(self::$writer);
		$service->tab = $this->tab(self::$writer, ['ok' => false, 'applied' => 2, 'error' => 'Operation 2: "x" wasn\'t found.']);
		$this->assertAgentError('The first 2 operations were made', fn() => $service->edit($this->info(), self::EDIT));
	}

	public function testOneJobAtATime(): void
	{
		$this->openBy(self::$writer);
		$busy = DocumentAgentJob::make((int) self::$file->id, (int) self::$owner->id, null, Author::agent(0, (int) self::$owner->id), 'Other', DocumentAgentJob::KIND_READ, []);
		$this->assertTrue($busy->save());

		$service = $this->service(self::$writer);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('already working', fn() => $service->read($this->info()));

		// A job that nobody finished doesn't block forever
		go()->getDbConnection()->update('documentserver_agent_job', ['createdAt' => new \go\core\util\DateTime('-2 minutes')], ['id' => $busy->id])->execute();
		$service->tab = $this->tab(self::$writer, ['ok' => true, 'data' => []]);
		$this->assertSame('editor', $service->read($this->info())['source']);
		$this->assertSame(DocumentAgentJob::STATUS_EXPIRED, DocumentAgentJob::findById($busy->id)->status);
	}

	/**
	 * The editor of a user without the MCP module doesn't load the plugin or look for jobs
	 */
	public function testNotAvailableWithoutTheMcpModule(): void
	{
		// After the installation only the group "Internal" may use the MCP module
		self::actAs(User::ID_SUPER_ADMIN);
		$user = self::createUser('dsanomcp');
		$user->groups = [\go\core\model\Group::ID_EVERYONE, $user->getPersonalGroup()->id];
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());

		try {
			self::actAs((int) $user->id);
			$this->assertFalse(\go\core\model\Module::isAvailableFor('community', 'mcp'));
			$this->assertFalse(AgentService::isAvailable());
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			User::delete(['id' => $user->id]);
		}
	}

	public function testLabelIsCleaned(): void
	{
		$service = new TestAgentService((int) self::$writer->id, 5, "Bad\u{202E}\nname");
		$this->assertSame('Bad name (for ' . self::$writer->displayName . ')', $service->label());
		$this->assertSame('Assistant (for ' . self::$writer->displayName . ')', (new TestAgentService((int) self::$writer->id, 5, "\n"))->label());
	}

	/**
	 * A key of a user, not saved
	 *
	 * @param bool|null $mayWrite Whether files are picked with write access. Null for a key without files.
	 */
	private function key(User $user, ?bool $mayWrite): McpKey
	{
		$key = new McpKey();
		$key->userId = (string) $user->id;
		$key->name = 'Claude';
		if (isset($mayWrite)) {
			$entity = new McpKeyEntity($key);
			$entity->entityTypeId = (string) Folder::entityType()->getId();
			$entity->entityId = FilesToolProvider::ALL;
			$entity->mayWrite = $mayWrite;
			$key->entities = [$entity];
		}
		return $key;
	}

	private function toolNames(McpKey $key): array
	{
		return array_map(fn($t) => $t->getName(), (new DocumentToolProvider())->getTools($key, $key->getItems(Folder::entityType()->getId())));
	}

	public function testToolsFollowTheFilesItem(): void
	{
		if (!class_exists(McpKey::class)) {
			$this->markTestSkipped('The MCP module is required');
		}

		$provider = new DocumentToolProvider();
		$this->assertSame([], $provider->getPickableItems());
		$this->assertSame((new FilesToolProvider())->mayPick(FilesToolProvider::ALL, true), $provider->mayPick(FilesToolProvider::ALL, true));
		$this->assertFalse($provider->mayPick('123', false));

		self::actAs((int) self::$writer->id);
		$this->assertSame(['document_read', 'spreadsheet_read', 'presentation_read'], $this->toolNames($this->key(self::$writer, false)));
		$this->assertSame(['document_read', 'spreadsheet_read', 'presentation_read', 'document_edit', 'spreadsheet_comment', 'presentation_comment'], $this->toolNames($this->key(self::$writer, true)));
		$this->assertSame([], $this->toolNames($this->key(self::$writer, null)));
	}

	public static function toolGuardProvider(): array
	{
		$cases = [
			'key without files' => ['writer', null, true, 'Files aren\'t allowed'],
			'read-only key edits' => ['writer', false, true, 'may only read'],
			'reader edits' => ['reader', true, true, 'permission to change'],
			'stranger reads' => ['stranger', true, false, 'wasn\'t found'],
		];
		$tools = [
			'document' => [ReadDocument::class, EditDocument::class],
			'spreadsheet' => [ReadSpreadsheet::class, CommentSpreadsheet::class],
			'presentation' => [ReadPresentation::class, CommentPresentation::class],
		];
		$provided = [];
		foreach ($tools as $kind => [$read, $edit]) {
			foreach ($cases as $name => [$user, $mayWrite, $isEdit, $error]) {
				$provided[$kind . ': ' . $name] = [$user, $mayWrite, $isEdit ? $edit : $read, $error];
			}
		}
		return $provided;
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('toolGuardProvider')]
	public function testToolGuards(string $user, ?bool $mayWrite, string $toolClass, string $error): void
	{
		if (!class_exists(McpKey::class)) {
			$this->markTestSkipped('The MCP module is required');
		}

		$user = self::$$user;
		$this->openBy($user);
		self::actAs((int) $user->id);
		$key = $this->key($user, $mayWrite);
		$tool = new $toolClass($key);

		try {
			$tool->call(['fileId' => (string) self::$file->id, 'operations' => self::EDIT]);
			$this->fail('No ToolError');
		} catch (ToolError $e) {
			$this->assertStringContainsString($error, $e->getMessage());
		}
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('documentserver_agent_job')->where(['fileId' => self::$file->id])->single());
	}

	public function testToolErrorsForTheModel(): void
	{
		if (!class_exists(McpKey::class)) {
			$this->markTestSkipped('The MCP module is required');
		}

		// Open by someone else: the message of the service reaches the model
		$this->openBy(self::$reader);
		self::actAs((int) self::$writer->id);
		$this->expectException(ToolError::class);
		$this->expectExceptionMessage('open in the editor by other people');
		(new ReadDocument($this->key(self::$writer, false)))->call(['fileId' => (string) self::$file->id]);
	}
}
