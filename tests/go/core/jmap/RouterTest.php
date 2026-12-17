<?php
namespace go\core\jmap;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RouterTest extends TestCase
{
	private $authState;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
	}

	private function callRouter(string $method, array $params = []): array
	{
		[$output, $responses] = $this->callRouterMulti([[$method, $params, 'c1']]);
		return [$output, end($responses)];
	}

	/**
	 * Run several method calls in one request
	 *
	 * @return array [output, responses of these calls]
	 */
	private function callRouterMulti(array $calls): array
	{
		// not logged in, like an anonymous web request
		unset($_COOKIE['accessToken']);
		go()->setAuthState(new State());

		ob_start();
		(new Router())->run($calls, false);
		$output = ob_get_clean();

		return [$output, array_slice(Response::get()->getData(), -count($calls))];
	}

	/**
	 * The history stores the request ID with a change, so a caller like an AI assistant can be recognized
	 */
	public function testRequestIdPrefix(): void
	{
		$router = new Router();
		$router->requestIdPrefix = 'MCP: Test assistant';
		$router->run([['Core/echo', ['a' => 1], 'c1']], false);

		$this->assertSame('MCP: Test assistant JMAP Core/echo', go()->getDebugger()->getRequestId());

		(new Router())->run([['Core/echo', [], 'c2']], false);
		$this->assertSame('JMAP Core/echo', go()->getDebugger()->getRequestId());
	}

	public static function cliMethods(): array
	{
		return [
			['core/cli/System/checkLicense'],
			['core/cli/System/upgrade'],
			['core/cli/System/runCron'],
			['core/CLI/System/checkLicense'],
			['community/addressbook/cli/AddressBook/checkLicense'],
		];
	}

	#[DataProvider('cliMethods')]
	public function testCliControllersAreNeverRoutedToByJmap(string $method)
	{
		[$output, $response] = $this->callRouter($method);

		$this->assertSame('', $output, 'The controller method must not have run');
		$this->assertSame('error', $response[0]);
		$this->assertStringContainsString('not found', $response[1]['message']);
	}

	public function testRegularMethodsStillRoute()
	{
		[, $response] = $this->callRouter('Core/echo', ['foo' => 'bar']);

		$this->assertSame(['foo' => 'bar'], $response[1]);
	}

	public static function invalidMethods(): array
	{
		return [
			// magic methods
			['User/__construct'],
			['community/notes/Note/__construct'],
			// a "\" in the route could reach classes outside the controller namespace
			['community/notes/controller\\Note/query'],
		];
	}

	#[DataProvider('invalidMethods')]
	public function testOnlyPublicControllerMethodsAreRouted(string $method)
	{
		[$output, $response] = $this->callRouter($method);

		$this->assertSame('', $output, 'The controller method must not have run');
		$this->assertSame('error', $response[0]);
		$this->assertStringContainsString('Bad request', $response[1]['message']);
	}

	public function testControllerAuthenticates()
	{
		[, $response] = $this->callRouter('User/get');

		$this->assertSame('error', $response[0]);
		$this->assertStringContainsString('Unauthorized', $response[1]['message']);
	}

	public static function switchUserMethods(): array
	{
		return [
			['community/test/SwitchUser/whoAmI'],
			['community/test/SwitchUser/fail'],
		];
	}

	/**
	 * A controller that authenticates with its own token, like WOPI, must not authenticate the next methods
	 */
	#[DataProvider('switchUserMethods')]
	public function testMethodCannotChangeUserForNextMethods(string $method)
	{
		[, $responses] = $this->callRouterMulti([
			[$method, [], 'c1'],
			['User/get', ['ids' => [1]], 'c2']
		]);

		$this->assertSame('error', $responses[1][0]);
		$this->assertStringContainsString('Unauthorized', $responses[1][1]['message']);
		$this->assertFalse(go()->getAuthState()->isAuthenticated());
	}

	public function testMethodCannotChangeLegacySessionUser()
	{
		$hadSession = isset($_SESSION['GO_SESSION']);
		$hadUserId = $hadSession && array_key_exists('user_id', $_SESSION['GO_SESSION']);
		$userId = $_SESSION['GO_SESSION']['user_id'] ?? null;
		unset($_SESSION['GO_SESSION']['user_id']);

		try {
			[, $responses] = $this->callRouterMulti([['community/test/SwitchUser/whoAmI', [], 'c1']]);

			// The method itself ran as the switched user
			$this->assertEquals(1, $responses[0][1]['legacyUserId']);
			$this->assertArrayNotHasKey('user_id', $_SESSION['GO_SESSION']);
		} finally {
			if ($hadUserId) {
				$_SESSION['GO_SESSION']['user_id'] = $userId;
			} else if(!$hadSession) {
				unset($_SESSION['GO_SESSION']);
			}
		}
	}

	/**
	 * A set call can refer to an entity created by an earlier call in the same request with "#<creation id>"
	 */
	public function testCreationIdReferences(): void
	{
		$router = new Router();
		$router->run([
			['NoteBook/set', ['create' => ['nb' => ['name' => 'Creation id test']]], 'c1'],
			// "#nb" is the notebook above, "#ff0000" isn't a creation ID and stays
			['Note/set', ['create' => ['n' => ['noteBookId' => '#nb', 'name' => '#ff0000', 'content' => 'Created']]], 'c2'],
			['Note/set', ['update' => ['#n' => ['content' => 'Updated']]], 'c3'],
			['Note/get', ['ids' => ['#n'], 'properties' => ['noteBookId', 'name', 'content']], 'c4'],
		], false);
		[$book, $note, $update, $get] = array_slice(Response::get()->getData(), -4);

		$bookId = $book[1]['created']['nb']['id'] ?? null;
		try {
			$this->assertNotNull($bookId, json_encode($book));
			$noteId = $note[1]['created']['n']['id'] ?? null;
			$this->assertNotNull($noteId, json_encode($note));
			$this->assertSame(['nb' => $bookId, 'n' => $noteId], $router->getCreatedIds());

			$this->assertSame("Note/set", $update[0], json_encode($update));
			$this->assertArrayHasKey($noteId, $update[1]["updated"], json_encode($update));

			$this->assertCount(1, $get[1]['list'], json_encode($get));
			$this->assertEquals($bookId, $get[1]['list'][0]['noteBookId']);
			$this->assertSame('#ff0000', $get[1]['list'][0]['name']);
			$this->assertSame('Updated', $get[1]['list'][0]['content']);

			// Creation IDs are only known in the request that created them
			$next = new Router();
			$next->run([['Note/get', ['ids' => ['#n']], 'c5']], false);
			$data = Response::get()->getData();
			$response = end($data);
			$this->assertSame(['#n'], $response[1]['notFound']);
			$this->assertSame([], $next->getCreatedIds());
		} finally {
			if ($bookId) {
				\go\modules\community\notes\model\NoteBook::delete(['id' => $bookId]);
			}
		}
	}

	/**
	 * A method can add the response of an implicit call, like EmailSubmission/set makes Email/set (RFC 8621). It follows
	 * the response of the method, with the same call ID, and a result reference picks it by its name. A method that
	 * fails doesn't add it.
	 */
	public function testFollowUpResponses(): void
	{
		$router = new Router();
		$router->run([
			['community/test/FollowUp/set', ['echo' => 'first', 'create' => ['c1' => []]], 'c1'],
			['community/test/FollowUp/set', ['echo' => 'failed', 'fail' => true], 'c2'],
			['community/test/FollowUp/set', ['#echo' => ['resultOf' => 'c1', 'name' => 'community/test/FollowUp/implicit', 'path' => '/echo']], 'c3'],
			['community/test/FollowUp/set', ['#echo' => ['resultOf' => 'c1', 'name' => 'community/test/FollowUp/set', 'path' => '/created/c1/id']], 'c4'],
		], false);
		$responses = array_slice(Response::get()->getData(), -7);

		$this->assertSame([
			['community/test/FollowUp/set', 'c1'],
			['community/test/FollowUp/implicit', 'c1'],
			['error', 'c2'],
			['community/test/FollowUp/set', 'c3'],
			['community/test/FollowUp/implicit', 'c3'],
			['community/test/FollowUp/set', 'c4'],
			['community/test/FollowUp/implicit', 'c4'],
		], array_map(fn($response) => [$response[0], $response[2]], $responses), json_encode($responses));
		$this->assertSame(['echo' => 'first'], $responses[1][1]);
		$this->assertSame(['echo' => 'first'], $responses[4][1]);
		$this->assertSame(['echo' => 'id-of-c1'], $responses[6][1]);
		// the response of the method itself registers its creation IDs
		$this->assertSame(['c1' => 'id-of-c1'], $router->getCreatedIds());
	}

	/**
	 * A follow-up added outside a method call, like by a controller called directly, isn't added to the next call. A
	 * reference by a name that a call with more responses doesn't have is refused.
	 */
	public function testStaleFollowUpAndUnknownName(): void
	{
		Response::get()->addFollowUp('community/test/FollowUp/stale', ['echo' => 'stale']);
		(new Router())->run([
			['community/test/FollowUp/set', ['echo' => 'first'], 'c1'],
			['community/test/FollowUp/set', ['#echo' => ['resultOf' => 'c1', 'name' => 'Unknown/set', 'path' => '/echo']], 'c2'],
		], false);
		$responses = array_slice(Response::get()->getData(), -3);

		$this->assertSame([
			['community/test/FollowUp/set', 'c1'],
			['community/test/FollowUp/implicit', 'c1'],
			['error', 'c2'],
		], array_map(fn($response) => [$response[0], $response[2]], $responses), json_encode($responses));
		$this->assertSame('invalidResultReference', $responses[2][1]['type']);
	}

	/**
	 * Only params that hold IDs are resolved, so a reference can't replace a limit
	 */
	public function testCreationIdsOnlyReplaceIds(): void
	{
		$router = new Router();
		$router->run([
			['NoteBook/set', ['create' => ['nb' => ['name' => 'Creation id test']]], 'c1'],
			['Note/query', ['filter' => ['noteBookId' => '#nb']], 'c2'],
		], false);
		[$book, $query] = array_slice(Response::get()->getData(), -2);

		$bookId = $book[1]['created']['nb']['id'] ?? null;
		try {
			$this->assertNotNull($bookId, json_encode($book));
			$this->assertSame('Note/query', $query[0], json_encode($query));
			$this->assertSame([], $query[1]['ids'], 'The filter must not be resolved');
		} finally {
			if ($bookId) {
				\go\modules\community\notes\model\NoteBook::delete(['id' => $bookId]);
			}
		}
	}

	public function testEntityControllerClass(): void
	{
		$this->assertEquals(
			\go\modules\community\notes\controller\Note::class,
			Router::entityControllerClass(\go\modules\community\notes\model\Note::entityType())
		);
	}

	public function testGetEntityMethods(): void
	{
		$methods = Router::getEntityMethods(\go\modules\community\notes\model\Note::entityType());

		foreach (['get', 'query', 'set', 'changes'] as $method) {
			$this->assertArrayHasKey($method, $methods);
		}
		$this->assertEquals(Router::STANDARD_METHODS['get'], $methods['get']);

		// Constructors, static and non public methods can't be called through JMAP
		$this->assertArrayNotHasKey('__construct', $methods);
		$this->assertArrayNotHasKey('onEntitySave', $methods);
		$this->assertArrayNotHasKey('canDestroy', $methods);
	}

	public function testListedMethodsAreRoutable(): void
	{
		$type = \go\modules\community\notes\model\Note::entityType();
		$controller = Router::entityControllerClass($type);

		$this->assertTrue(Router::isRoutableController($controller));
		foreach (array_keys(Router::getEntityMethods($type)) as $method) {
			$this->assertTrue((new \ReflectionMethod($controller, $method))->isPublic(), $method);
		}
	}
}
