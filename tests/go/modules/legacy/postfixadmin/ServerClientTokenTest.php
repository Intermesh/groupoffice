<?php
namespace go\modules\legacy\postfixadmin;

use GO\Base\Exception\AccessDenied;
use GO\Postfixadmin\Controller\DomainController;
use GO\Postfixadmin\Controller\MailboxController;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Setting the password of a mailbox, adding a mailbox and reading the usage are guest actions for the server client
 * module. They must require its token, also from a user who is logged in.
 *
 * In 6.8 the Postfixadmin screens add a mailbox with the same action, so there a user with permission for the module
 * gets in without the server client token. The module is not installed in the tests, so the administrator has no
 * permission for it and is refused too.
 */
class ServerClientTokenTest extends TestCase
{
	private $authState;
	private $token;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->token = \GO::config()->serverclient_token;
		\GO::config()->serverclient_token = 'aStrongTokenForTheTest';
	}

	protected function tearDown(): void
	{
		\GO::config()->serverclient_token = $this->token;
		go()->setAuthState($this->authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
	}

	/**
	 * @return array<string, array{array}>
	 */
	public static function withoutValidToken(): array
	{
		return [
			'no token' => [[]],
			'empty token' => [['serverclient_token' => '']],
			'wrong token' => [['serverclient_token' => 'wrong']],
			'array' => [['serverclient_token' => ['aStrongTokenForTheTest']]],
			'number that is loosely equal' => [['serverclient_token' => '0']],
		];
	}

	private function invoke(string $class, string $method, array $args): mixed
	{
		$controller = new $class();
		$m = new \ReflectionMethod($controller, $method);
		$m->setAccessible(true);
		return $m->invokeArgs($controller, $args);
	}

	#[DataProvider('withoutValidToken')]
	public function testLoggedInUserCantSetPasswordWithoutToken(array $params): void
	{
		// the administrator is logged in here. Nobody gets in without the token.
		$this->assertNotNull(\GO::user());

		$this->expectException(AccessDenied::class);
		$this->invoke(MailboxController::class, 'actionSetPassword', [$params + ['username' => 'john@example.com', 'password' => 'NewPassw0rd!']]);
	}

	#[DataProvider('withoutValidToken')]
	public function testLoggedInUserCantAddMailboxWithoutToken(array $params): void
	{
		$response = [];
		// the table of the old module is not installed in the tests and the token is checked before the model is used
		$model = null;
		$params += ['username' => 'john', 'domain' => 'example.com', 'password' => 'NewPassw0rd!', 'password2' => 'NewPassw0rd!', 'name' => 'John'];

		$controller = new MailboxController();
		$m = new \ReflectionMethod($controller, 'beforeSubmit');
		$m->setAccessible(true);

		$this->expectException(AccessDenied::class);
		$m->invokeArgs($controller, [&$response, &$model, &$params]);
	}

	#[DataProvider('withoutValidToken')]
	public function testLoggedInUserCantGetUsageWithoutToken(array $params): void
	{
		$this->expectException(AccessDenied::class);
		$this->invoke(DomainController::class, 'actionGetUsage', [$params + ['domains' => '["example.com"]']]);
	}

	public function testNoTokenInConfigDeniesEverybody(): void
	{
		\GO::config()->serverclient_token = '';

		$this->expectException(AccessDenied::class);
		$this->invoke(MailboxController::class, 'requireServerClientToken', [['serverclient_token' => '']]);
	}

	public function testValidTokenIsAccepted(): void
	{
		$this->invoke(MailboxController::class, 'requireServerClientToken', [['serverclient_token' => 'aStrongTokenForTheTest']]);

		$this->assertTrue(\GO::user()->isAdmin());
	}
}
