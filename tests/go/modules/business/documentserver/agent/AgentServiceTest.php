<?php
namespace go\modules\business\documentserver\agent;

use GO\Base\Model\Acl as LegacyAcl;
use GO\Files\Mcp\FilesToolProvider;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use go\core\model\User;
use go\modules\business\documentserver\DocumentServerFixtureTrait;
use go\modules\business\documentserver\mcp\DocumentToolProvider;
use go\modules\business\documentserver\mcp\EditDocument;
use go\modules\business\documentserver\mcp\ReadDocument;
use go\modules\business\documentserver\model\Audit;
use go\modules\business\documentserver\model\Author;
use go\modules\business\documentserver\model\DocumentAgentJob;
use go\modules\business\documentserver\model\EditSession;
use go\modules\business\documentserver\model\Settings;
use go\modules\business\mcp\model\McpKey;
use go\modules\business\mcp\model\McpKeyEntity;
use go\modules\business\mcp\tool\ToolError;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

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

			self::grantModuleRights([self::$owner, self::$writer, self::$reader, self::$stranger]);

			self::$plugins = (bool) Settings::get()->customizationPlugins;

			// For the tools, which use keys of the MCP module
			$mcpSql = go()->getEnvironment()->getInstallPath() . '/go/modules/business/mcp/install/install.sql';
			if (is_file($mcpSql)) {
				self::actAs(User::ID_SUPER_ADMIN);
				self::installModuleTables('business', 'mcp', $mcpSql);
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
		self::$writer = self::$reader = self::$stranger = self::$sheet = null;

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
		$db->delete('documentserver_agent_job', ['fileId' => self::$file->id])->execute();
		$db->delete('documentserver_session', ['fileId' => self::$file->id])->execute();
		$db->delete('documentserver_audit', ['fileId' => [self::$file->id, self::$sheet->id]])->execute();
		$db->update('fs_files', ['locked_user_id' => 0, 'lock_id' => null], ['id' => self::$file->id])->execute();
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

	private function file(): File
	{
		return File::model()->findByPk(self::$file->id, false, true);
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

	private function lastAudit(): array
	{
		return go()->getDbConnection()->select('action, userId, authorId, details')->from('documentserver_audit')
			->where(['fileId' => self::$file->id])->orderBy(['id' => 'DESC'])->single();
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

		$result = $service->edit($this->file(), self::EDIT);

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

		$result = $service->read($this->file());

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

		$this->assertSame(1, $service->edit($this->file(), self::EDIT)['applied']);
	}

	public function testRefusedWhenOnlyOthersHaveItOpen(): void
	{
		$this->openBy(self::$reader);
		$service = $this->service(self::$writer);
		$this->assertAgentError('open in the editor by other people', fn() => $service->edit($this->file(), self::EDIT));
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
		$this->assertSame('editor', $service->read($this->file())['source']);
	}

	/**
	 * Euro-Office names the users in the answer, which is newer than the last callback
	 */
	public function testDocumentServerUsersCountOverCallbacks(): void
	{
		$this->openBy(self::$writer);
		$service = $this->service(self::$writer);
		$service->info = ['error' => 0, 'users' => [Author::user((int) self::$reader->id)]];
		$this->assertAgentError('open in the editor by other people', fn() => $service->edit($this->file(), self::EDIT));
	}

	public function testRefusedWhenNotOpen(): void
	{
		$service = $this->service(self::$writer);
		$this->assertAgentError('Open "document.docx" in the editor', fn() => $service->edit($this->file(), self::EDIT));
		$this->assertSame('not open', json_decode($this->lastAudit()['details'], true)['reason']);
	}

	public function testReaderMayNotEdit(): void
	{
		$this->openBy(self::$reader);
		$service = $this->service(self::$reader);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('You may not change', fn() => $service->edit($this->file(), self::EDIT));
		$this->assertRefused('read only');
	}

	public function testStrangerFindsNothing(): void
	{
		$this->openBy(self::$stranger);
		$service = $this->service(self::$stranger);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('wasn\'t found', fn() => $service->read($this->file()));
		$this->assertRefused('no permission');
	}

	public function testOnlyTextDocuments(): void
	{
		$service = $this->service(self::$writer);
		$this->assertAgentError('Only text documents', fn() => $service->read(File::model()->findByPk(self::$sheet->id, false, true)));
	}

	public function testLockedByAnother(): void
	{
		$this->openBy(self::$writer);
		go()->getDbConnection()->update('fs_files', ['locked_user_id' => self::$owner->id, 'lock_id' => 'someone'], ['id' => self::$file->id])->execute();
		$service = $this->service(self::$writer);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('is locked', fn() => $service->edit($this->file(), self::EDIT));
		$this->assertRefused('locked');
	}

	public function testInvalidOperations(): void
	{
		$service = $this->service(self::$writer);
		$this->assertAgentError('"type" must be one of', fn() => $service->edit($this->file(), [['type' => 'runMacro']]));
	}

	public function testRefusedWhenPluginsAreOff(): void
	{
		$this->openBy(self::$writer);
		$settings = Settings::get();
		$settings->customizationPlugins = false;
		$this->assertTrue($settings->save());

		$service = $this->service(self::$writer);
		$this->assertFalse(AgentService::isAvailable());
		$this->assertAgentError('turned off plugins', fn() => $service->read($this->file()));
	}

	public function testEditorDoesNotRespond(): void
	{
		$this->openBy(self::$writer);
		$service = $this->service(self::$writer);
		$this->assertAgentError('Read the document before you try again', fn() => $service->edit($this->file(), self::EDIT));
		$this->assertSame('expired', json_decode($this->lastAudit()['details'], true)['status']);
	}

	public function testPartialFailure(): void
	{
		$this->openBy(self::$writer);
		$service = $this->service(self::$writer);
		$service->tab = $this->tab(self::$writer, ['ok' => false, 'applied' => 2, 'error' => 'Operation 2: "x" wasn\'t found.']);
		$this->assertAgentError('The first 2 operations were made', fn() => $service->edit($this->file(), self::EDIT));
	}

	public function testOneJobAtATime(): void
	{
		$this->openBy(self::$writer);
		$busy = DocumentAgentJob::make((int) self::$file->id, (int) self::$owner->id, null, Author::agent(0, (int) self::$owner->id), 'Other', DocumentAgentJob::KIND_READ, []);
		$this->assertTrue($busy->save());

		$service = $this->service(self::$writer);
		$service->tab = fn() => $this->fail('A job was made');
		$this->assertAgentError('already working', fn() => $service->read($this->file()));

		// A job that nobody finished doesn't block forever
		go()->getDbConnection()->update('documentserver_agent_job', ['createdAt' => new \go\core\util\DateTime('-2 minutes')], ['id' => $busy->id])->execute();
		$service->tab = $this->tab(self::$writer, ['ok' => true, 'data' => []]);
		$this->assertSame('editor', $service->read($this->file())['source']);
		$this->assertSame(DocumentAgentJob::STATUS_EXPIRED, DocumentAgentJob::findById($busy->id)->status);
	}

	/**
	 * The editor of a user without the MCP module doesn't load the plugin or look for jobs
	 */
	public function testNotAvailableWithoutTheMcpModule(): void
	{
		self::actAs((int) self::$writer->id);
		$this->assertFalse(\go\core\model\Module::isAvailableFor('business', 'mcp'));
		$this->assertFalse(AgentService::isAvailable());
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
		$this->assertSame(['document_read'], $this->toolNames($this->key(self::$writer, false)));
		$this->assertSame(['document_read', 'document_edit'], $this->toolNames($this->key(self::$writer, true)));
		$this->assertSame([], $this->toolNames($this->key(self::$writer, null)));
	}

	public static function toolGuardProvider(): array
	{
		return [
			'key without files' => ['writer', null, true, 'Files aren\'t allowed'],
			'read-only key edits' => ['writer', false, true, 'may only read'],
			'reader edits' => ['reader', true, true, 'permission to change'],
			'stranger reads' => ['stranger', true, false, 'wasn\'t found'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('toolGuardProvider')]
	public function testToolGuards(string $user, ?bool $mayWrite, bool $edit, string $error): void
	{
		if (!class_exists(McpKey::class)) {
			$this->markTestSkipped('The MCP module is required');
		}

		$user = self::$$user;
		$this->openBy($user);
		self::actAs((int) $user->id);
		$key = $this->key($user, $mayWrite);
		$tool = $edit ? new EditDocument($key) : new ReadDocument($key);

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

		// Not open: the message of the service reaches the model
		self::actAs((int) self::$writer->id);
		$this->expectException(ToolError::class);
		$this->expectExceptionMessage('in the editor of GroupOffice');
		(new ReadDocument($this->key(self::$writer, false)))->call(['fileId' => (string) self::$file->id]);
	}
}
