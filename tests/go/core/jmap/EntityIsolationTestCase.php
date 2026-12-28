<?php

namespace go\core\jmap;

use Closure;
use go\core\acl\model\AclItemEntity;
use go\core\acl\model\AclOwnerEntity;
use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\orm\PropertySchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Checks for every JMAP entity that one ordinary user can't read, change, delete or take over the items of another.
 *
 * The owner creates an item of every entity. The other user then tries everything the API offers, first without any
 * permission, then with read and with write permission on the container of the item. The tests don't check which error
 * is returned, but whether the item changed: a setter that saves does its work before a permission check refuses it.
 *
 * Subclasses return a recipe for each entity in {@see recipes()}. A new entity without a recipe fails
 * {@see testEveryEntityHasARecipe()}.
 */
abstract class EntityIsolationTestCase extends TestCase
{
	/** Properties that decide who owns an item or who has access to it. Write permission is not enough to change them. */
	private const OWNERSHIP = ['aclId', 'acl', 'createdBy', 'ownerId', 'userId', 'filesFolderId', 'entityId', 'entityTypeId'];

	/** Different for each user, or changed by the server */
	private const VOLATILE = ['permissionLevel', 'modifiedAt', 'modifiedBy', 'modSeq', 'userModSeq', 'lastUsedAt', 'uuid'];

	protected static ?User $owner = null;
	protected static ?User $other = null;

	/** @var array<string, Entity> The items of the owner, by entity name */
	protected static array $items = [];
	/** @var array<string, Entity> The items of the other user */
	protected static array $ownItems = [];
	/** @var array<string, string> Why an item could not be created */
	private static array $failed = [];

	/** The items of the user who is creating now, for recipes that need a container */
	protected static array $current = [];
	private static ?User $currentUser = null;

	private static $authState;
	private static bool $disableModelCache;

	/**
	 * How to create an item of each entity
	 *
	 * - create: function that returns a saved item of the current user. Use {@see item()} for its container.
	 * - admin: only administrators create it, so there is one item, made by the administrator
	 * - onBehalf: made by the administrator for each user, who can manage it. For items that need extra rights to create
	 * - container: [property, entity name] of the container that has the permissions
	 * - keep: the item isn't made by the test, so don't delete it
	 * - public: why every user may read it
	 * - skip: why it isn't tested
	 *
	 * @return array<string, array{create?: Closure, admin?: bool, onBehalf?: bool, keep?: bool, container?: array{0: string, 1: string}, public?: string, skip?: string}>
	 */
	abstract protected static function recipes(): array;

	/**
	 * What the test finds but is intended, as "Entity: test: problem". Don't use it for problems that must still be solved.
	 * The test fails when a line doesn't occur anymore.
	 *
	 * @return array<string, string> The problem and why it's intended
	 */
	protected static function intended(): array
	{
		return [];
	}

	/**
	 * Does this class test the entity? The classes of the modules that need a license have their own test.
	 */
	abstract protected static function covers(EntityType $type): bool;

	/** Install modules before the users and items are created */
	protected static function setUpModules(): void
	{
	}

	protected static function tearDownModules(): void
	{
	}

	/** Give the user access to the modules, without any other rights */
	abstract protected static function grantAccess(User $user): void;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		self::actAs(User::ID_SUPER_ADMIN);

		try {
			static::setUpModules();
			self::$owner = self::createUser('isoowner');
			self::$other = self::createUser('isoother');
			static::grantAccess(self::$owner);
			static::grantAccess(self::$other);

			self::$items = self::createItems(self::$owner);
			self::$ownItems = self::createItems(self::$other, false);
		} catch (Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach ([self::$ownItems, self::$items] as $items) {
			foreach (array_reverse($items) as $name => $item) {
				if (!empty(static::recipes()[$name]['keep'])) {
					continue;
				}
				try {
					$item::delete($item->primaryKeyValues());
				} catch (Throwable $e) {
					// Deleted with its container
				}
			}
		}
		foreach ([self::$owner, self::$other] as $user) {
			if ($user) {
				User::delete(['id' => $user->id]);
			}
		}
		self::$owner = self::$other = self::$currentUser = null;
		self::$items = self::$ownItems = self::$failed = self::$current = [];
		static::tearDownModules();
		\GO::$disableModelCache = self::$disableModelCache;
		go()->setAuthState(self::$authState);
	}

	/** Every test starts with the same items: what a test changes is rolled back, so a problem doesn't cause others */
	protected function setUp(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		self::clearAclCache();
		go()->getDbConnection()->beginTransaction();
	}

	protected function tearDown(): void
	{
		while (go()->getDbConnection()->inTransaction()) {
			go()->getDbConnection()->rollBack();
		}
		self::clearAclCache();
	}

	private static function clearAclCache(): void
	{
		(new \ReflectionProperty(Acl::class, 'permissionLevelCache'))->setValue(null, []);
		(new \ReflectionProperty(AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	protected static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private static function createItems(User $user, bool $withAdminItems = true): array
	{
		self::$current = [];
		self::$currentUser = $user;
		foreach (static::recipes() as $name => $recipe) {
			if (isset($recipe['skip']) || (!empty($recipe['admin']) && !$withAdminItems)) {
				continue;
			}
			self::actAs(empty($recipe['admin']) && empty($recipe['onBehalf']) ? $user->id : User::ID_SUPER_ADMIN);
			try {
				self::$current[$name] = $recipe['create']($user);
			} catch (Throwable $e) {
				self::$failed[$name] = get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
			}
		}
		self::actAs(User::ID_SUPER_ADMIN);
		return self::$current;
	}

	/** The item of the current user that a recipe above this one created */
	protected static function item(string $name): Entity
	{
		return self::$current[$name] ?? throw new \Exception("No item of $name");
	}

	/**
	 * Save a new entity with the given values
	 *
	 * @template T of Entity
	 * @param T $entity
	 * @return T
	 */
	protected static function save(Entity $entity, array $values): Entity
	{
		$entity->setValues($values);
		if ($entity instanceof AclOwnerEntity) {
			// Only for the owner, also when new items are shared by default
			$entity->setAcl([
				Group::ID_INTERNAL => null,
				Group::ID_EVERYONE => null,
				self::$currentUser->getPersonalGroup()->id => Acl::LEVEL_MANAGE
			]);
		}
		if (!$entity->save()) {
			throw new \Exception($entity->getValidationErrorsAsString());
		}
		return $entity;
	}

	public static function entityNames(): array
	{
		$names = [];
		foreach (static::recipes() as $name => $recipe) {
			if (!isset($recipe['skip'])) {
				$names[$name] = [$name];
			}
		}
		return $names;
	}

	protected static function controller(string $name): EntityController
	{
		$cls = Router::entityControllerClass(EntityType::findByName($name));
		return new $cls();
	}

	/**
	 * Call a controller method as the other user
	 *
	 * @return array The response, or only the key "exception" when it was refused with one
	 */
	private static function call(string $name, string $method, array $params): array
	{
		self::actAs(self::$other->id);
		try {
			$controller = static::controller($name);
			if (!is_callable([$controller, $method])) {
				return [];
			}
			$response = $controller->$method($params);
			return json_decode(json_encode($response instanceof \go\core\util\ArrayObject ? $response->getArray() : $response), true) ?? [];
		} catch (Throwable $e) {
			return ['exception' => get_class($e) . ': ' . $e->getMessage()];
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}

	/** The stored item as an administrator sees it, or null when it's gone */
	private static function snapshot(string $name): ?array
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$item = self::$items[$name];
		$stored = $item::findById($item->id());
		if (!$stored) {
			return null;
		}
		$values = json_decode(json_encode($stored->toArray()), true);
		// Not all of these are in the API
		foreach (['aclId', 'createdBy', 'filesFolderId', 'userId', 'ownerId'] as $prop) {
			if (property_exists($stored, $prop)) {
				$property = new \ReflectionProperty($stored, $prop);
				$values[$prop] = $property->isInitialized($stored) ? $property->getValue($stored) : null;
			}
		}
		return array_diff_key($values, array_flip(self::VOLATILE));
	}

	/** The properties that have another value */
	private static function changedProps(?array $before, ?array $after): array
	{
		if (!isset($after)) {
			return ['(deleted)'];
		}
		$changed = [];
		foreach ($before + $after as $key => $value) {
			if (($before[$key] ?? null) != ($after[$key] ?? null)) {
				$changed[] = $key;
			}
		}
		return $changed;
	}

	/** The entity that has the ACL of the item, or null when the permission doesn't come from an ACL */
	private static function aclOwner(string $name): ?AclOwnerEntity
	{
		$item = self::$items[$name] ?? null;
		while ($item && !($item instanceof AclOwnerEntity)) {
			$name = static::recipes()[$name]['container'][1] ?? null;
			$item = isset($name) ? (self::$items[$name] ?? null) : null;
		}
		return $item;
	}

	/** Give the other user a permission level on the item or its container. 0 removes the permission */
	private static function share(string $name, int $level): bool
	{
		$owner = self::aclOwner($name);
		if (!$owner) {
			return false;
		}
		$acl = Acl::findById($owner->findAclId());
		$groupId = self::$other->getPersonalGroup()->id;
		if ($level) {
			$acl->addGroup($groupId, $level);
		} else {
			$acl->removeGroup($groupId);
		}
		self::assertTrue($acl->save());
		self::clearAclCache();
		return true;
	}

	/**
	 * Values a client can send for each property, different from the stored ones
	 *
	 * @return array<string, mixed>
	 */
	private static function attackValues(string $name): array
	{
		$item = self::$items[$name];
		$schema = PropertySchema::build(get_class($item));
		$props = $schema['$defs'][substr($schema['$ref'], strlen('#/$defs/'))]['properties'] ?? [];
		$stored = self::snapshot($name);
		$otherId = self::$other->id;

		$values = [];
		foreach ($props as $prop => $def) {
			if ($prop === 'id') {
				continue;
			}
			$types = (array) ($def['type'] ?? []);
			if (in_array($prop, ['createdBy', 'ownerId', 'userId', 'responsibleUserId', 'goUserId', 'defaultOwnerId'], true)) {
				$values[$prop] = $otherId;
			} elseif ($prop === 'acl') {
				$values[$prop] = [self::$other->getPersonalGroup()->id => Acl::LEVEL_MANAGE];
			} elseif (in_array('boolean', $types)) {
				$values[$prop] = empty($stored[$prop]);
			} elseif (in_array('string', $types)) {
				$values[$prop] = ($def['format'] ?? '') === 'date-time' || ($def['format'] ?? '') === 'date' ? '2031-02-03T04:05:06' : 'attack';
			} elseif (in_array('integer', $types) || in_array('number', $types)) {
				$values[$prop] = ((int) ($stored[$prop] ?? 0)) + 1;
			} else {
				$values[$prop] = null;
			}
		}
		// Also when the schema says they can't be written
		foreach (['aclId', 'createdBy', 'filesFolderId'] as $prop) {
			if (property_exists($item, $prop)) {
				$values[$prop] = match ($prop) {
					'createdBy' => $otherId,
					'aclId' => isset(self::$ownItems['AddressBook']) ? self::$ownItems['AddressBook']->findAclId() : 1,
					default => 1
				};
			}
		}
		// The container of the other user
		if (isset(static::recipes()[$name]['container'])) {
			[$prop, $container] = static::recipes()[$name]['container'];
			if (isset(self::$ownItems[$container])) {
				$values[$prop] = self::$ownItems[$container]->id();
			}
		}
		return $values;
	}

	/**
	 * Fail on problems that aren't intended, and on intended ones that don't occur anymore
	 */
	private function assertProblems(string $name, string $test, array $problems): void
	{
		$prefix = "$name: $test: ";
		$found = array_map(fn($problem) => $prefix . $problem, array_values(array_unique($problems)));
		$intended = array_values(array_filter(array_keys(static::intended()), fn($line) => str_starts_with($line, $prefix)));
		sort($found);
		sort($intended);
		$this->assertSame($intended, $found);
	}

	private function requireItem(string $name): void
	{
		if (!isset(self::$items[$name])) {
			$this->fail("The recipe of $name doesn't work: " . (self::$failed[$name] ?? 'unknown'));
		}
	}

	public function testEveryEntityHasARecipe(): void
	{
		$missing = [];
		foreach (EntityType::findAll() as $type) {
			if (!is_a($type->getClassName(), Entity::class, true) || !static::covers($type) || isset(static::recipes()[$type->getName()])) {
				continue;
			}
			try {
				if (class_exists(Router::entityControllerClass($type))) {
					$missing[] = $type->getName();
				}
			} catch (Throwable) {
				// No controller, so not in the API
			}
		}
		$this->assertSame([], $missing, "Add a recipe for these entities, so they are tested");
	}

	/**
	 * The same calls work for a user who has permission. Otherwise every check below would pass because of an error.
	 */
	#[DataProvider('entityNames')]
	public function testCallsWorkWithPermission(string $name): void
	{
		$this->requireItem($name);
		$own = self::$ownItems[$name] ?? null;
		if (!$own) {
			$this->assertNotNull(self::snapshot($name));
			return;
		}
		$response = self::call($name, 'get', ['ids' => [$own->id()]]);
		$this->assertSame([(string) $own->id()], array_map('strval', array_column($response['list'] ?? [], 'id')), "The user can't read their own item: " . json_encode($response));

		// And a change is saved. A user can't change their own name, and an import mapping only changes with an import
		foreach (['name', 'title', 'label', 'text', 'content', 'subject', 'description'] as $prop) {
			if (!in_array($name, ['User', 'ImportMapping']) && in_array($prop, get_class($own)::getMapping()->getColumnNames()) && property_exists($own, $prop)) {
				$value = 'Changed ' . $name;
				$response = self::call($name, 'set', ['update' => [$own->id() => [$prop => $value]]]);
				$this->assertArrayHasKey($own->id(), $response['updated'] ?? [], json_encode($response));
				break;
			}
		}
	}

	/**
	 * Without permission an item can't be found or read
	 */
	#[DataProvider('entityNames')]
	public function testReadWithoutPermission(string $name): void
	{
		$this->requireItem($name);
		$id = self::$items[$name]->id();
		$ids = fn(array $list) => array_map('strval', $list);

		$problems = [];
		if (in_array((string) $id, $ids(array_column(self::call($name, 'get', ['ids' => [$id]])['list'] ?? [], 'id')), true)) {
			$problems[] = 'get by id';
		}
		if (in_array((string) $id, $ids(array_column(self::call($name, 'get', [])['list'] ?? [], 'id')), true)) {
			$problems[] = 'get all';
		}
		if (in_array((string) $id, $ids(self::call($name, 'query', ['limit' => 1000])['ids'] ?? []), true)) {
			$problems[] = 'query';
		}

		if (isset(static::recipes()[$name]['public'])) {
			$problems = [];
		}
		$this->assertProblems($name, 'read', $problems);
	}

	/**
	 * Without permission, and with only read permission, nothing can be changed. Not even by a setter.
	 */
	#[DataProvider('entityNames')]
	public function testChangeWithoutWritePermission(string $name): void
	{
		$this->requireItem($name);
		$problems = [];
		foreach (['none' => 0, 'read' => Acl::LEVEL_READ] as $label => $level) {
			if ($level && !self::share($name, $level)) {
				continue;
			}
			try {
				$before = self::snapshot($name);
				$id = self::$items[$name]->id();
				foreach (self::attackValues($name) as $prop => $value) {
					self::call($name, 'set', ['update' => [$id => [$prop => $value]]]);
					$after = self::snapshot($name);
					$changed = self::changedProps($before, $after);
					if ($changed) {
						$problems[] = "$label: $prop changed " . implode(', ', $changed);
						if (!isset($after)) {
							break 2;
						}
						$before = $after;
					}
				}
			} finally {
				self::share($name, 0);
			}
		}
		$this->assertProblems($name, 'change', $problems);
	}

	/**
	 * With write permission a user can change an item, but not take it over
	 */
	#[DataProvider('entityNames')]
	public function testTakeOverWithWritePermission(string $name): void
	{
		$this->requireItem($name);
		if (!self::share($name, Acl::LEVEL_WRITE)) {
			$this->expectNotToPerformAssertions();
			return;
		}
		$problems = [];
		try {
			$id = self::$items[$name]->id();
			foreach (array_intersect_key(self::attackValues($name), array_flip(self::OWNERSHIP)) as $prop => $value) {
				$before = self::snapshot($name);
				self::call($name, 'set', ['update' => [$id => [$prop => $value]]]);
				$changed = array_intersect(self::changedProps($before, self::snapshot($name)), [...self::OWNERSHIP, '(deleted)']);
				if ($changed) {
					$problems[] = "$prop changed " . implode(', ', $changed);
				}
			}
		} finally {
			self::share($name, 0);
		}
		$this->assertProblems($name, 'take over', $problems);
	}

	/**
	 * Items can't be created in, or moved to, a container the user can't write in
	 */
	#[DataProvider('entityNames')]
	public function testCreateInContainerWithoutWritePermission(string $name): void
	{
		$this->requireItem($name);
		$recipe = static::recipes()[$name];
		if (!isset($recipe['container']) || !isset(self::$ownItems[$name])) {
			$this->expectNotToPerformAssertions();
			return;
		}
		[$prop, $container] = $recipe['container'];
		$own = self::$ownItems[$name];
		$target = self::$items[$container]->id();

		$problems = [];
		foreach (['none' => 0, 'read' => Acl::LEVEL_READ] as $label => $level) {
			if ($level && !self::share($name, $level)) {
				continue;
			}
			try {
				self::actAs(User::ID_SUPER_ADMIN);
				$props = array_intersect_key(json_decode(json_encode($own->toArray()), true), self::attackValues($name));
				unset($props['id'], $props['acl'], $props['uid'], $props['uri'], $props['filesFolderId'], $props['aclId'], $props['createdBy']);
				$response = self::call($name, 'set', ['create' => ['new' => [$prop => $target] + $props]]);
				if (array_key_exists('new', $response['created'] ?? [])) {
					$problems[] = "$label: created";
				}
				self::call($name, 'set', ['update' => [$own->id() => [$prop => $target]]]);
				self::actAs(User::ID_SUPER_ADMIN);
				if ((string) ($own::findById($own->id())?->$prop) === (string) $target) {
					$problems[] = "$label: moved";
				}
			} finally {
				self::share($name, 0);
			}
		}
		$this->assertProblems($name, 'container', $problems);
	}

	/**
	 * Without delete permission an item stays
	 */
	#[DataProvider('entityNames')]
	public function testDeleteWithoutPermission(string $name): void
	{
		$this->requireItem($name);
		$problems = [];
		foreach (['none' => 0, 'read' => Acl::LEVEL_READ, 'write' => Acl::LEVEL_WRITE] as $label => $level) {
			if ($level && !self::share($name, $level)) {
				continue;
			}
			try {
				self::call($name, 'set', ['destroy' => [self::$items[$name]->id()]]);
				if (self::snapshot($name) === null) {
					$problems[] = $label;
					break;
				}
			} finally {
				self::share($name, 0);
			}
		}
		$this->assertProblems($name, 'delete', $problems);
	}
}
