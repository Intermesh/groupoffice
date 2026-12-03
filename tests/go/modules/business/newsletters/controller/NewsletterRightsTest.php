<?php
namespace go\modules\business\newsletters\controller;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Module;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use go\modules\business\newsletters\model\AddressList as AddressListModel;
use go\modules\business\newsletters\model\Newsletter as NewsletterModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * Creating address lists and changing the newsletters of others need the "Manage newsletters" right. "Manage" only
 * allows changing the module settings and permissions.
 */
class NewsletterRightsTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	private static $authState;

	/**
	 * @var array<string, User> Users by the rights they have
	 */
	private static array $users = [];

	private static ?AddressListModel $addressList = null;

	private ?NewsletterModel $newsletter = null;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'newsletters', $path . 'newsletters/install/install.sql');

			foreach (self::ROLES as $role => $rights) {
				$name = uniqid('nlrights');
				$user = new User();
				$user->setValues([
					'username' => $name,
					'displayName' => $name,
					'email' => $name . '@example.com',
					'password' => 'Pa55word!!xyz'
				]);
				if (!$user->save()) {
					throw new \Exception($user->getValidationErrorsAsString());
				}
				self::$users[$role] = $user;
				self::grantModuleRights('business', 'newsletters', $user, $rights);
			}

			// A list of the administrator that the users can only read
			self::$addressList = new AddressListModel();
			self::$addressList->name = uniqid('nlrights');
			self::$addressList->setEntity('Contact');
			$acl = [Group::ID_INTERNAL => null, Group::ID_EVERYONE => null];
			foreach (self::$users as $user) {
				$acl[$user->getPersonalGroup()->id] = Acl::LEVEL_READ;
			}
			self::$addressList->setAcl($acl);
			if (!self::$addressList->save()) {
				throw new \Exception(self::$addressList->getValidationErrorsAsString());
			}
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
	}

	private static function cleanUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset(self::$addressList->id)) {
			AddressListModel::delete(['id' => self::$addressList->id]);
		}
		self::$addressList = null;
		foreach (self::$users as $user) {
			self::revokeModuleRights('business', 'newsletters', $user);
			User::delete(['id' => $user->id]);
		}
		self::$users = [];
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
	}

	protected function setUp(): void
	{
		// A newsletter of the administrator
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->newsletter = new NewsletterModel();
		$this->newsletter->setValues([
			'addressListId' => self::$addressList->id,
			'subject' => 'Test',
			'body' => 'Test'
		]);
		$this->assertTrue($this->newsletter->save(), $this->newsletter->getValidationErrorsAsString());

		// A newsletter without recipients can't be loaded: the number of sent messages is null then
		go()->getDbConnection()->insert('newsletters_newsletter_entity', ['newsletterId' => $this->newsletter->id, 'entityId' => 1])->execute();
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset($this->newsletter->id)) {
			NewsletterModel::delete(['id' => $this->newsletter->id]);
		}
	}

	/**
	 * The module rights of the test users by role
	 */
	private const ROLES = [
		'manage newsletters' => ['mayManageNewsletters'],
		'module access only' => [],
		'manage only' => ['mayManage'],
	];

	/**
	 * @return array<string, array{string, bool}> The role of the user and whether the work is allowed
	 */
	public static function rightsProvider(): array
	{
		return [
			'manage newsletters' => ['manage newsletters', true],
			'module access only' => ['module access only', false],
			'manage only' => ['manage only', false],
		];
	}

	/**
	 * Without a license the module is only available to administrators, so the constructor is skipped and the rights
	 * are those of the core_permission record of the user.
	 *
	 * @template T of object
	 * @param class-string<T> $class
	 * @return T
	 */
	private function controller(string $class, User $user): object
	{
		go()->setAuthState(new TemporaryState($user->id));
		$controller = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
		$rights = Module::findByName('business', 'newsletters', null)->getUserRights($user->id);
		(new \ReflectionProperty(\go\core\Controller::class, 'rights'))->setValue($controller, $rights);
		return $controller;
	}

	#[DataProvider('rightsProvider')]
	public function testCreateAddressList(string $role, bool $allowed): void
	{
		$controller = $this->controller(AddressList::class, self::$users[$role]);

		$list = new AddressListModel();
		$list->name = 'New list';
		$list->setEntity('Contact');

		$this->assertSame($allowed, (new \ReflectionMethod($controller, 'canCreate'))->invoke($controller, $list));
	}

	#[DataProvider('rightsProvider')]
	public function testUpdateNewsletterOfOtherUser(string $role, bool $allowed): void
	{
		$controller = $this->controller(Newsletter::class, self::$users[$role]);

		// canUpdate() is called after the changes of the client are applied
		$newsletter = NewsletterModel::findById($this->newsletter->id);
		$newsletter->subject = 'Changed';

		$this->assertSame($allowed, (new \ReflectionMethod($controller, 'canUpdate'))->invoke($controller, $newsletter));
	}
}
