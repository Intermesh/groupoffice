<?php
namespace go\modules\business\newsletters;

use go\core\auth\TemporaryState;
use go\core\exception\NotFound;
use go\core\mail\Mailer;
use go\core\model\Group;
use go\core\model\SmtpAccount;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use go\modules\business\newsletters\controller\Subscription;
use go\modules\business\newsletters\model\AddressList;
use go\modules\business\newsletters\model\AddressListEntity;
use go\modules\business\newsletters\model\Newsletter;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\EmailAddress;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/ModuleTablesTrait.php';

/**
 * Anyone may unsubscribe with the link in a newsletter, without logging in. The token of the subscriber is the
 * permission, so a wrong token must not unsubscribe anyone, and opening the link must not unsubscribe either, because
 * mail scanners open the links in e-mails.
 */
class UnsubscribeTest extends TestCase
{
	use ModuleTablesTrait;

	private static $authState;

	private ?AddressList $addressList = null;

	/**
	 * @var Contact[] Two subscribers of the list
	 */
	private array $contacts = [];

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

		// The notification to the owner of the list must not be sent, and failing to send it must not stop the unsubscribe
		Mailer::$sendingDisabled = 'No e-mail in tests';

		$addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
		for ($i = 0; $i < 2; $i++) {
			$contact = new Contact();
			$contact->addressBookId = $addressBookId;
			$contact->firstName = uniqid('unsubscribe');
			$contact->emailAddresses[] = (new EmailAddress($contact))->setValues(['email' => $contact->firstName . '@example.com']);
			$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
			$this->contacts[] = $contact;
		}

		$this->addressList = new AddressList();
		$this->addressList->name = uniqid('unsubscribe');
		$this->addressList->setEntity('Contact');
		foreach ($this->contacts as $contact) {
			$this->addressList->entities[] = (new AddressListEntity($this->addressList))->setValues(['entityId' => $contact->id]);
		}
		$this->assertTrue($this->addressList->save(), $this->addressList->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		Mailer::$sendingDisabled = null;
		unset($_SERVER['REQUEST_METHOD']);

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset($this->addressList->id)) {
			AddressList::delete(['id' => $this->addressList->id]);
		}
		foreach ($this->contacts as $contact) {
			Contact::delete(['id' => $contact->id]);
		}
		$this->contacts = [];
	}

	private function token(Contact $contact): string
	{
		return go()->getDbConnection()->selectSingleValue('token')->from('newsletters_address_list_entity')
			->where(['addressListId' => $this->addressList->id, 'entityId' => $contact->id])->single();
	}

	/**
	 * @return int[] The IDs of the contacts that are still subscribed
	 */
	private function subscriberIds(): array
	{
		return array_map('intval', go()->getDbConnection()->selectSingleValue('entityId')->from('newsletters_address_list_entity')
			->where(['addressListId' => $this->addressList->id])->orderBy(['entityId' => 'ASC'])->all());
	}

	/**
	 * Opens the unsubscribe page without logging in
	 *
	 * @return string The HTML of the page
	 */
	private function openPage(string $method, string $entityId, string $token): string
	{
		go()->setAuthState(new \go\core\jmap\State());
		$_SERVER['REQUEST_METHOD'] = $method;
		ob_start();
		try {
			Module::get()->pageUnsubscribe($entityId, $token);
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
			'unknown token' => ['unknown'],
			'token of the other subscriber' => ['other'],
		];
	}

	private function wrongToken(string $kind): string
	{
		return match ($kind) {
			'empty' => '',
			'unknown' => sha1('unknown'),
			'other' => $this->token($this->contacts[1]),
		};
	}

	#[DataProvider('wrongTokenProvider')]
	public function testWrongTokenFindsNoList(string $kind): void
	{
		$this->assertNull(AddressList::findByEntityToken($this->contacts[0]->id, $this->wrongToken($kind)));
	}

	public function testTokenFindsList(): void
	{
		$list = AddressList::findByEntityToken($this->contacts[0]->id, $this->token($this->contacts[0]));
		$this->assertEquals($this->addressList->id, $list->id);
	}

	#[DataProvider('wrongTokenProvider')]
	public function testPostingWrongTokenDoesNotUnsubscribe(string $kind): void
	{
		$html = $this->openPage('POST', (string) $this->contacts[0]->id, $this->wrongToken($kind));

		$this->assertStringContainsString('This URL is invalid.', $html);
		$this->assertSame([(int) $this->contacts[0]->id, (int) $this->contacts[1]->id], $this->subscriberIds());
	}

	public function testOpeningLinkDoesNotUnsubscribe(): void
	{
		$html = $this->openPage('GET', (string) $this->contacts[0]->id, $this->token($this->contacts[0]));

		$this->assertStringContainsString('<form method="POST">', $html);
		$this->assertSame([(int) $this->contacts[0]->id, (int) $this->contacts[1]->id], $this->subscriberIds());
	}

	public function testPostingTokenUnsubscribesOnlyThatSubscriber(): void
	{
		$html = $this->openPage('POST', (string) $this->contacts[0]->id, $this->token($this->contacts[0]));

		$this->assertStringContainsString('You have been unsubscribed', $html);
		$this->assertSame([(int) $this->contacts[1]->id], $this->subscriberIds());
	}

	public function testNonNumericEntityIdIsInvalid(): void
	{
		$html = $this->openPage('POST', $this->contacts[0]->id . 'x', $this->token($this->contacts[0]));

		$this->assertStringContainsString('This URL is invalid.', $html);
		$this->assertSame([(int) $this->contacts[0]->id, (int) $this->contacts[1]->id], $this->subscriberIds());
	}

	/**
	 * Mail programs show an unsubscribe button with the List-Unsubscribe header, and the mail provider posts to its URL
	 * to unsubscribe with one click (RFC 8058)
	 */
	public function testNewsletterHasOneClickUnsubscribeHeader(): void
	{
		$smtpAccount = new SmtpAccount();
		$smtpAccount->setModule(['package' => 'business', 'name' => 'newsletters']);
		$smtpAccount->hostname = 'localhost';
		$smtpAccount->fromName = 'Newsletter';
		$smtpAccount->fromEmail = 'newsletter@example.com';
		$smtpAccount->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null]);
		$this->assertTrue($smtpAccount->save(), $smtpAccount->getValidationErrorsAsString());

		$newsletter = new Newsletter();
		try {
			$newsletter->setValues([
				'addressListId' => $this->addressList->id,
				'smtpAccountId' => $smtpAccount->id,
				'subject' => 'Test',
				'body' => '<a href="{{unsubscribeUrl}}">unsubscribe</a>'
			]);
			$this->assertTrue($newsletter->save(), $newsletter->getValidationErrorsAsString());

			$headers = $newsletter->createMessage($this->contacts[0])->getHeaders();
		} finally {
			if (isset($newsletter->id)) {
				Newsletter::delete(['id' => $newsletter->id]);
			}
			SmtpAccount::delete(['id' => $smtpAccount->id]);
		}

		$this->assertSame('List-Unsubscribe=One-Click', $headers['List-Unsubscribe-Post']);
		$this->assertMatchesRegularExpression('#^<https?://.*/api/page\.php/business/newsletters/unsubscribe/([0-9]+)/([a-f0-9]+)>$#', $headers['List-Unsubscribe']);

		// The mail provider posts to the URL of the header
		preg_match('#/unsubscribe/([0-9]+)/([a-f0-9]+)>$#', $headers['List-Unsubscribe'], $matches);
		$this->assertEquals($this->contacts[0]->id, $matches[1]);
		$this->openPage('POST', $matches[1], $matches[2]);
		$this->assertSame([(int) $this->contacts[1]->id], $this->subscriberIds());
	}

	/**
	 * The JMAP method that the unsubscribe link used before the page existed
	 */
	#[DataProvider('wrongTokenProvider')]
	public function testJmapDeleteWithWrongTokenIsRefused(string $kind): void
	{
		$token = $this->wrongToken($kind);
		go()->setAuthState(new \go\core\jmap\State());
		$controller = (new \ReflectionClass(Subscription::class))->newInstanceWithoutConstructor();

		try {
			$controller->delete(['entityId' => $this->contacts[0]->id, 'token' => $token]);
			$this->fail('The subscriber was removed with a wrong token');
		} catch (NotFound) {
		}
		$this->assertSame([(int) $this->contacts[0]->id, (int) $this->contacts[1]->id], $this->subscriberIds());
	}

	public function testJmapDeleteWithToken(): void
	{
		$token = $this->token($this->contacts[0]);
		go()->setAuthState(new \go\core\jmap\State());
		$controller = (new \ReflectionClass(Subscription::class))->newInstanceWithoutConstructor();

		$list = $controller->delete(['entityId' => $this->contacts[0]->id, 'token' => $token]);

		// Only the ID and name of the list, not the subscribers and their tokens
		$this->assertSame(['id', 'name'], array_keys($list));
		$this->assertSame([(int) $this->contacts[1]->id], $this->subscriberIds());
	}
}
