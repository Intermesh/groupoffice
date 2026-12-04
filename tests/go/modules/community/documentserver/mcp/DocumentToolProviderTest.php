<?php
namespace go\modules\community\documentserver\mcp;

use go\core\auth\TemporaryState;
use go\core\event\Listeners;
use go\core\model\User;
use GO\Files\FilesModule;
use GO\Files\Mcp\FilesToolProvider;
use GO\Files\Model\Folder;
use go\modules\business\mcp\model\McpKey;
use go\modules\business\mcp\Server;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../business/mcp/McpFixtureTrait.php';

/**
 * The document tools share the "All files" item with the files tools. Whichever module adds its provider first, the
 * item is picked and checked once, and a key gets both sets of tools.
 */
class DocumentToolProviderTest extends TestCase
{
	use \go\modules\business\mcp\McpFixtureTrait;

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
	 * The documentserver module only adds its provider with a license, which the tests don't have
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
		$listeners = [[FilesModule::class, 'onMcpToolProviders'], [self::class, 'onMcpToolProviders']];
		foreach ($filesFirst ? $listeners : array_reverse($listeners) as [$class, $method]) {
			Server::on(Server::EVENT_TOOL_PROVIDERS, $class, $method);
		}
		$this->assertInstanceOf($filesFirst ? FilesToolProvider::class : DocumentToolProvider::class, Server::toolProvider(Folder::entityType()->getId()));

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
		$key->setValues(['entities' => [['entityTypeId' => (string) Folder::entityType()->getId(), 'entityId' => FilesToolProvider::ALL, 'mayWrite' => true]]]);
		$this->assertTrue($key->save(), $key->getValidationErrorsAsString());

		// An item that neither provider knows
		$bad = new McpKey();
		$bad->name = uniqid('key');
		$bad->setValues(['entities' => [['entityTypeId' => (string) Folder::entityType()->getId(), 'entityId' => '123', 'mayWrite' => false]]]);
		$this->assertFalse($bad->save());

		$response = (new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []], []);
		$names = array_column($response['body']['result']['tools'], 'name');
		foreach (['files_list', 'files_upload', 'document_read', 'document_edit'] as $name) {
			$this->assertContains($name, $names);
		}
		$this->assertSame(count($names), count(array_unique($names)), 'Every tool once');
	}
}
