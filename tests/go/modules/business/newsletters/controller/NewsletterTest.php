<?php
namespace go\modules\business\newsletters\controller;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\SmtpAccount;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use go\modules\business\newsletters\model\AddressList;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * A test message is sent with the chosen SMTP account and filled with the first recipient of the address list. The
 * user must be allowed to use both.
 */
class NewsletterTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	private User $user;
	private ?AddressList $addressList = null;
	private ?SmtpAccount $smtpAccount = null;

	public static function setUpBeforeClass(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'newsletters', $path . 'newsletters/install/install.sql');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails, and the module tables would stay behind
			self::uninstallModuleTables();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->actAs(User::ID_SUPER_ADMIN);

		$name = uniqid('nluser');
		$this->user = new User();
		$this->user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), $this->user->getValidationErrorsAsString());

		$this->addressList = new AddressList();
		$this->addressList->name = $name;
		$this->addressList->setEntity('Contact');
		$this->addressList->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null]);
		$this->assertTrue($this->addressList->save(), $this->addressList->getValidationErrorsAsString());

		$this->smtpAccount = new SmtpAccount();
		$this->smtpAccount->setModule(['package' => 'business', 'name' => 'newsletters']);
		$this->smtpAccount->hostname = 'localhost';
		$this->smtpAccount->fromName = $name;
		$this->smtpAccount->fromEmail = $name . '@example.com';
		$this->smtpAccount->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null]);
		$this->assertTrue($this->smtpAccount->save(), $this->smtpAccount->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		if (isset($this->addressList->id)) {
			AddressList::delete(['id' => $this->addressList->id]);
		}
		if (isset($this->smtpAccount->id)) {
			SmtpAccount::delete(['id' => $this->smtpAccount->id]);
		}
		User::delete(['id' => $this->user->id]);

		go()->setAuthState($this->authState);
	}

	/**
	 * Without a license the module is only available to administrators, so the constructor is skipped as if the user may
	 * use the module.
	 */
	private function controller(): Newsletter
	{
		return (new \ReflectionClass(Newsletter::class))->newInstanceWithoutConstructor();
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	private function grant($entity, int $level): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$entity = $entity::findById($entity->id);
		$entity->setAcl([$this->user->getPersonalGroup()->id => $level]);
		$this->assertTrue($entity->save(), $entity->getValidationErrorsAsString());
	}

	private function test(): void
	{
		$this->actAs($this->user->id);
		$this->controller()->test([
			'addressListId' => $this->addressList->id,
			'smtpAccountId' => $this->smtpAccount->id,
			'subject' => 'Test',
			'body' => 'Test'
		]);
	}

	public function testSmtpAccountWithoutPermission(): void
	{
		$this->grant($this->addressList, Acl::LEVEL_READ);

		$this->expectException(Forbidden::class);
		$this->test();
	}

	public function testAddressListWithoutPermission(): void
	{
		$this->grant($this->smtpAccount, Acl::LEVEL_READ);

		$this->expectException(Forbidden::class);
		$this->test();
	}

	public function testWithPermission(): void
	{
		$this->grant($this->addressList, Acl::LEVEL_READ);
		$this->grant($this->smtpAccount, Acl::LEVEL_READ);

		// It continues after the permission checks and stops at the empty list
		$this->expectExceptionMessage(go()->t("Please add at least one recipient to the list to send a test message.", 'business', 'newsletters'));
		$this->test();
	}

	/**
	 * The test message isn't saved, so the check of blob references on save doesn't protect it
	 */
	public function testAttachmentOfUnreadableBlob(): void
	{
		$this->grant($this->addressList, Acl::LEVEL_READ);
		$this->grant($this->smtpAccount, Acl::LEVEL_READ);

		// A blob of the administrator, without a reference the user may read
		$blob = \go\core\fs\Blob::fromString(uniqid('newsletter test', true));
		$blob->name = 'secret.txt';
		$blob->type = 'text/plain';
		$this->assertTrue($blob->save());

		try {
			foreach ([
				['body' => 'Test', 'attachments' => [['blobId' => $blob->id, 'name' => 'secret.txt', 'attachment' => true]]],
				['body' => '<img src="' . \go\core\fs\Blob::url($blob->id) . '">']
			] as $values) {
				$this->actAs($this->user->id);
				try {
					$this->controller()->test([
						'addressListId' => $this->addressList->id,
						'smtpAccountId' => $this->smtpAccount->id,
						'subject' => 'Test'
					] + $values);
					$this->fail('The test message was sent with a blob the user may not read');
				} catch (\go\core\exception\NotFound) {
					$this->addToAssertionCount(1);
				}
			}
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
			\go\core\fs\Blob::delete(['id' => $blob->id]);
		}
	}

	private function saveNewsletter(): \go\modules\business\newsletters\model\Newsletter
	{
		$this->actAs($this->user->id);
		$newsletter = new \go\modules\business\newsletters\model\Newsletter();
		$newsletter->setValues([
			'addressListId' => $this->addressList->id,
			'smtpAccountId' => $this->smtpAccount->id,
			'subject' => 'Test',
			'body' => 'Test'
		]);
		$newsletter->save();
		return $newsletter;
	}

	public function testSaveWithSmtpAccountWithoutPermission(): void
	{
		$newsletter = $this->saveNewsletter();
		$this->assertArrayHasKey('smtpAccountId', $newsletter->getValidationErrors());
	}

	public function testSaveWithSmtpAccountWithPermission(): void
	{
		$this->grant($this->smtpAccount, Acl::LEVEL_READ);
		$newsletter = $this->saveNewsletter();
		$this->assertArrayNotHasKey('smtpAccountId', $newsletter->getValidationErrors());
		if (isset($newsletter->id)) {
			$this->actAs(User::ID_SUPER_ADMIN);
			\go\modules\business\newsletters\model\Newsletter::delete(['id' => $newsletter->id]);
		}
	}

	/**
	 * The test message is filled with the first recipient and sent to the user. A recipient that the user may not read
	 * is skipped, otherwise a template could print a contact of a private address book.
	 */
	public function testRecipientWithoutPermissionIsSkipped(): void
	{
		$this->grant($this->addressList, Acl::LEVEL_READ);
		$this->grant($this->smtpAccount, Acl::LEVEL_READ);

		$this->actAs(User::ID_SUPER_ADMIN);
		$book = new \go\modules\community\addressbook\model\AddressBook();
		$book->name = uniqid('private');
		$book->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null, Group::ID_ADMINS => Acl::LEVEL_MANAGE]);
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());

		try {
			$contact = new \go\modules\community\addressbook\model\Contact();
			$contact->addressBookId = $book->id;
			$contact->firstName = 'Whistle';
			$contact->lastName = 'Blower';
			// With an address, so a message is made for this contact when it's not skipped
			$contact->emailAddresses[] = (new \go\modules\community\addressbook\model\EmailAddress($contact))->setValues(['email' => 'whistle@example.com']);
			$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());

			$list = AddressList::findById($this->addressList->id);
			$list->entities[] = (new \go\modules\business\newsletters\model\AddressListEntity($list))->setValue('entityId', $contact->id);
			$this->assertTrue($list->save(), $list->getValidationErrorsAsString());

			$this->expectExceptionMessage(go()->t("There wasn't any recipient to send a message to.", 'business', 'newsletters'));
			$this->test();
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
			\go\modules\community\addressbook\model\AddressBook::delete(['id' => $book->id]);
		}
	}

	/**
	 * A user may only add recipients they can read to a list
	 */
	public function testUserCantAddRecipientWithoutPermission(): void
	{
		$this->grant($this->addressList, Acl::LEVEL_MANAGE);

		$this->actAs(User::ID_SUPER_ADMIN);
		$books = [];
		$contacts = [];
		foreach (['private' => null, 'shared' => Acl::LEVEL_READ] as $name => $level) {
			$book = new \go\modules\community\addressbook\model\AddressBook();
			$book->name = uniqid($name);
			$book->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null, Group::ID_ADMINS => Acl::LEVEL_MANAGE, $this->user->getPersonalGroup()->id => $level]);
			$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
			$books[] = $book->id;

			$contact = new \go\modules\community\addressbook\model\Contact();
			$contact->addressBookId = $book->id;
			$contact->firstName = $name;
			$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
			$contacts[$name] = (string) $contact->id;
		}

		try {
			$this->actAs($this->user->id);
			$controller = (new \ReflectionClass(\go\modules\business\newsletters\controller\AddressList::class))->newInstanceWithoutConstructor();
			$id = $this->addressList->id;

			$result = $controller->set(['update' => [$id => ['entities' => [
				$contacts['private'] => ['entityId' => $contacts['private']]
			]]]])->getArray();
			$this->assertArrayHasKey($id, $result['notUpdated'] ?? [], var_export($result, true));

			$result = $controller->set(['update' => [$id => ['entities' => [
				$contacts['shared'] => ['entityId' => $contacts['shared']]
			]]]])->getArray();
			$this->assertArrayHasKey($id, $result['updated'] ?? [], var_export($result, true));

			$this->actAs(User::ID_SUPER_ADMIN);
			$stored = array_map(fn($e) => (string) $e->entityId, array_values(AddressList::findById($id)->entities));
			$this->assertSame([$contacts['shared']], $stored);
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
			\go\modules\community\addressbook\model\AddressBook::delete(['id' => $books]);
		}
	}

	/**
	 * The recipients come from the address list, where the permission to add them is checked. A client could set them on
	 * the newsletter, and send to contacts the user may not read.
	 */
	public function testClientCantSetRecipients(): void
	{
		$this->grant($this->addressList, Acl::LEVEL_READ);
		$this->grant($this->smtpAccount, Acl::LEVEL_READ);

		$this->actAs(User::ID_SUPER_ADMIN);
		$books = [];
		$contacts = [];
		$newsletterIds = [];
		try {
			foreach (['private' => null, 'shared' => Acl::LEVEL_READ] as $name => $level) {
				$book = new \go\modules\community\addressbook\model\AddressBook();
				$book->name = uniqid($name);
				$book->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null, Group::ID_ADMINS => Acl::LEVEL_MANAGE, $this->user->getPersonalGroup()->id => $level]);
				$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
				$books[] = $book->id;

				$contact = new \go\modules\community\addressbook\model\Contact();
				$contact->addressBookId = $book->id;
				$contact->firstName = $name;
				$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
				$contacts[$name] = (string) $contact->id;
			}
			$list = AddressList::findById($this->addressList->id);
			$list->entities[] = (new \go\modules\business\newsletters\model\AddressListEntity($list))->setValue('entityId', $contacts['shared']);
			$this->assertTrue($list->save(), $list->getValidationErrorsAsString());

			$newsletter = $this->saveNewsletter();
			$this->assertNotNull($newsletter->id, $newsletter->getValidationErrorsAsString());
			$newsletterIds[] = $newsletter->id;

			$controller = $this->controller();
			(new \ReflectionProperty(\go\core\Controller::class, 'rights'))->setValue($controller, (object) ['mayRead' => true, 'mayManage' => false, 'mayManageNewsletters' => false]);
			$recipient = ['entityId' => $contacts['private'], 'sent' => false];

			$controller->set(['update' => [$newsletter->id => [
				'entities' => [$contacts['private'] => $recipient + ['newsletterId' => $newsletter->id]]
			]]]);
			$controller->set(['update' => [$newsletter->id => [
				'entities/' . $contacts['private'] => $recipient + ['newsletterId' => $newsletter->id]
			]]]);
			$controller->set(['create' => ['new' => [
				'addressListId' => $this->addressList->id,
				'smtpAccountId' => $this->smtpAccount->id,
				'subject' => 'Created',
				'body' => 'Test',
				'entities' => [$contacts['private'] => $recipient]
			]]]);

			// What the client does with a newsletter: pause it
			$result = $controller->set(['update' => [$newsletter->id => ['paused' => true]]])->getArray();
			$this->assertArrayHasKey($newsletter->id, $result['updated'] ?? [], var_export($result, true));

			$this->actAs(User::ID_SUPER_ADMIN);
			foreach (\go\modules\business\newsletters\model\Newsletter::find()->where(['addressListId' => $this->addressList->id])->all() as $stored) {
				$newsletterIds[] = $stored->id;
				$this->assertSame([$contacts['shared']], array_map(fn($e) => (string) $e->entityId, array_values($stored->entities)));
			}
		} finally {
			$this->actAs(User::ID_SUPER_ADMIN);
			\go\modules\business\newsletters\model\Newsletter::delete(['id' => array_unique($newsletterIds)]);
			\go\modules\community\addressbook\model\AddressBook::delete(['id' => $books]);
		}
	}

	/**
	 * A newsletter without recipients couldn't be loaded, and the cron job would try it again every minute instead of
	 * sending the next one
	 */
	public function testNewsletterWithoutRecipientsIsFinished(): void
	{
		$this->grant($this->addressList, Acl::LEVEL_READ);
		$this->grant($this->smtpAccount, Acl::LEVEL_READ);
		$id = $this->saveNewsletter()->id;
		$this->assertNotNull($id);

		$this->actAs(User::ID_SUPER_ADMIN);
		$cls = \go\modules\business\newsletters\model\Newsletter::class;
		try {
			$newsletter = $cls::findById($id);
			$this->assertSame(0, $newsletter->numSent);
			$this->assertSame(0, $newsletter->numTotal);
			$this->assertNotNull($cls::findReadyToStart()->andWhere('newsletter.id', '=', $id)->single());

			$newsletter->send();

			$this->assertNotNull($cls::findById($id)->finishedAt);
			$this->assertFalse($cls::findReadyToStart()->andWhere('newsletter.id', '=', $id)->single() ?: false);
		} finally {
			$cls::delete(['id' => $id]);
		}
	}
}
