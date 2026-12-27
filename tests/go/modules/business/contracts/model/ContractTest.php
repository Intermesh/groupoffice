<?php
namespace go\modules\business\contracts\model;

use go\core\auth\TemporaryState;
use go\core\model\CronJobSchedule;
use go\core\model\EmailTemplate;
use go\core\model\PdfTemplate;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\business\business\model\Business;
use go\modules\business\contracts\cron\CreateInvoices;
use go\modules\business\finance\model\DebtorProfile;
use go\modules\business\finance\model\FinanceBook;
use go\modules\business\finance\model\FinanceDocument;
use go\modules\business\ModuleTablesTrait;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * Contract::createInvoices() with autoSend e-mails the invoice. The invoice must be saved before it is sent, so a
 * failure while sending doesn't roll back an invoice that the customer may already have received. #38441
 */
class ContractTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	private ?Business $business = null;
	private ?FinanceBook $invoiceBook = null;
	private ?ContractBook $book = null;
	private ?Contact $customer = null;
	private ?Contract $contract = null;

	public static function setUpBeforeClass(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');
			self::installModuleTables('business', 'contracts', $path . 'contracts/install/install.sql');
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
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$name = uniqid('autosend');

		$this->business = new Business();
		$this->business->name = $name;
		$this->assertTrue($this->business->save(), $this->business->getValidationErrorsAsString());

		// The invoice needs a profile for its expiry date
		$profile = DebtorProfile::find()->where(['businessId' => $this->business->id])->single();
		if (!$profile) {
			$profile = new DebtorProfile();
			$profile->businessId = $this->business->id;
			$profile->name = $name;
			$this->assertTrue($profile->save(), $profile->getValidationErrorsAsString());
		}

		$this->invoiceBook = new FinanceBook();
		$this->invoiceBook->name = $name;
		$this->invoiceBook->businessId = $this->business->id;
		$this->invoiceBook->type = FinanceBook::TYPE_SALES_INVOICE;
		$this->assertTrue($this->invoiceBook->save(), $this->invoiceBook->getValidationErrorsAsString());

		$this->book = new ContractBook();
		$this->book->name = $name;
		$this->book->businessId = $this->business->id;
		$this->book->targetBookId = $this->invoiceBook->id;
		$this->assertTrue($this->book->save(), $this->book->getValidationErrorsAsString());

		$this->customer = new Contact();
		$this->customer->isOrganization = true;
		$this->customer->name = $name;
		$this->customer->addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
		$this->assertTrue($this->customer->save(), $this->customer->getValidationErrorsAsString());

		// Due today. The business has no e-mail account for invoices, so sending fails.
		$this->contract = new Contract();
		$this->contract->bookId = $this->book->id;
		$this->contract->customerId = $this->customer->id;
		$this->contract->description = $name;
		$this->contract->reference = $name;
		$this->contract->startsAt = (new DateTime())->setTime(0, 0, 0);
		$this->contract->intervalMonths = 1;
		$this->contract->autoSend = true;
		$this->assertTrue($this->contract->save(), $this->contract->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset($this->invoiceBook->id)) {
			FinanceDocument::delete(['bookId' => $this->invoiceBook->id]);
		}
		if (isset($this->book->id)) {
			ContractBook::delete(['id' => $this->book->id]);
		}
		if (isset($this->invoiceBook->id)) {
			PdfTemplate::delete(['key' => 'fb-def-' . $this->invoiceBook->id]);
			EmailTemplate::delete(['key' => 'fb-def-' . $this->invoiceBook->id]);
			FinanceBook::delete(['id' => $this->invoiceBook->id]);
		}
		if (isset($this->business->id)) {
			Business::delete(['id' => $this->business->id]);
		}
		if (isset($this->customer->id)) {
			Contact::delete(['id' => $this->customer->id]);
		}

		go()->setAuthState($this->authState);
	}

	public function testInvoiceIsKeptWhenSendingFails(): void
	{
		$result = Contract::createInvoices((int) $this->book->id);

		$this->assertEquals(1, $result['count'], implode("\n", $result['errors']));
		$this->assertCount(1, $result['errors']);
		$this->assertStringContainsString('was saved', $result['errors'][0]);

		$this->assertEquals(1, FinanceDocument::find()->where(['bookId' => $this->invoiceBook->id])->selectSingleValue('count(*)')->single());

		// The contract moved on to the next period, so the invoice isn't created and sent again tomorrow
		$contract = Contract::findById($this->contract->id);
		$this->assertGreaterThan(new DateTime(), $contract->nextAt);
	}

	public function testCronReportsTheErrorsAsLastError(): void
	{
		$schedule = (new \ReflectionClass(CronJobSchedule::class))->newInstanceWithoutConstructor();

		$this->expectException(\Exception::class);
		$this->expectExceptionMessage('was saved');
		(new CreateInvoices())->run($schedule);
	}
}
