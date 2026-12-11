<?php
namespace go\modules\legacy\smime;

use go\core\auth\TemporaryState;
use go\core\exception\UserMessage;
use go\core\model\User;
use GO\Base\Mail\Mailer;
use GO\Base\Mail\SmimeMessage;
use GO\Email\Controller\MessageController;
use GO\Email\Model\Account;
use GO\Email\Model\Alias;
use GO\Smime\EventHandlers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PHP cleans up a session long before the access token expires. The password of the certificate is then gone while the
 * composer still thinks the server has it. Sending must then ask for the password again instead of failing with an
 * unexpected error.
 */
class SendWithoutPasswordTest extends TestCase
{
	private $smimeSession;

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		$this->smimeSession = \GO::session()->values['smime'] ?? null;
		unset(\GO::session()->values['smime']);
	}

	protected function tearDown(): void
	{
		if (isset($this->smimeSession)) {
			\GO::session()->values['smime'] = $this->smimeSession;
		}
	}

	private function send(array $params): void
	{
		$response = [];
		$message = new SmimeMessage();
		$account = new Account();
		$account->id = 1;
		EventHandlers::beforeSend(new MessageController(), $response, $message, Mailer::newGoInstance(), $account, new Alias(), $params);
	}

	public static function smimeParams(): array
	{
		return [
			'sign' => [['sign_smime' => '1', 'encrypt_smime' => '0']],
			'encrypt' => [['sign_smime' => '0', 'encrypt_smime' => '1']]
		];
	}

	#[DataProvider('smimeParams')]
	public function testAsksForPasswordWhenSessionLostIt(array $params): void
	{
		try {
			$this->send($params);
			$this->fail('Sending without the password in the session did not ask for the password');
		} catch (UserMessage $e) {
			$this->assertSame(EventHandlers::PASSWORD_REQUIRED, $e->getCode());
		}
	}

	public function testPlainMessageNeedsNoPassword(): void
	{
		$this->send(['sign_smime' => '0', 'encrypt_smime' => '0']);
		$this->addToAssertionCount(1);
	}
}
