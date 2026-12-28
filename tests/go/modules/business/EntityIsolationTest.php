<?php

namespace go\modules\business;

use go\core\exception\Forbidden;
use go\core\jmap\EntityController;
use go\core\jmap\EntityIsolationTestCase;
use go\core\jmap\Router;
use go\core\model\Module;
use go\core\model\SmtpAccount;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\util\DateTime;
use go\modules\business\automation\model\Automation;
use go\modules\business\business\model\Activity;
use go\modules\business\business\model\Business;
use go\modules\business\business\model\EmployeeAgreement;
use go\modules\business\catalog\model\Article;
use go\modules\business\catalog\model\Category as CatalogCategory;
use go\modules\business\contracts\model\Contract;
use go\modules\business\contracts\model\ContractBook;
use go\modules\business\finance\model\Debtor;
use go\modules\business\finance\model\DebtorProfile;
use go\modules\business\finance\model\FinanceBook;
use go\modules\business\finance\model\FinanceDocument;
use go\modules\business\finance\model\Payment;
use go\modules\business\forms\model\Form;
use go\modules\business\forms\model\FormBook;
use go\modules\business\forms\model\FormParticipant;
use go\modules\business\kanban\model\Board;
use go\modules\business\kanban\model\Card;
use go\modules\business\mcp\model\McpKey;
use go\modules\business\newsletters\model\AddressList;
use go\modules\business\newsletters\model\Newsletter;
use go\modules\business\projects3\model\Project3;
use go\modules\business\projects3\model\ProjectBook;
use go\modules\business\projects3\model\ProjectExpense;
use go\modules\business\registration\model\Registration;
use go\modules\business\reports\model\Report;
use go\modules\business\reports\model\ReportFilter;
use go\modules\business\support\model\SupportList;
use go\modules\business\support\model\SupportTicket;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\tasks\model\Task;
use go\modules\community\tasks\model\TaskList;

require_once __DIR__ . '/../../core/jmap/EntityIsolationTestCase.php';
require_once __DIR__ . '/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/fixtures/ModuleRightsTrait.php';

/**
 * The entities of the business modules
 */
class EntityIsolationTest extends EntityIsolationTestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private const MODULES = [
		'business', 'catalog', 'finance', 'contracts', 'projects3', 'registration', 'kanban', 'newsletters', 'forms', 'reports', 'support', 'automation', 'mcp'
	];

	protected static function intended(): array
	{
		return [
			'FinanceDocument: take over: createdBy changed createdBy' => 'The "Owner" field in the dialog',
			'Contract: take over: createdBy changed createdBy' => 'The "Owner" field in the dialog',
		];
	}

	protected static function covers(EntityType $type): bool
	{
		return $type->getModule()->package === 'business';
	}

	protected static function setUpModules(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		foreach (self::MODULES as $name) {
			self::installModuleTables('business', $name, $path . $name . '/install/install.sql');
		}
	}

	protected static function tearDownModules(): void
	{
		// install.sql of projects3 adds these to the tasks table, which isn't dropped
		if (in_array('business_projects3_project3', self::$createdModuleTables)) {
			foreach (['tasks_task_business_projects3_project3_id_fk', 'tasks_task_business_projects3_project3_milestone_id_fk'] as $fk) {
				go()->getDbConnection()->exec('ALTER TABLE `tasks_task` DROP FOREIGN KEY IF EXISTS `' . $fk . '`');
			}
		}
		self::uninstallModuleTables();
	}

	protected static function grantAccess(User $user): void
	{
		$groupId = $user->getPersonalGroup()->id;
		foreach (Module::find()->where(['enabled' => true]) as $module) {
			if ($module->package === 'business') {
				// Without this right a payment is always refused, so its other checks wouldn't be tested
				self::grantModuleRights('business', $module->name, $user, $module->name === 'finance' ? ['mayChangePayments'] : []);
				// Without a license an administrator has no rights either
				$cache = new \ReflectionProperty(Module::class, 'userRightsCache');
				$value = $cache->getValue();
				$value[$module->id][User::ID_SUPER_ADMIN] = (new \ReflectionMethod(Module::class, 'adminRights'))->invoke($module);
				$cache->setValue(null, $value);
			} else {
				go()->getDbConnection()->insertIgnore('core_permission', ['moduleId' => $module->id, 'groupId' => $groupId, 'rights' => 0])->execute();
			}
		}
	}

	/**
	 * There is no license in the tests, and the constructor checks it. So check only the module permission.
	 */
	protected static function controller(string $name): EntityController
	{
		$type = EntityType::findByName($name);
		if ($type->getModule()->package !== 'business') {
			return parent::controller($name);
		}
		$cls = new \ReflectionClass(Router::entityControllerClass($type));
		$controller = $cls->newInstanceWithoutConstructor();
		(new \ReflectionProperty($controller, 'rights'))->setValue($controller, (new \ReflectionMethod($controller, 'getClassRights'))->invoke($controller));
		if (!(new \ReflectionMethod($controller, 'checkModulePermissions'))->invoke($controller)) {
			throw new Forbidden();
		}
		return $controller;
	}

	private static function unique(): string
	{
		return uniqid('isolation');
	}

	protected static function recipes(): array
	{
		return [
			// Containers and items of the free modules that the business items need
			'AddressBook' => ['create' => fn() => self::save(new AddressBook(), ['name' => self::unique()])],
			'Contact' => [
				'create' => fn() => self::save(new Contact(), ['addressBookId' => self::item('AddressBook')->id, 'isOrganization' => true, 'name' => self::unique()]),
				'container' => ['addressBookId', 'AddressBook']
			],
			'TaskList' => ['create' => fn() => self::save(new TaskList(), ['name' => self::unique(), 'role' => 'list'])],
			'Task' => [
				'create' => fn() => self::save(new Task(), ['tasklistId' => self::item('TaskList')->id, 'title' => self::unique()]),
				'container' => ['tasklistId', 'TaskList']
			],

			'Business' => ['create' => fn() => self::save(new Business(), ['name' => self::unique(), 'vatRates' => [['name' => 'High', 'rate' => 21]]]), 'onBehalf' => true],
			'Activity' => [
				'create' => fn() => self::save(new Activity(), ['name' => self::unique(), 'code' => 'ISO', 'type' => 'work', 'units' => 1, 'description' => '']),
				'admin' => true,
				'public' => 'Users choose an activity for their time entries'
			],
			'EmployeeAgreement' => ['create' => fn(User $user) => self::agreement($user), 'onBehalf' => true],
			'Employee' => ['skip' => 'A property of User, there is no entity'],
			'VatRate' => ['skip' => 'A property of Business, there is no entity'],

			'Article' => [
				'create' => fn() => self::save(new Article(), ['businessId' => self::item('Business')->id, 'number' => self::unique(), 'name' => self::unique(), 'description' => '']),
				'onBehalf' => true,
				'container' => ['businessId', 'Business']
			],
			'CatalogCategory' => [
				'create' => fn() => self::save(new CatalogCategory(), ['name' => self::unique()]),
				'admin' => true,
				'public' => 'The tree of the catalog. The articles have their own permissions'
			],

			'FinanceBook' => [
				'create' => fn() => self::save(new FinanceBook(), ['name' => self::unique(), 'businessId' => self::item('Business')->id, 'type' => FinanceBook::TYPE_PURCHASE_INVOICE]),
				'onBehalf' => true
			],
			'FinanceDocument' => [
				'create' => fn() => self::save(new FinanceDocument(), [
					'bookId' => self::item('FinanceBook')->id, 'customerId' => self::item('Contact')->id,
					'itemGroups' => [['items' => [['description' => 'Work', 'quantity' => 1, 'unitPrice' => 100, 'vatRate' => 0]]]]
				]),
				'onBehalf' => true,
				'container' => ['bookId', 'FinanceBook']
			],
			'DebtorProfile' => [
				'create' => fn() => self::save(new DebtorProfile(), ['name' => self::unique(), 'businessId' => self::item('Business')->id]),
				'onBehalf' => true,
				'container' => ['businessId', 'Business']
			],
			'Debtor' => ['skip' => 'Has two keys and is made by the server for invoices, see tests/go/modules/business/finance/controller/DebtorTest.php'],
			'Payment' => [
				'create' => fn() => self::save(new Payment(), ['businessId' => self::item('Business')->id, 'amount' => 10, 'description' => self::unique()]),
				'onBehalf' => true,
				'container' => ['businessId', 'Business']
			],

			'ContractBook' => [
				'create' => fn() => self::save(new ContractBook(), ['name' => self::unique(), 'businessId' => self::item('Business')->id, 'targetBookId' => self::item('FinanceBook')->id]),
				'onBehalf' => true
			],
			'Contract' => [
				'create' => fn() => self::save(new Contract(), [
					'bookId' => self::item('ContractBook')->id, 'customerId' => self::item('Contact')->id, 'description' => self::unique(), 'reference' => '', 'startsAt' => new DateTime('2030-01-01')
				]),
				'onBehalf' => true,
				'container' => ['bookId', 'ContractBook']
			],

			'ProjectBook' => ['create' => fn() => self::save(new ProjectBook(), ['name' => self::unique(), 'businessId' => self::item('Business')->id]), 'onBehalf' => true],
			'Project3' => [
				'create' => fn() => self::save(new Project3(), ['name' => self::unique(), 'bookId' => self::item('ProjectBook')->id]),
				'onBehalf' => true,
				'container' => ['bookId', 'ProjectBook']
			],
			'ProjectExpense' => [
				'create' => fn() => self::save(new ProjectExpense(), ['projectId' => self::item('Project3')->id, 'date' => new DateTime('2030-01-01'), 'description' => self::unique()]),
				'onBehalf' => true,
				'container' => ['projectId', 'Project3']
			],

			'Registration' => ['create' => fn(User $user) => self::registration($user), 'onBehalf' => true],

			'Board' => ['create' => fn() => self::save(new Board(), ['name' => self::unique(), 'columns' => [['label' => 'To do', 'sortOrder' => 1]]]), 'onBehalf' => true],
			'Card' => [
				'create' => fn() => self::save(new Card(), [
					'boardId' => self::item('Board')->id, 'columnId' => array_values(Board::findById(self::item('Board')->id)->columns)[0]->id, 'entity' => 'Task', 'entityId' => self::item('Task')->id, 'sortOrder' => 1
				]),
				'onBehalf' => true,
				'container' => ['boardId', 'Board']
			],

			'AddressList' => ['create' => fn() => self::save(new AddressList(), ['name' => self::unique(), 'entity' => 'Contact', 'entities' => [['entityId' => self::item('Contact')->id]]]), 'onBehalf' => true],
			'SmtpAccount' => [
				'create' => fn() => self::save(new SmtpAccount(), ['module' => ['package' => 'business', 'name' => 'newsletters'], 'hostname' => 'localhost', 'port' => 25, 'fromName' => 'x', 'fromEmail' => 'x@example.com']),
				'onBehalf' => true
			],
			'Newsletter' => [
				'create' => fn() => self::save(new Newsletter(), ['addressListId' => self::item('AddressList')->id, 'subject' => self::unique(), 'body' => 'x', 'paused' => true, 'smtpAccountId' => self::item('SmtpAccount')->id]),
				'onBehalf' => true,
				'container' => ['addressListId', 'AddressList']
			],

			'FormBook' => ['create' => fn() => self::save(new FormBook(), ['name' => self::unique()]), 'onBehalf' => true],
			'Form' => [
				'create' => fn() => self::save(new Form(), ['bookId' => self::item('FormBook')->id, 'title' => self::unique(), 'description' => '']),
				'onBehalf' => true,
				'container' => ['bookId', 'FormBook']
			],
			'FormParticipant' => [
				'create' => fn(User $user) => self::save(new FormParticipant(), ['formId' => self::item('Form')->id, 'userId' => $user->id]),
				'onBehalf' => true,
				'container' => ['formId', 'Form']
			],

			'Report' => ['create' => fn() => self::save(new Report(), ['name' => self::unique(), 'fromEntity' => 'Contact']), 'onBehalf' => true],
			'ReportFilter' => [
				'create' => fn() => self::save(new ReportFilter(), ['reportId' => self::item('Report')->id, 'name' => self::unique(), 'type' => 'fixed', 'filter' => '{}']),
				'onBehalf' => true,
				'container' => ['reportId', 'Report']
			],

			'SupportList' => ['create' => fn() => self::save(new SupportList(), ['name' => self::unique()]), 'onBehalf' => true],
			'SupportTicket' => [
				'create' => fn() => self::save(new SupportTicket(), ['tasklistId' => self::item('SupportList')->id, 'title' => self::unique()]),
				'onBehalf' => true,
				'container' => ['tasklistId', 'SupportList']
			],

			'Automation' => ['create' => fn() => self::automation(), 'admin' => true],
			'McpKey' => ['create' => fn(User $user) => self::save(new McpKey(), ['name' => self::unique(), 'userId' => $user->id])],
		];
	}

	private static function agreement(User $user): EmployeeAgreement
	{
		go()->getDbConnection()->insertIgnore('business_employee', ['id' => $user->id, 'businessId' => self::item('Business')->id])->execute();
		return self::save(new EmployeeAgreement(), ['employeeId' => $user->id, 'start' => new DateTime('2030-01-01'), 'mo' => 480]);
	}

	private static function registration(User $user): Registration
	{
		$activity = self::$current['Activity'] ?? self::$items['Activity'];
		return self::save(new Registration(), [
			'employeeId' => $user->id, 'activityId' => $activity->id, 'startDate' => new DateTime('2030-01-02'), 'startTime' => '09:00', 'bookedMinutes' => 60, 'comment' => self::unique()
		]);
	}

	/** Inserted directly, because the action needs an e-mail account */
	private static function automation(): Automation
	{
		go()->getDbConnection()->insert('business_automation_automation', [
			'createdBy' => User::ID_SUPER_ADMIN, 'createdAt' => new \DateTime(), 'modifiedBy' => User::ID_SUPER_ADMIN, 'name' => self::unique(), 'entityTypeId' => Task::entityType()->getId(), 'actionType' => 'email'
		])->execute();
		return Automation::findById(go()->getDbConnection()->getPDO()->lastInsertId());
	}
}
