<?php
namespace go\modules\business\finance\controller;

use go\core\auth\TemporaryState;
use go\core\model\EmailTemplate;
use go\core\model\PdfTemplate;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\business\model\Business;
use go\modules\business\finance\model\FinanceBook;
use go\modules\business\finance\model\FinanceDocument;
use go\modules\business\finance\model\Payment as PaymentModel;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * Without the "mayChangePayments" right of the finance module payments are read only, also with write permission on
 * the business. An accountant can then view and export the payments without changing them.
 */
class PaymentTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private $authState;

	/*
	 * The user, the business it may write and the payment are created once for the class. The rights are granted per
	 * test.
	 */
	private static ?User $user = null;
	private static ?Business $business = null;
	private static ?PaymentModel $payment = null;
	/** A business the user has no access to */
	private static ?Business $otherBusiness = null;
	private static ?Contact $contact = null;
	/** @var FinanceBook[] */
	private static array $books = [];
	/** @var FinanceDocument[] By business: "own" or "other" */
	private static array $docs = [];

	public static function setUpBeforeClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);

		try {
			$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');

			$name = uniqid('paymentuser');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			if (!self::$user->save()) {
				throw new \Exception(self::$user->getValidationErrorsAsString());
			}

			self::$business = new Business();
			self::$business->name = $name;
			self::$business->setAcl([self::$user->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
			if (!self::$business->save()) {
				throw new \Exception(self::$business->getValidationErrorsAsString());
			}

			self::$payment = new PaymentModel();
			self::$payment->businessId = self::$business->id;
			self::$payment->amount = 10;
			self::$payment->description = 'Test payment';
			if (!self::$payment->save()) {
				throw new \Exception(self::$payment->getValidationErrorsAsString());
			}

			self::$otherBusiness = new Business();
			self::$otherBusiness->name = $name . 'other';
			if (!self::$otherBusiness->save()) {
				throw new \Exception(self::$otherBusiness->getValidationErrorsAsString());
			}

			self::$contact = new Contact();
			self::$contact->isOrganization = true;
			self::$contact->name = $name;
			self::$contact->addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
			if (!self::$contact->save()) {
				throw new \Exception(self::$contact->getValidationErrorsAsString());
			}

			foreach (['own' => self::$business, 'other' => self::$otherBusiness] as $key => $business) {
				$book = new FinanceBook();
				$book->name = $name . $key;
				$book->businessId = $business->id;
				$book->type = FinanceBook::TYPE_PURCHASE_INVOICE;
				if (!$book->save()) {
					throw new \Exception($book->getValidationErrorsAsString());
				}
				self::$books[] = $book;

				$doc = new FinanceDocument();
				$doc->bookId = $book->id;
				$doc->setCustomerId(self::$contact->id);
				$doc->setValues(['itemGroups' => [['items' => [['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 0]]]]]);
				if (!$doc->save()) {
					throw new \Exception($doc->getValidationErrorsAsString());
				}
				self::$docs[$key] = $doc;
			}
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::cleanUp();
			go()->setAuthState($authState);
			throw $e;
		}
		go()->setAuthState($authState);
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		self::cleanUp();
		go()->setAuthState($authState);
	}

	private static function cleanUp(): void
	{
		foreach (self::$docs as $doc) {
			PaymentModel::delete(['documentId' => $doc->id]);
			FinanceDocument::delete(['id' => $doc->id]);
		}
		self::$docs = [];
		foreach (self::$books as $book) {
			PdfTemplate::delete(['key' => 'fb-def-' . $book->id]);
			EmailTemplate::delete(['key' => 'fb-def-' . $book->id]);
			FinanceBook::delete(['id' => $book->id]);
		}
		self::$books = [];
		foreach ([self::$business, self::$otherBusiness] as $business) {
			if (isset($business->id)) {
				PaymentModel::delete(['businessId' => $business->id]);
				Business::delete(['id' => $business->id]);
			}
		}
		if (isset(self::$contact->id)) {
			Contact::delete(['id' => self::$contact->id]);
		}
		if (isset(self::$user->id)) {
			User::delete(['id' => self::$user->id]);
		}
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		self::revokeModuleRights('business', 'finance', self::$user);
		go()->setAuthState($this->authState);
	}

	/**
	 * The controller checks access to the finance module in its constructor. Without a license only administrators
	 * have access, so it's skipped as if the user may use the module.
	 */
	private function controller(): Payment
	{
		return (new \ReflectionClass(Payment::class))->newInstanceWithoutConstructor();
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		// The businesses of payments are cached with the permission level of the previous user
		(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);
		// and the ACL levels aren't cleared when testWithTheRightAndReadPermissionOnTheBusinessPaymentsAreReadOnly changes the ACL
		(new \ReflectionProperty(Acl::class, 'permissionLevelCache'))->setValue(null, []);
	}

	private function set(array $params): array
	{
		return $this->controller()->set($params)->getArray();
	}

	public function testWithoutTheRightPaymentsAreReadOnly(): void
	{
		self::grantModuleRights('business', 'finance', self::$user, []);
		self::actAs(self::$user->id);

		$payment = PaymentModel::findById(self::$payment->id);
		$this->assertTrue($payment->hasPermissionLevel(Acl::LEVEL_READ));
		$this->assertFalse($payment->hasPermissionLevel(Acl::LEVEL_WRITE));

		$result = $this->set([
			'create' => ['p1' => ['businessId' => self::$business->id, 'amount' => 5]],
			'update' => [self::$payment->id => ['amount' => 20, 'checked' => false]],
			'destroy' => [self::$payment->id]
		]);

		$this->assertArrayHasKey('p1', $result['notCreated'] ?? []);
		$this->assertArrayHasKey(self::$payment->id, $result['notUpdated'] ?? []);
		$this->assertArrayHasKey(self::$payment->id, $result['notDestroyed'] ?? []);

		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertEquals(10, PaymentModel::findById(self::$payment->id)->amount);
	}

	public function testTheRightToSendRemindersDoesNotAllowChangingPayments(): void
	{
		self::grantModuleRights('business', 'finance', self::$user, ['maySendReminders']);
		self::actAs(self::$user->id);

		$this->assertFalse(PaymentModel::findById(self::$payment->id)->hasPermissionLevel(Acl::LEVEL_WRITE));
	}

	public function testWithTheRightPaymentsCanBeChanged(): void
	{
		self::grantModuleRights('business', 'finance', self::$user, ['mayChangePayments']);
		self::actAs(self::$user->id);

		$result = $this->set([
			'create' => ['p1' => ['businessId' => self::$business->id, 'amount' => 5]],
			'update' => [self::$payment->id => ['description' => 'Changed']]
		]);

		$this->assertArrayHasKey('p1', $result['created'] ?? [], json_encode($result['notCreated'] ?? null));
		$this->assertArrayHasKey(self::$payment->id, $result['updated'] ?? [], json_encode($result['notUpdated'] ?? null));

		self::actAs(User::ID_SUPER_ADMIN);
		PaymentModel::delete(['id' => $result['created']['p1']['id']]);
		$payment = PaymentModel::findById(self::$payment->id);
		$payment->description = 'Test payment';
		$this->assertTrue($payment->save());
	}

	public function testWithTheRightAndReadPermissionOnTheBusinessPaymentsAreReadOnly(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$business = Business::findById(self::$business->id);
		$business->setAcl([self::$user->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($business->save());

		try {
			self::grantModuleRights('business', 'finance', self::$user, ['mayChangePayments']);
			self::actAs(self::$user->id);
			$this->assertFalse(PaymentModel::findById(self::$payment->id)->hasPermissionLevel(Acl::LEVEL_WRITE));
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			$business = Business::findById(self::$business->id);
			$business->setAcl([self::$user->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
			$this->assertTrue($business->save());
		}
	}

	/**
	 * A payment that doesn't belong to a document of the business would be lost with it, so deleting the business is
	 * refused with a message instead of a database error #38444
	 */
	public function testDeleteBusinessWithPaymentIsRefused(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);

		try {
			Business::delete(['id' => self::$business->id]);
			$this->fail('Deleting a business with a payment must be refused');
		} catch (\go\core\exception\UserMessage $e) {
			$this->assertStringContainsString('payments', $e->getMessage());
		}

		$this->assertNotNull(Business::findById(self::$business->id), 'The business still exists');
		$this->assertNotNull(PaymentModel::findById(self::$payment->id), 'The payment still exists');
	}

	/**
	 * An AI assistant or other client only gives the document, the business and customer are taken from it
	 */
	public function testBusinessAndCustomerComeFromTheDocument(): void
	{
		self::grantModuleRights('business', 'finance', self::$user, ['mayChangePayments']);
		self::actAs(self::$user->id);

		$result = $this->set(['create' => ['p1' => ['documentId' => self::$docs['own']->id, 'amount' => 1]]]);
		$this->assertArrayHasKey('p1', $result['created'] ?? [], json_encode($result['notCreated'] ?? null));

		self::actAs(User::ID_SUPER_ADMIN);
		$payment = PaymentModel::findById($result['created']['p1']['id']);
		PaymentModel::delete(['id' => $payment->id]);
		$this->assertEquals(self::$business->id, $payment->businessId);
		$this->assertEquals(self::$contact->id, $payment->customerId);
	}

	/**
	 * The permission is checked on the business of the document, so a payment can't mark an invoice of a business
	 * the user may not change as paid
	 */
	public function testDocumentOfABusinessWithoutPermissionIsForbidden(): void
	{
		self::grantModuleRights('business', 'finance', self::$user, ['mayChangePayments']);
		self::actAs(self::$user->id);

		$result = $this->set(['create' => ['p1' => ['documentId' => self::$docs['other']->id, 'amount' => 100]]]);

		$this->assertEquals('forbidden', $result['notCreated']['p1']['type'] ?? null, json_encode($result));
		$this->assertNotPaid(self::$docs['other']);
	}

	/**
	 * A payment in a business the user may change can't be linked to a document of another business
	 */
	public function testDocumentOfAnotherBusinessIsInvalid(): void
	{
		self::grantModuleRights('business', 'finance', self::$user, ['mayChangePayments']);
		self::actAs(self::$user->id);

		$result = $this->set([
			'create' => ['p1' => ['businessId' => self::$business->id, 'documentId' => self::$docs['other']->id, 'amount' => 100]],
			'update' => [self::$payment->id => ['documentId' => self::$docs['other']->id, 'amount' => 100]]
		]);

		$this->assertEquals(['documentId'], $result['notCreated']['p1']['properties'] ?? null, json_encode($result));
		$this->assertEquals(['documentId'], $result['notUpdated'][self::$payment->id]['properties'] ?? null, json_encode($result));
		$this->assertNotPaid(self::$docs['other']);
	}

	private function assertNotPaid(FinanceDocument $doc): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertEquals(0, PaymentModel::find()->where(['documentId' => $doc->id])->selectSingleValue('count(*)')->single());
		$this->assertNull(FinanceDocument::findById($doc->id)->completedAt);
	}
}
