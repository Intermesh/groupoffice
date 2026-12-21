<?php
namespace go\modules\community\documentserver\mcp;

use go\core\auth\TemporaryState;
use go\core\event\Listeners;
use go\core\model\User;
use go\core\util\ActiveItem;
use go\modules\community\files\mcp\FilesToolProvider;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\Module as FilesModule;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\Server;
use go\modules\community\documentserver\agent\AgentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../community/mcp/McpFixtureTrait.php';

/**
 * The document tools share the "All files" item with the files tools. Whichever module adds its provider first, the
 * item is picked and checked once, and a key gets both sets of tools.
 */
class DocumentToolProviderTest extends TestCase
{
	use \go\modules\community\mcp\McpFixtureTrait;

	private $authState;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(Server::class)) {
			self::markTestSkipped('The MCP module is required');
		}
		self::setUpMcp();
	}

	public static function tearDownAfterClass(): void
	{
		Listeners::get()->clear();
		if (class_exists(Server::class)) {
			self::tearDownMcp();
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		// Listeners added at runtime last until the listeners are loaded again
		Listeners::get()->clear();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		McpKey::delete(['userId' => self::$mcpUser->id]);
		go()->setAuthState($this->authState);
	}

	/**
	 * The documentserver module only adds its provider when it's available, which it isn't in the tests
	 */
	public static function onMcpToolProviders(\go\core\util\ArrayObject $providers): void
	{
		$providers[] = new DocumentToolProvider();
	}

	public static function orders(): array
	{
		return [
			'files first' => [true],
			'documents first' => [false],
		];
	}

	#[DataProvider('orders')]
	public function testBothProvidersShareAllFiles(bool $filesFirst): void
	{
		// Only the listeners of this test, in its order, not those of the installed modules
		(new \ReflectionProperty(Listeners::class, 'listeners'))->setValue(Listeners::get(), []);
		$listeners = [[FilesModule::class, 'onMcpToolProviders'], [self::class, 'onMcpToolProviders']];
		foreach ($filesFirst ? $listeners : array_reverse($listeners) as [$class, $method]) {
			Server::on(Server::EVENT_TOOL_PROVIDERS, $class, $method);
		}
		$this->assertInstanceOf($filesFirst ? FilesToolProvider::class : DocumentToolProvider::class, Server::toolProvider(FileNode::entityType()->getId()));

		go()->setAuthState(new TemporaryState(self::$mcpUser->id));
		\GO::session()->setCurrentUser(self::$mcpUser->id);

		// The picker lists the items of every provider, see McpKeyController::entities(): "All files" once
		$items = [];
		foreach (Server::toolProviders() as $provider) {
			array_push($items, ...$provider->getPickableItems());
		}
		$this->assertSame([FilesToolProvider::ALL], array_column($items, 'entityId'));

		$key = new McpKey();
		$key->name = uniqid('key');
		$key->setValues(['entities' => [['entityTypeId' => (string) FileNode::entityType()->getId(), 'entityId' => FilesToolProvider::ALL, 'mayWrite' => true]]]);
		$this->assertTrue($key->save(), $key->getValidationErrorsAsString());

		// An item that neither provider knows
		$bad = new McpKey();
		$bad->name = uniqid('key');
		$bad->setValues(['entities' => [['entityTypeId' => (string) FileNode::entityType()->getId(), 'entityId' => '123', 'mayWrite' => false]]]);
		$this->assertFalse($bad->save());

		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], []);
		$names = array_column($response['body']['result']['tools'], 'name');
		foreach (['files_list', 'files_upload', 'document_read', 'document_edit'] as $name) {
			$this->assertContains($name, $names);
		}
		$this->assertSame(count($names), count(array_unique($names)), 'Every tool once');
	}

	/**
	 * A file in the home folder of a user, deleted by the test
	 */
	private static function homeFile(User $user, string $name): FileInfo
	{
		go()->setAuthState(new TemporaryState($user->id));
		$files = FilesService::get();
		return $files->add($files->homeFolder((int) $user->id)->id, 'content', $name);
	}

	/**
	 * A key of the MCP user with "All files", deleted in tearDown()
	 */
	private static function allFilesKey(): McpKey
	{
		go()->setAuthState(new TemporaryState(self::$mcpUser->id));
		$key = new McpKey();
		$key->name = uniqid('key');
		$key->setValues(['entities' => [['entityTypeId' => (string) FileNode::entityType()->getId(), 'entityId' => FilesToolProvider::ALL, 'mayWrite' => false]]]);
		self::assertTrue($key->save(), $key->getValidationErrorsAsString());
		return $key;
	}

	/**
	 * The editor makes the document the active item, so the assistant finds the document the user works in
	 */
	public function testActiveItemIsTheDocumentTheUserMayRead(): void
	{
		Server::on(Server::EVENT_TOOL_PROVIDERS, FilesModule::class, 'onMcpToolProviders');
		Server::on(Server::EVENT_TOOL_PROVIDERS, self::class, 'onMcpToolProviders');

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$stranger = self::createMcpUser('dsstranger');
		$file = null;
		$other = null;
		try {
			$other = self::homeFile($stranger, 'other.docx');
			$file = self::homeFile(self::$mcpUser, 'open.docx');

			$key = self::allFilesKey();
			$noFiles = self::createMcpKey(['Note' => false]);
			$provider = new DocumentToolProvider();
			$id = ['fileId' => (int) $file->id];

			$this->assertSame($id, $provider->resolveActiveItem($key, AgentService::ACTIVE_ITEM_ENTITY, $id));
			$this->assertSame($id, $provider->resolveActiveItem($key, AgentService::ACTIVE_ITEM_ENTITY, ['fileId' => (string) $file->id]));

			// Not a document, or a key without the document tools
			$this->assertNull($provider->resolveActiveItem($key, 'Email', $id));
			$this->assertNull($provider->resolveActiveItem($key, AgentService::ACTIVE_ITEM_ENTITY, (string) $file->id));
			$this->assertNull($provider->resolveActiveItem($key, AgentService::ACTIVE_ITEM_ENTITY, ['fileId' => '1 OR 1']));
			$this->assertNull($provider->resolveActiveItem($noFiles, AgentService::ACTIVE_ITEM_ENTITY, $id));

			// A file the user may not read
			$this->assertNull($provider->resolveActiveItem($key, AgentService::ACTIVE_ITEM_ENTITY, ['fileId' => (int) $other->id]));

			// Through the tool
			ActiveItem::set((int) self::$mcpUser->id, AgentService::ACTIVE_ITEM_ENTITY, $id, 'open.docx');
			$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'get_active_item', 'arguments' => []]], []);
			$result = json_decode($response['body']['result']['content'][0]['text'], true);
			$this->assertSame(AgentService::ACTIVE_ITEM_ENTITY, $result['activeItem']['entity'] ?? null, json_encode($result));
			$this->assertSame($id, $result['activeItem']['id']);
			$this->assertSame('open.docx', $result['activeItem']['title']);
		} finally {
			ActiveItem::clear((int) self::$mcpUser->id);
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			// Deleting a user deletes the home folder
			if ($file) {
				FilesService::system()->deleteFolders([FilesService::system()->homeFolder((int) self::$mcpUser->id)->id]);
			}
			User::delete(['id' => $stranger->id]);
		}
	}
}
