<?php
namespace go\modules\business\newsletters;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\core\util\Crypt;
use go\modules\business\ModuleTablesTrait;
use go\modules\business\newsletters\model\AddressList;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/ModuleTablesTrait.php';

/**
 * Anyone may subscribe with the link of an invitation e-mail, without logging in. The encrypted token is the
 * permission, and opening the link must not subscribe, because mail scanners open the links in e-mails and would
 * confirm the double opt-in.
 */
class SubscribeTest extends TestCase
{
	use ModuleTablesTrait;

	private static $authState;

	private ?AddressList $addressList = null;
	private ?Contact $contact = null;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		try {
			$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
			self::installModuleTables('business', 'newsletters', $path . 'newsletters/install/install.sql');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->contact = new Contact();
		$this->contact->addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
		$this->contact->firstName = '<b>' . uniqid('subscriber') . '</b>';
		$this->assertTrue($this->contact->save(), $this->contact->getValidationErrorsAsString());

		$this->addressList = new AddressList();
		$this->addressList->name = '<b>' . uniqid('subscribe') . '</b>';
		$this->addressList->setEntity('Contact');
		$this->assertTrue($this->addressList->save(), $this->addressList->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		unset($_SERVER['REQUEST_METHOD'], $_GET['token']);

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset($this->addressList->id)) {
			AddressList::delete(['id' => $this->addressList->id]);
		}
		if (isset($this->contact->id)) {
			Contact::delete(['id' => $this->contact->id]);
		}
	}

	private function inviteToken(): string
	{
		return Crypt::encrypt(json_encode(['addressListId' => $this->addressList->id, 'contactId' => $this->contact->id]));
	}

	/**
	 * @return int[] The IDs of the subscribed contacts
	 */
	private function subscriberIds(): array
	{
		return array_map('intval', go()->getDbConnection()->selectSingleValue('entityId')->from('newsletters_address_list_entity')
			->where(['addressListId' => $this->addressList->id])->all());
	}

	/**
	 * Opens the subscribe page without logging in
	 *
	 * @return string The HTML of the page
	 */
	private function openPage(string $method, string $token): string
	{
		go()->setAuthState(new \go\core\jmap\State());
		$_SERVER['REQUEST_METHOD'] = $method;
		$_GET['token'] = $token;
		ob_start();
		try {
			Module::get()->pageSubscribe();
		} finally {
			$html = ob_get_clean();
		}
		return $html;
	}

	/**
	 * @return array<string, array{string}> How the token is wrong
	 */
	public static function wrongTokenProvider(): array
	{
		return [
			'empty token' => ['empty'],
			'unencrypted token' => ['unencrypted'],
			'unknown contact' => ['unknown contact'],
		];
	}

	private function wrongToken(string $kind): string
	{
		return match ($kind) {
			'empty' => '',
			'unencrypted' => json_encode(['addressListId' => $this->addressList->id, 'contactId' => $this->contact->id]),
			'unknown contact' => Crypt::encrypt(json_encode(['addressListId' => $this->addressList->id, 'contactId' => PHP_INT_MAX])),
		};
	}

	#[DataProvider('wrongTokenProvider')]
	public function testPostingWrongTokenDoesNotSubscribe(string $kind): void
	{
		$html = $this->openPage('POST', $this->wrongToken($kind));

		$this->assertStringContainsString('This URL is invalid.', $html);
		$this->assertSame([], $this->subscriberIds());
	}

	public function testOpeningLinkDoesNotSubscribe(): void
	{
		$html = $this->openPage('GET', $this->inviteToken());

		$this->assertStringContainsString('<form method="POST">', $html);
		$this->assertSame([], $this->subscriberIds());
	}

	public function testPostingTokenSubscribes(): void
	{
		$html = $this->openPage('POST', $this->inviteToken());

		$this->assertStringContainsString('Subscribed', $html);
		$this->assertSame([(int) $this->contact->id], $this->subscriberIds());
	}

	public function testSubscribingTwiceKeepsOneSubscription(): void
	{
		$this->openPage('POST', $this->inviteToken());
		$html = $this->openPage('POST', $this->inviteToken());

		$this->assertStringContainsString('Subscribed', $html);
		$this->assertSame([(int) $this->contact->id], $this->subscriberIds());
	}

	/**
	 * The names are written by people, so the page must not output them as HTML
	 */
	public function testNamesAreEscaped(): void
	{
		$html = $this->openPage('GET', $this->inviteToken());
		$this->assertStringNotContainsString($this->addressList->name, $html);
		$this->assertStringContainsString(htmlspecialchars($this->addressList->name), $html);

		$html = $this->openPage('POST', $this->inviteToken());
		$this->assertStringNotContainsString($this->contact->firstName, $html);
		$this->assertStringContainsString(htmlspecialchars($this->contact->firstName), $html);
	}
}
