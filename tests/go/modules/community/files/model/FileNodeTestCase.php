<?php

namespace go\modules\community\files\model;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\jmap\Response;
use go\core\jmap\Router;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\files\http\NodeContent;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Fixtures for FileNode tests: a top-level folder with its own ACL, where the manager may manage, the writer may write,
 * the reader may read and the stranger has no access, and helpers to call JMAP methods as them
 */
abstract class FileNodeTestCase extends TestCase
{
	protected static User $manager;
	protected static User $writer;
	protected static User $reader;
	protected static User $stranger;
	private static string $language;

	private $authState;
	protected FileNode $root;

	public static function setUpBeforeClass(): void
	{
		// Acting as a new user switches to the language of that user
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::$manager = self::newUser();
			self::$writer = self::newUser();
			self::$reader = self::newUser();
			self::$stranger = self::newUser();
		} catch (Throwable $e) {
			self::cleanUpUsers();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::cleanUpUsers();
		} finally {
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUpUsers(): void
	{
		foreach (['manager', 'writer', 'reader', 'stranger'] as $user) {
			if (isset(self::$$user)) {
				User::delete(['id' => self::$$user->id]);
			}
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		$this->root = $this->createRoot();
	}

	protected function tearDown(): void
	{
		foreach ($this->tmpFiles as $path) {
			if (is_file($path)) {
				unlink($path);
			}
		}
		$this->tmpFiles = [];
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			if (isset($this->root)) {
				// what went to the trash from this test, which would clash with the names of other tests there
				$trashed = go()->getDbConnection()->selectSingleValue('nodeId')->from('files_trash')
					->where('originalPath', 'LIKE', '%"id":"' . $this->root->id . '"%')->all();
				if ($trashed) {
					FileNode::delete(['id' => $trashed]);
				}
				FileNode::delete(['id' => $this->root->id]);
			}
		} finally {
			go()->setAuthState($this->authState);
		}
	}

	protected static function newUser(): User
	{
		$name = uniqid('filenode');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	/** @var string[] */
	private array $tmpFiles = [];

	/**
	 * Send a request for the content of a node as a user
	 *
	 * @return array{0: ?int, 1: string} The status and the body
	 */
	protected function request(int $userId, string $id, string $method, array $headers = [], string $body = ''): array
	{
		$input = tempnam(sys_get_temp_dir(), 'filecontent');
		$this->tmpFiles[] = $input;
		file_put_contents($input, $body);

		self::actAs($userId);
		ob_start();
		try {
			NodeContent::handle($id, $method, $headers, $input);
		} finally {
			$output = ob_get_clean();
			self::actAs(\go\core\model\User::ID_SUPER_ADMIN);
		}
		return [NodeContent::$lastStatus, $output];
	}

	protected static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	protected function createRoot(): FileNode
	{
		$root = new FileNode();
		$root->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => uniqid('filenodetest')]);
		$root->setAcl([
			self::$manager->getPersonalGroup()->id => Acl::LEVEL_MANAGE,
			self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ,
		]);
		$this->assertTrue($root->save(), $root->getValidationErrorsAsString());
		return $root;
	}

	/**
	 * Call a JMAP method as a user
	 */
	protected function call(int $userId, string $method, array $params): array
	{
		$response = $this->callRaw($userId, $method, $params);
		$this->assertSame($method, $response[0], json_encode($response));
		return $response[1];
	}

	/**
	 * Call a JMAP method as a user, and return the response as the client gets it: the name and the arguments, also of
	 * an error
	 */
	protected function callRaw(int $userId, string $method, array $params): array
	{
		self::actAs($userId);
		try {
			ob_start();
			(new Router())->run([[$method, $params, 'c1']], false);
			ob_end_clean();
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
		$responses = Response::get()->getData();
		return json_decode(json_encode(end($responses)), true);
	}

	/**
	 * Create nodes as a user, and return the results of FileNode/set by creation ID
	 */
	protected function create(int $userId, array $create): array
	{
		return $this->call($userId, 'FileNode/set', ['create' => $create]);
	}

	/**
	 * Create a folder as the admin and return its ID
	 */
	protected function folder(string $name, ?string $parentId = null, array $props = []): string
	{
		$node = new FileNode();
		$node->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => $name, 'parentId' => $parentId ?? $this->root->id] + $props);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		return $node->id;
	}

	/**
	 * Upload a blob as a user, who may then reference it
	 */
	protected function blobId(string $content, int $userId = User::ID_SUPER_ADMIN): string
	{
		self::actAs($userId);
		try {
			$blob = Blob::fromString($content);
			$blob->name = 'test.txt';
			$blob->type = 'text/plain';
			$this->assertTrue($blob->save());
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
		return $blob->id;
	}

	protected function file(string $name, string $parentId): string
	{
		$node = new FileNode();
		$node->setValues(['@type' => FileNode::TYPE_FILE, 'name' => $name, 'parentId' => $parentId, 'blobId' => $this->blobId($name)]);
		$this->assertTrue($node->save(), $node->getValidationErrorsAsString());
		return $node->id;
	}

	protected function aclIdOf(string $id): int
	{
		return (int) go()->getDbConnection()->selectSingleValue('aclId')->from('files_node')->where('id', '=', $id)->single();
	}

	/**
	 * @return array<int, int> group ID => level
	 */
	protected function groupLevels(int $aclId): array
	{
		$rows = go()->getDbConnection()->select('groupId, level')->from('core_acl_group')
			->where('aclId', '=', $aclId)->orderBy(['groupId' => 'ASC'])->all();
		return array_column($rows, 'level', 'groupId');
	}

	/**
	 * @return array<int, int> ancestor ID => depth
	 */
	protected function ancestorsOf(string $id): array
	{
		$rows = go()->getDbConnection()->select('ancestorId, depth')->from('files_node_tree')
			->where('nodeId', '=', $id)->all();
		return array_column($rows, 'depth', 'ancestorId');
	}
}
