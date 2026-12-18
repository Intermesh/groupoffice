<?php
namespace go\modules\legacy\billing;

use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Billing\BillingModule;
use GO\Billing\Controller\OrderController;
use GO\Billing\Controller\ProductController;
use GO\Billing\Model\Item;
use GO\Billing\Model\Order;
use GO\Billing\Model\OrderStatus;
use GO\Billing\Model\Product;
use GO\Billing\Model\ProductCategory;
use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../business/fixtures/ModuleRightsTrait.php';

/**
 * Changing the product catalog requires the "Change product catalog" right and changing the user and the sales agents
 * of orders the "Assign orders" right. "Manage" only allows changing the module settings and permissions.
 */
class BillingRightsTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	/** @var User[] Users by the name of the data provider row */
	private static array $users = [];
	private static ?Acl $bookAcl = null;
	private static int $bookId = 0;
	private static int $productId = 0;
	private static int $orderId = 0;

	private $authState;
	private bool $ignoreAcl;
	private bool $disableModelCache;
	/** @var int[] Product categories created by a test */
	private array $categoryIds = [];
	/** @var int[] Order statuses created by a test */
	private array $statusIds = [];

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(BillingModule::class)) {
			self::markTestSkipped('The billing module is required');
		}

		$authState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);
			self::installModuleTables(null, 'billing', go()->getEnvironment()->getInstallPath() . '/promodules/billing/install/install.sql');

			foreach (self::rightsProvider() as $name => [$rights]) {
				self::$users[$name] = self::createUser();
				self::grantModuleRights('legacy', 'billing', self::$users[$name], $rights);
			}

			// A book that all users may write in
			$ignore = \GO::setIgnoreAclPermissions(true);
			self::$bookAcl = new Acl();
			self::$bookAcl->usedIn = 'test';
			self::$bookAcl->ownedBy = User::ID_SUPER_ADMIN;
			self::$bookAcl->save();
			foreach (self::$users as $user) {
				self::$bookAcl->addGroup($user->getPersonalGroup()->id, Acl::WRITE_PERMISSION);
			}
			\GO::setIgnoreAclPermissions($ignore);

			go()->getDbConnection()->insert('bs_books', [
				'user_id' => User::ID_SUPER_ADMIN,
				'name' => 'Billing rights test',
				'acl_id' => self::$bookAcl->id
			])->execute();
			self::$bookId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

			go()->getDbConnection()->insert('bs_products', ['article_id' => 'rights-test', 'stock' => 10])->execute();
			self::$productId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

			go()->getDbConnection()->insert('bs_orders', [
				'book_id' => self::$bookId,
				'user_id' => User::ID_SUPER_ADMIN,
				'telesales_agent' => User::ID_SUPER_ADMIN,
				'fieldsales_agent' => User::ID_SUPER_ADMIN,
				'customer_to' => '',
				'customer_country' => 'NL'
			])->execute();
			self::$orderId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

			go()->getDbConnection()->insert('bs_items', [
				'order_id' => self::$orderId,
				'product_id' => self::$productId,
				'amount' => 2
			])->execute();
		} catch (\Throwable $e) {
			// tearDownAfterClass() isn't called when this fails
			self::cleanUp();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
	}

	private static function cleanUp(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		$ignore = \GO::setIgnoreAclPermissions(true);
		try {
			if (self::$orderId) {
				go()->getDbConnection()->delete('bs_items', ['order_id' => self::$orderId])->execute();
				go()->getDbConnection()->delete('bs_orders', ['id' => self::$orderId])->execute();
				self::$orderId = 0;
			}
			if (self::$productId) {
				go()->getDbConnection()->delete('bs_products', ['id' => self::$productId])->execute();
				self::$productId = 0;
			}
			if (self::$bookId) {
				go()->getDbConnection()->delete('bs_books', ['id' => self::$bookId])->execute();
				self::$bookId = 0;
			}
			if (self::$bookAcl) {
				self::$bookAcl->delete();
				self::$bookAcl = null;
			}
			foreach (self::$users as $user) {
				self::revokeModuleRights('legacy', 'billing', $user);
			}
			if (!empty(self::$users)) {
				User::delete(['id' => array_map(fn(User $user) => $user->id, array_values(self::$users))]);
				self::$users = [];
			}
			self::uninstallModuleTables();
		} finally {
			\GO::setIgnoreAclPermissions($ignore);
			go()->setAuthState($authState);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->ignoreAcl = \GO::$ignoreAclPermissions;
		$this->disableModelCache = \GO::$disableModelCache;
		// Models remember the permission level of the user they were first used by
		\GO::$disableModelCache = true;
		\GO::$ignoreAclPermissions = false;
	}

	protected function tearDown(): void
	{
		if (!empty($this->categoryIds)) {
			go()->getDbConnection()->delete('bs_product_categories', ['id' => $this->categoryIds])->execute();
		}
		if (!empty($this->statusIds)) {
			go()->getDbConnection()->delete('bs_order_statuses', ['id' => $this->statusIds])->execute();
		}
		go()->getDbConnection()->update('bs_products', ['stock' => 10, 'sort_order' => 0], ['id' => self::$productId])->execute();
		go()->getDbConnection()->update('bs_orders', [
			'user_id' => User::ID_SUPER_ADMIN,
			'telesales_agent' => User::ID_SUPER_ADMIN,
			'fieldsales_agent' => User::ID_SUPER_ADMIN,
			'status_id' => 0
		], ['id' => self::$orderId])->execute();

		// testOrderStatusChangesStock() uses the model cache
		foreach ([Order::class, Item::class, Product::class, OrderStatus::class] as $class) {
			\GO::modelCache()->remove($class);
		}

		\GO::$ignoreAclPermissions = $this->ignoreAcl;
		\GO::$disableModelCache = $this->disableModelCache;
		go()->setAuthState($this->authState);
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
	}

	/**
	 * The rights of the user, whether they may change the product catalog and whether they may assign orders
	 */
	public static function rightsProvider(): array
	{
		return [
			'module access' => [[], false, false],
			'manage' => [['mayManage'], false, false],
			'change products' => [['mayChangeProducts'], true, false],
			'assign orders' => [['mayAssignOrders'], false, true],
		];
	}

	private static function createUser(): User
	{
		$name = uniqid('billingrights');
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
		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function actAsUser(string $name): User
	{
		self::actAs(self::$users[$name]->id);
		return self::$users[$name];
	}

	#[DataProvider('rightsProvider')]
	public function testRights(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$this->actAsUser($this->dataName());
		$this->assertSame($mayChangeProducts, BillingModule::mayChangeProducts());
		$this->assertSame($mayAssignOrders, BillingModule::mayAssignOrders());
	}

	public function testAdminHasAllRights(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue(BillingModule::mayChangeProducts());
		$this->assertTrue(BillingModule::mayAssignOrders());
	}

	/**
	 * Everyone may read the catalog, only users with the "Change product catalog" right may change it
	 */
	#[DataProvider('rightsProvider')]
	public function testProductPermissionLevel(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$this->actAsUser($this->dataName());
		$product = Product::model()->findByPk(self::$productId);
		$this->assertNotNull($product);
		$this->assertTrue($product->checkPermissionLevel(Acl::READ_PERMISSION));
		$this->assertSame($mayChangeProducts, $product->checkPermissionLevel(Acl::WRITE_PERMISSION));
		$this->assertSame($mayChangeProducts, $product->checkPermissionLevel(Acl::DELETE_PERMISSION));
	}

	#[DataProvider('rightsProvider')]
	public function testSaveProductCategory(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$this->actAsUser($this->dataName());
		$category = new ProductCategory();

		try {
			$this->assertTrue($category->save());
			$this->categoryIds[] = $category->id;
			$this->assertTrue($mayChangeProducts, 'A user without the "Change product catalog" right saved a category');
		} catch (AccessDenied $e) {
			$this->assertFalse($mayChangeProducts, 'Saving a category was refused');
		}
	}

	#[DataProvider('rightsProvider')]
	public function testSaveProductSortOrder(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$this->actAsUser($this->dataName());
		$controller = (new \ReflectionClass(ProductController::class))->newInstanceWithoutConstructor();

		try {
			$controller->actionSaveProductSortOrder(['sort_order' => json_encode([5 => self::$productId])]);
			$this->assertTrue($mayChangeProducts, 'A user without the "Change product catalog" right changed the sort order');
		} catch (AccessDenied $e) {
			$this->assertFalse($mayChangeProducts, 'Changing the sort order was refused');
		}

		$sortOrder = go()->getDbConnection()->selectSingleValue('sort_order')->from('bs_products')->where(['id' => self::$productId])->single();
		$this->assertSame($mayChangeProducts ? 5 : 0, (int) $sortOrder);
	}

	/**
	 * The product dialog deletes the image before the product is saved
	 */
	#[DataProvider('rightsProvider')]
	public function testSubmitProduct(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$this->actAsUser($this->dataName());
		$controller = (new \ReflectionClass(ProductController::class))->newInstanceWithoutConstructor();
		$product = Product::model()->findByPk(self::$productId);
		$response = [];
		$params = [
			'id' => self::$productId,
			'formatted_total_price' => '0',
			'formatted_list_price' => '0',
			'formatted_cost_price' => '0'
		];

		if (!$mayChangeProducts) {
			$this->expectException(AccessDenied::class);
		}
		$method = new \ReflectionMethod(ProductController::class, 'beforeSubmit');
		$this->assertNotFalse($method->invokeArgs($controller, [&$response, &$product, &$params]));
	}

	/**
	 * Changing the status of an order changes the stock of its products, also for users without the "Change product
	 * catalog" right
	 */
	#[DataProvider('rightsProvider')]
	public function testOrderStatusChangesStock(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$this->actAsUser($this->dataName());

		foreach ([0, 1] as $removeFromStock) {
			go()->getDbConnection()->insert('bs_order_statuses', [
				'book_id' => self::$bookId,
				'remove_from_stock' => $removeFromStock,
				'acl_id' => self::$bookAcl->id
			])->execute();
			$this->statusIds[] = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		}
		go()->getDbConnection()->update('bs_orders', ['status_id' => $this->statusIds[0]], ['id' => self::$orderId])->execute();

		// The stock update changes and saves the product of the relation, which must be the same model
		\GO::$disableModelCache = false;
		$order = Order::model()->findByPk(self::$orderId);
		$order->status_id = $this->statusIds[1];
		(new \ReflectionMethod(Order::class, '_updateStock'))->invoke($order);

		$stock = go()->getDbConnection()->selectSingleValue('stock')->from('bs_products')->where(['id' => self::$productId])->single();
		$this->assertSame(8, (int) $stock);
	}

	private function removeProtectedAttributes(Order $order, array $attributes): array
	{
		$controller = (new \ReflectionClass(OrderController::class))->newInstanceWithoutConstructor();
		return (new \ReflectionMethod(OrderController::class, 'removeProtectedAttributes'))->invoke($controller, $order, $attributes);
	}

	private function assignmentAttributes(): array
	{
		return [
			'user_id' => User::ID_SUPER_ADMIN,
			'telesales_agent' => User::ID_SUPER_ADMIN,
			'fieldsales_agent' => User::ID_SUPER_ADMIN,
			'customer_name' => 'Rights test'
		];
	}

	#[DataProvider('rightsProvider')]
	public function testAssignExistingOrder(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$this->actAsUser($this->dataName());
		$order = Order::model()->findByPk(self::$orderId);

		$attributes = $this->removeProtectedAttributes($order, $this->assignmentAttributes());

		$this->assertSame('Rights test', $attributes['customer_name']);
		foreach (['user_id', 'telesales_agent', 'fieldsales_agent'] as $name) {
			$this->assertSame($mayAssignOrders, isset($attributes[$name]), $name);
		}
	}

	/**
	 * A new order already has the posted attributes before they're removed, so they must be reset to the current user
	 */
	#[DataProvider('rightsProvider')]
	public function testAssignNewOrder(array $rights, bool $mayChangeProducts, bool $mayAssignOrders): void
	{
		$user = $this->actAsUser($this->dataName());
		$order = new Order();
		$order->setAttributes($this->assignmentAttributes());

		$attributes = $this->removeProtectedAttributes($order, $this->assignmentAttributes());

		foreach (['user_id', 'telesales_agent', 'fieldsales_agent'] as $name) {
			$this->assertSame($mayAssignOrders, isset($attributes[$name]), $name);
			$this->assertSame($mayAssignOrders ? User::ID_SUPER_ADMIN : (int) $user->id, (int) $order->$name, $name);
		}
	}
}
