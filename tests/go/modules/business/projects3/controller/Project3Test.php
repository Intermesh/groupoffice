<?php
namespace go\modules\business\projects3\controller;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\business\business\model\Business;
use go\modules\business\ModuleTablesTrait;
use go\modules\business\finance\model\FinanceBook;
use go\modules\business\finance\model\FinanceDocument;
use go\modules\business\projects3\model\Project3 as Project3Model;
use go\modules\business\projects3\model\ProjectBook;
use go\modules\business\projects3\model\ProjectFinance;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * The booked hours of the employees and the task progress of a project are only for users who may read the project
 */
class Project3Test extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	private User $user;
	private ?Business $business = null;
	private ?ProjectBook $book = null;
	private ?Project3Model $project = null;

	public static function setUpBeforeClass(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');
			self::installModuleTables('business', 'projects3', $path . 'projects3/install/install.sql');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails, and the module tables would stay behind
			self::uninstallModuleTables();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (in_array('business_projects3_project3', self::$createdModuleTables)) {
			// install.sql adds these to the tasks table, which isn't dropped
			foreach (['tasks_task_business_projects3_project3_id_fk', 'tasks_task_business_projects3_project3_milestone_id_fk'] as $fk) {
				if (go()->getDbConnection()->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks_task' AND CONSTRAINT_NAME = '" . $fk . "'")->fetch()) {
					go()->getDbConnection()->exec('ALTER TABLE `tasks_task` DROP FOREIGN KEY `' . $fk . '`');
				}
			}
		}
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->actAs(User::ID_SUPER_ADMIN);

		// The tables are created for every test class, so books of other classes may have had the same id. Forget them.
		(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);

		$name = uniqid('p3user');
		$this->user = new User();
		$this->user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), $this->user->getValidationErrorsAsString());

		$this->business = new Business();
		$this->business->name = $name;
		$this->assertTrue($this->business->save(), $this->business->getValidationErrorsAsString());

		// A book the user can't see
		$this->book = new ProjectBook();
		$this->book->name = $name;
		$this->book->businessId = $this->business->id;
		$this->book->setAcl([Group::ID_INTERNAL => null, Group::ID_EVERYONE => null]);
		$this->assertTrue($this->book->save(), $this->book->getValidationErrorsAsString());

		$this->project = new Project3Model();
		$this->project->name = $name;
		$this->project->bookId = $this->book->id;
		$this->assertTrue($this->project->save(), $this->project->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		if ($this->project) {
			Project3Model::delete(['id' => $this->project->id]);
		}
		if ($this->book) {
			ProjectBook::delete(['id' => $this->book->id]);
		}
		if ($this->business) {
			// Business::delete() needs the finance tables
			go()->getDbConnection()->delete('business_business', ['id' => $this->business->id])->execute();
		}
		User::delete(['id' => $this->user->id]);
		go()->setAuthState($this->authState);
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	/**
	 * Without a license the module is only available to administrators, so the constructor is skipped as if the user may
	 * use the module.
	 */
	private function controller(): Project3
	{
		return (new \ReflectionClass(Project3::class))->newInstanceWithoutConstructor();
	}

	public static function methods(): array
	{
		return [['resources'], ['getTaskProgress']];
	}

	#[DataProvider('methods')]
	public function testUnreadableProject(string $method): void
	{
		$this->actAs($this->user->id);
		$this->expectException(Forbidden::class);
		$this->controller()->$method(['projectId' => $this->project->id]);
	}

	public function testReadableProject(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$book = ProjectBook::findById($this->book->id);
		$book->setAcl([$this->user->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
		(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);

		$this->actAs($this->user->id);
		$this->assertEquals([], iterator_to_array($this->controller()->getTaskProgress(['projectId' => $this->project->id])));
	}

	/**
	 * Without an enabled registration module the finance of a project has no hours instead of failing
	 */
	public function testFinanceWithoutRegistration(): void
	{
		if (go()->getModule('business', 'registration')) {
			// The upgrade test database has registration installed
			$this->markTestSkipped('The registration module is enabled');
		}

		$finance = new ProjectFinance(Project3Model::findById($this->project->id));
		$this->assertSame(0, $finance->billableMinutes);
		$this->assertSame(0, $finance->bookedMinutes);
		$this->assertSame(0, $finance->billedMinutes);
		$this->assertEquals(0, $finance->feeCosts);
	}

	public static function references(): array
	{
		return [
			'Customer with buyer reference' => ['991-01234-56', '991-01234-56'],
			'Customer without buyer reference' => [null, 'P-1 {name}'],
		];
	}

	/**
	 * The reference is the buyer reference of e-invoices, so the Leitweg-ID of the customer isn't replaced by the project
	 */
	#[DataProvider('references')]
	public function testCreateInvoiceKeepsBuyerReference(?string $buyerReference, string $expected): void
	{
		$this->createInvoice(['buyerReference' => $buyerReference], '2026-11-01..2026-11-30', function (FinanceDocument $invoice) use ($expected) {
			$this->assertSame(str_replace('{name}', $this->project->name, $expected), $invoice->reference);
		});
	}

	public static function recipientLanguages(): array
	{
		return [
			'Customer in Dutch' => ['nl', 'van 01-11-2026'],
			'Customer without language' => [null, 'from 01-11-2026'],
		];
	}

	/**
	 * The invoice lines and the time registration report are in the language of the customer, not of the user
	 */
	#[DataProvider('recipientLanguages')]
	public function testCreateInvoiceInLanguageOfCustomer(?string $language, string $expectedTitle): void
	{
		$user = User::findById(User::ID_SUPER_ADMIN, ['id', 'dateFormat']);
		$oldLang = go()->getLanguage()->setLanguage('en');

		try {
			$this->createInvoice(['language' => $language], '>=2026-11-01', function (FinanceDocument $invoice) use ($user, $expectedTitle) {
				$expectedTitle = str_replace('01-11-2026', (new \go\core\util\DateTime('2026-11-01'))->format($user->dateFormat), $expectedTitle);
				$this->assertSame($expectedTitle, $invoice->itemGroups[0]->title);
				$this->assertSame('en', go()->getLanguage()->getIsoCode(), 'The language of the user is restored');
			});
		} finally {
			go()->getLanguage()->setLanguage($oldLang);
		}
	}

	/**
	 * Create an invoice for the project of a new customer and remove both afterwards
	 *
	 * @param array $customerValues Properties of the customer
	 * @param string $daterange The date range of the invoice
	 * @param callable(FinanceDocument): void $assert Called with the saved invoice
	 */
	private function createInvoice(array $customerValues, string $daterange, callable $assert): void
	{
		$customer = new Contact();
		$customer->isOrganization = true;
		$customer->name = uniqid('p3customer');
		$customer->setValues($customerValues);
		$customer->addressBookId = go()->getAuthState()->getUser(['addressBookSettings'])->addressBookSettings->getDefaultAddressBookId();
		$this->assertTrue($customer->save(), $customer->getValidationErrorsAsString());

		$financeBook = new FinanceBook();
		$financeBook->name = uniqid('p3invoices');
		$financeBook->businessId = $this->business->id;
		$financeBook->type = FinanceBook::TYPE_SALES_INVOICE;
		$invoiceId = null;

		try {
			$this->assertTrue($financeBook->save(), $financeBook->getValidationErrorsAsString());

			$project = Project3Model::findById($this->project->id);
			$project->number = 'P-1';
			$project->customerId = $customer->id;
			$this->assertTrue($project->save(), $project->getValidationErrorsAsString());

			$invoice = $this->controller()->createInvoice(['projectId' => $project->id, 'bookId' => $financeBook->id, 'daterange' => $daterange]);
			$invoiceId = $invoice['id'];

			$assert(FinanceDocument::findById($invoiceId));
		} finally {
			if ($invoiceId) {
				FinanceDocument::delete(['id' => $invoiceId]);
			}
			if (isset($financeBook->id)) {
				\go\core\model\PdfTemplate::delete(['key' => 'fb-def-' . $financeBook->id]);
				\go\core\model\EmailTemplate::delete(['key' => 'fb-def-' . $financeBook->id]);
				FinanceBook::delete(['id' => $financeBook->id]);
			}
			Project3Model::delete(['id' => $this->project->id]);
			$this->project = null;
			Contact::delete(['id' => $customer->id]);
		}
	}

	public function testCreateInvoiceInUnknownBook(): void
	{
		$this->expectException(Forbidden::class);
		$this->controller()->createInvoice(['projectId' => $this->project->id, 'bookId' => 999999999, 'daterange' => null]);
	}
}
