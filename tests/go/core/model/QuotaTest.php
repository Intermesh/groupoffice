<?php

namespace go\core\model;

use go\core\auth\TemporaryState;
use go\core\jmap\Response;
use go\core\jmap\Router;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * JMAP Quota: modules provide the quotas of a user, who only sees their own, and they're read only
 */
class QuotaTest extends TestCase
{
	private static User $alice;
	private static User $bob;

	/**
	 * What the test provider gives on a refresh, by user ID. A user without an entry gets no quota.
	 *
	 * @var array<int, int> user ID => used bytes
	 */
	private static array $usage = [];

	private static string $language;

	public static function setUpBeforeClass(): void
	{
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::$alice = self::newUser();
			self::$bob = self::newUser();
		} catch (Throwable $e) {
			self::cleanUpUsers();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
		// only for this request; it only acts for the users of this test
		Quota::on(Quota::EVENT_REFRESH, static::class, 'onRefresh');
	}

	public static function tearDownAfterClass(): void
	{
		self::$usage = [];
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::cleanUpUsers();
		} finally {
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUpUsers(): void
	{
		foreach (['alice', 'bob'] as $user) {
			if (isset(self::$$user)) {
				User::delete(['id' => self::$$user->id]);
			}
		}
	}

	private static function newUser(): User
	{
		$name = uniqid('quota');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	public static function onRefresh(int $userId): void
	{
		if ($userId !== (int) self::$alice->id && $userId !== (int) self::$bob->id) {
			return;
		}
		if (!isset(self::$usage[$userId])) {
			Quota::remove($userId, 'test/quota');
			return;
		}
		Quota::put($userId, 'test/quota', [
			'name' => 'Test',
			'types' => ['FileNode', 'Email'],
			'used' => self::$usage[$userId],
			'hardLimit' => 1000,
			'warnLimit' => 900,
		]);
	}

	protected function setUp(): void
	{
		self::$usage = [(int) self::$alice->id => 100, (int) self::$bob->id => 200];
	}

	protected function tearDown(): void
	{
		self::$usage = [];
		Quota::delete(['provider' => 'test/quota']);
	}

	private function call(User $user, string $method, array $params): array
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState($user->id));
		try {
			ob_start();
			(new Router())->run([[$method, $params, 'c1']], false);
			ob_end_clean();
		} finally {
			go()->setAuthState($authState);
		}
		$responses = Response::get()->getData();
		$response = end($responses);
		return [$response[0], json_decode(json_encode($response[1]), true)];
	}

	public function testAUserGetsTheirOwnQuotas(): void
	{
		[$name, $get] = $this->call(self::$alice, 'Quota/get', ['ids' => null]);
		$this->assertSame('Quota/get', $name, json_encode($get));
		$this->assertCount(1, $get['list']);
		$quota = $get['list'][0];
		$this->assertSame(100, $quota['used']);
		$this->assertSame(1000, $quota['hardLimit']);
		$this->assertSame(900, $quota['warnLimit']);
		$this->assertNull($quota['softLimit']);
		$this->assertSame('octets', $quota['resourceType']);
		$this->assertSame('account', $quota['scope']);
		$this->assertSame(['FileNode', 'Email'], $quota['types']);
		$this->assertArrayNotHasKey('provider', $quota);
		$this->assertArrayNotHasKey('userId', $quota);
	}

	public function testAUserDoesntSeeTheQuotasOfOthers(): void
	{
		[, $bobs] = $this->call(self::$bob, 'Quota/get', ['ids' => null]);
		$bobsId = $bobs['list'][0]['id'];

		[, $get] = $this->call(self::$alice, 'Quota/get', ['ids' => [$bobsId]]);
		$this->assertSame([$bobsId], $get['notFound'], json_encode($get));

		[, $query] = $this->call(self::$alice, 'Quota/query', []);
		$this->assertNotContains($bobsId, $query['ids']);
		$this->assertCount(1, $query['ids']);

		[, $get] = $this->call(self::$alice, 'Quota/get', ['ids' => null]);
		$state = $get['state'];
		self::$usage[(int) self::$bob->id] = 300;
		$this->call(self::$bob, 'Quota/get', ['ids' => null]);
		[, $changes] = $this->call(self::$alice, 'Quota/changes', ['sinceState' => $state]);
		$this->assertNotContains($bobsId, $changes['updated'] ?? [], 'Not the changes of the quotas of others');
	}

	public function testAChangeInUsageChangesTheState(): void
	{
		[, $get] = $this->call(self::$alice, 'Quota/get', ['ids' => null]);
		$id = $get['list'][0]['id'];

		[, $again] = $this->call(self::$alice, 'Quota/get', ['ids' => null]);
		$this->assertSame($get['state'], $again['state'], 'Nothing changed, nothing saved');

		self::$usage[(int) self::$alice->id] = 150;
		[, $changes] = $this->call(self::$alice, 'Quota/changes', ['sinceState' => $get['state']]);
		$this->assertSame([$id], $changes['updated'], json_encode($changes));
		$this->assertNull($changes['updatedProperties']);

		unset(self::$usage[(int) self::$alice->id]);
		[, $changes] = $this->call(self::$alice, 'Quota/changes', ['sinceState' => $changes['newState']]);
		$this->assertSame([$id], $changes['destroyed'], 'A quota the user has no more: ' . json_encode($changes));
	}

	public function testQueryFilters(): void
	{
		$cases = [
			[['type' => 'Email'], 1],
			[['type' => 'Mail'], 0],
			[['name' => 'es'], 1],
			[['scope' => 'domain'], 0],
			[['resourceType' => 'octets'], 1],
		];
		foreach ($cases as [$filter, $count]) {
			[, $query] = $this->call(self::$alice, 'Quota/query', ['filter' => $filter, 'sort' => [['property' => 'used']]]);
			$this->assertCount($count, $query['ids'], json_encode($filter));
		}
	}

	public function testQuotasCantBeChanged(): void
	{
		[, $get] = $this->call(self::$alice, 'Quota/get', ['ids' => null]);
		$id = $get['list'][0]['id'];

		[$name] = $this->call(self::$alice, 'Quota/set', ['update' => [$id => ['hardLimit' => 1000000]]]);
		$this->assertSame('error', $name, 'There is no Quota/set');

		[$name, $error] = $this->call(self::$alice, 'Quota/queryChanges', ['sinceQueryState' => 'x']);
		$this->assertSame('error', $name);
		$this->assertSame('cannotCalculateChanges', $error['type']);

		$this->assertSame(1000, Quota::findById($id)->hardLimit);
	}

	public function testTheSessionHasTheCapability(): void
	{
		$capabilities = go()->getCapabilities(Module::findByName('core', 'core'));
		$this->assertArrayHasKey('urn:ietf:params:jmap:quota', $capabilities);
		$this->assertSame('{}', json_encode($capabilities['urn:ietf:params:jmap:quota']));
	}
}
