<?php
namespace go\modules\legacy\core;

use GO\Base\Exception\SecurityTokenMismatch;
use GO\Core\Controller\CronController;
use GO\Core\Controller\MaintenanceController;
use GO\Files\Controller\FolderController;
use go\core\jmap\State;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Requests of the old framework that don't authenticate with an "Authorization" header need the security token of the
 * session, so another website can't make them for a user who is logged in.
 */
class SecurityTokenExceptionsTest extends TestCase
{
	private $authState;
	private $session;
	private $request;
	private $server;
	private $post;
	private $debug;
	private $csrfCheck;
	private $route;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->session = \GO::session()->values ?? [];
		$this->request = $_REQUEST;
		$this->server = $_SERVER;
		$this->post = \GO::request()->post;
		$this->csrfCheck = State::$CSRFcheck;
		$this->route = $this->routeProperty()->getValue(\GO::router());
		// the security token isn't checked in debug mode
		$this->debug = \GO::config()->debug;
		\GO::config()->debug = false;

		unset($_COOKIE['accessToken'], $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_SEC_FETCH_SITE']);
		unset($_REQUEST['security_token'], $_REQUEST['r']);
		foreach (['cookieAccessTokenUsed', 'headerAccessTokenUsed'] as $name) {
			(new ReflectionProperty(State::class, $name))->setValue(null, false);
		}

		// A session without an access token, like one of the website module
		go()->setAuthState(new State());
		\GO::session()->values = ['user_id' => 1, 'security_token' => 'thetokenofthesession'];
	}

	protected function tearDown(): void
	{
		\GO::session()->values = $this->session;
		$_REQUEST = $this->request;
		$_SERVER = $this->server;
		\GO::request()->post = $this->post;
		State::$CSRFcheck = $this->csrfCheck;
		\GO::config()->debug = $this->debug;
		$this->routeProperty()->setValue(\GO::router(), $this->route);
		go()->setAuthState($this->authState);
	}

	private function routeProperty(): ReflectionProperty
	{
		return new ReflectionProperty(\GO\Base\Router::class, '_r');
	}

	private function check(string $controllerClass = FolderController::class): void
	{
		$controller = new $controllerClass();
		(new ReflectionMethod($controller, 'checkSecurityToken'))->invoke($controller);
	}

	public function testSessionWithoutAccessTokenNeedsToken(): void
	{
		$_REQUEST['r'] = 'files/folder/delete';
		$this->routeProperty()->setValue(\GO::router(), 'files/folder/delete');

		$this->expectException(SecurityTokenMismatch::class);
		$this->check();
	}

	public function testRouteInJsonBodyNeedsToken(): void
	{
		// the router took the route from a JSON body, so it's not in $_REQUEST
		$this->routeProperty()->setValue(\GO::router(), 'files/folder/delete');
		\GO::request()->post = ['r' => 'files/folder/delete'];

		$this->expectException(SecurityTokenMismatch::class);
		$this->check();
	}

	public function testWrongTokenIsRefused(): void
	{
		$this->routeProperty()->setValue(\GO::router(), 'files/folder/delete');
		$_REQUEST['security_token'] = 'wrong';

		$this->expectException(SecurityTokenMismatch::class);
		$this->check();
	}

	public function testTokenIsAccepted(): void
	{
		$this->routeProperty()->setValue(\GO::router(), 'files/folder/delete');
		$_REQUEST['security_token'] = 'thetokenofthesession';
		$this->check();

		// and from a JSON body
		unset($_REQUEST['security_token']);
		\GO::request()->post = ['security_token' => 'thetokenofthesession'];
		$this->check();

		$this->assertTrue(true);
	}

	public function testCronControllerChecksToken(): void
	{
		$this->routeProperty()->setValue(\GO::router(), 'core/cron/submit');

		$this->expectException(SecurityTokenMismatch::class);
		$this->check(CronController::class);
	}

	public function testMaintenanceGuestActionsCheckToken(): void
	{
		$method = new ReflectionMethod(MaintenanceController::class, '_checkPermission');
		$source = implode('', array_slice(file($method->getFileName()), $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

		$this->assertSame(MaintenanceController::class, $method->getDeclaringClass()->getName());
		$this->assertStringContainsString('checkSecurityToken()', $source);
	}

	public function testAssistantChecksTokenOfBrowsers(): void
	{
		if (!class_exists(\GO\Assistant\Controller\FileController::class)) {
			$this->markTestSkipped('The assistant module is required');
		}
		$this->routeProperty()->setValue(\GO::router(), 'assistant/file/unlock');

		// the desktop application sends no browser headers
		$this->check(\GO\Assistant\Controller\FileController::class);

		$_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
		$this->expectException(SecurityTokenMismatch::class);
		$this->check(\GO\Assistant\Controller\FileController::class);
	}

	public static function scriptClassNames(): array
	{
		return [
			['GO\Files\Install\Updatescripts\1_set_log_dir'],
			['GO\Calendar\Install\Updatescripts\4_nl_koningsdag'],
			['GO\Defaultsite\Views\Site\Site\404'],
			['GO\Files\_Controller\FolderController'],
			['GO\Files\Controller\Folder-Controller'],
		];
	}

	/**
	 * class_exists() on a value of the request must not include scripts that are no classes
	 */
	#[DataProvider('scriptClassNames')]
	public function testAutoloaderRefusesScripts(string $className): void
	{
		$this->assertFalse(\GO::autoload($className));
	}

	public function testAutoloaderLoadsClasses(): void
	{
		$this->assertTrue(class_exists(\GO\Base\Util\Number::class));
		$this->assertTrue(class_exists('\GO\Files\Model\Folder'));
	}
}
