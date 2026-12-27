<?php

namespace go\modules\business\finance\controller;

use go\core\acl\model\AclItemEntity;
use go\core\auth\TemporaryState;
use go\core\controller\EmailTemplate as EmailTemplateController;
use go\core\controller\PdfTemplate as PdfTemplateController;
use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\core\model\Module;
use go\core\model\PdfTemplate;
use go\core\model\User;
use go\core\orm\Entity;
use go\modules\business\business\model\Business;
use go\modules\business\finance\model\DebtorProfile;
use go\modules\business\finance\model\FinanceBook;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * The templates of finance contain things like the bank account number on an invoice. They have the permissions of the
 * book, business or debtor profile they belong to.
 */
class TemplatePermissionTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;
	private static ?User $user = null;
	/** @var Business[]|FinanceBook[] */
	private static array $owners = [];

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');

			$name = uniqid('fintpl');
			self::$user = new User();
			self::$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			self::save(self::$user);

			foreach (['none', 'other'] as $key) {
				$business = new Business();
				$business->name = $name . $key;
				$business->setAcl([\go\core\model\Group::ID_INTERNAL => null, \go\core\model\Group::ID_EVERYONE => null]);
				self::$owners['business' . $key] = self::save($business);

				$book = new FinanceBook();
				$book->setValues(['name' => $name . $key, 'businessId' => $business->id, 'type' => FinanceBook::TYPE_SALES_INVOICE]);
				$book->setAcl([\go\core\model\Group::ID_INTERNAL => null, \go\core\model\Group::ID_EVERYONE => null]);
				self::$owners['book' . $key] = self::save($book);
			}
			self::grantModuleRights('business', 'finance', self::$user, []);
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach (array_reverse(self::$owners) as $owner) {
			$owner::delete(['id' => $owner->id]);
		}
		self::$owners = [];
		if (self::$user) {
			User::delete(['id' => self::$user->id]);
			self::$user = null;
		}
		(new \ReflectionProperty(Module::class, 'userRightsCache'))->setValue(null, []);
		// Templates of the module have no foreign key
		$module = Module::findByName('business', 'finance', null);
		if ($module) {
			go()->getDbConnection()->delete('core_pdf_template', ['moduleId' => $module->id])->execute();
		}
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		go()->getDbConnection()->beginTransaction();
	}

	protected function tearDown(): void
	{
		go()->getDbConnection()->rollBack();
		self::clearAclCache();
	}

	private static function clearAclCache(): void
	{
		(new \ReflectionProperty(Acl::class, 'permissionLevelCache'))->setValue(null, []);
		(new \ReflectionProperty(AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);
	}

	private static function save(Entity $entity): Entity
	{
		if (!$entity->save()) {
			throw new \Exception($entity->getValidationErrorsAsString());
		}
		return $entity;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
	}

	/** The permission of the user on the business and the book */
	private function share(string $owner, int $level): void
	{
		$acl = Acl::findById(self::$owners[$owner]->findAclId());
		$acl->addGroup(self::$user->getPersonalGroup()->id, $level);
		$this->assertTrue($acl->save());
		self::clearAclCache();
	}

	private function key(string $type): string
	{
		if ($type === 'debtor-action') {
			$profile = DebtorProfile::find()->where(['businessId' => self::$owners['businessnone']->id])->single();
			return $type . '-' . $profile->actions[0]->id;
		}
		return $type . '-' . self::$owners[$type === 'statement' ? 'businessnone' : 'booknone']->id;
	}

	/** An e-mail template can't be saved without these in this version */
	private static function content(string $class): array
	{
		return $class === EmailTemplate::class ? ['subject' => 'Test', 'body' => 'Test'] : [];
	}

	private function template(string $class, string $key): Entity
	{
		$template = $class::find()->where(['key' => $key])->single();
		if (!$template) {
			$template = new $class();
			$template->setModule(['package' => 'business', 'name' => 'finance']);
			$template->setValues(['name' => 'Extra', 'key' => $key] + self::content($class));
			self::save($template);
		}
		return $template;
	}

	/** [can the user read, can the user change] */
	private function access(string $class, string $controller, string $key): array
	{
		$template = $this->template($class, $key);
		self::actAs(self::$user->id);
		$c = new $controller();
		$read = count($c->get(['ids' => [$template->id]])->getArray()['list']);
		$c->set(['update' => [$template->id => ['name' => 'Changed']], 'create' => ['new' => ['moduleId' => $template->moduleId, 'name' => 'Created', 'key' => $key] + self::content($class)]]);
		self::actAs(User::ID_SUPER_ADMIN);

		$changed = $class::findById($template->id)->name === 'Changed';
		$created = (bool) $class::find()->where(['key' => $key, 'name' => 'Created'])->single();
		$this->assertSame($changed, $created, 'Creating and changing need the same permission');
		return [$read === 1, $changed];
	}

	public static function templates(): array
	{
		return [
			'pdf of a book' => [PdfTemplate::class, PdfTemplateController::class, 'fb-def', 'booknone', Acl::LEVEL_MANAGE],
			'e-mail of a book' => [EmailTemplate::class, EmailTemplateController::class, 'fb-def', 'booknone', Acl::LEVEL_MANAGE],
			'extra pdf of a book' => [PdfTemplate::class, PdfTemplateController::class, 'fb-xtr', 'booknone', Acl::LEVEL_MANAGE],
			'statement' => [PdfTemplate::class, PdfTemplateController::class, 'statement', 'businessnone', Acl::LEVEL_MANAGE],
			'reminder' => [EmailTemplate::class, EmailTemplateController::class, 'debtor-action', 'businessnone', Acl::LEVEL_WRITE],
		];
	}

	#[DataProvider('templates')]
	public function testPermissionsOfTheOwner(string $class, string $controller, string $type, string $owner, int $required): void
	{
		$key = $this->key($type);

		$this->assertSame([false, false], $this->access($class, $controller, $key), 'Without permission');

		$this->share($owner, Acl::LEVEL_READ);
		$this->assertSame([true, false], $this->access($class, $controller, $key), 'With read permission');

		$this->share($owner, $required);
		$this->assertSame([true, true], $this->access($class, $controller, $key), 'With the required permission');
	}

	/**
	 * A template can't be moved between books when the user manages only one of them
	 */
	public function testTemplateCantBeMovedToOrFromAnotherBook(): void
	{
		$this->share('bookother', Acl::LEVEL_MANAGE);
		$ownKey = 'fb-def-' . self::$owners['bookother']->id;
		$otherKey = $this->key('fb-def');
		$own = $this->template(PdfTemplate::class, $ownKey);
		$other = $this->template(PdfTemplate::class, $otherKey);

		self::actAs(self::$user->id);
		(new PdfTemplateController())->set(['update' => [$own->id => ['key' => $otherKey], $other->id => ['key' => $ownKey]]]);
		self::actAs(User::ID_SUPER_ADMIN);

		$this->assertSame($ownKey, PdfTemplate::findById($own->id)->key);
		$this->assertSame($otherKey, PdfTemplate::findById($other->id)->key);
	}
}
