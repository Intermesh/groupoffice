<?php

namespace go\modules\legacy\exactonline;

use go\modules\business\ModuleTablesTrait;
use go\modules\legacy\PermissionFixturesTrait;
use GO\Exactonline\Controller\ConnectionController;
use GO\Exactonline\Controller\OauthController;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../business/fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../fixtures/PermissionFixturesTrait.php';

/**
 * A connection with Exact Online holds the client secret and the tokens. Users choose a connection by its
 * description; only administrators read the rest, change connections and connect them.
 */
class ConnectionPermissionTest extends TestCase
{
	use ModuleTablesTrait;
	use PermissionFixturesTrait;

	private static \go\core\model\User $user;
	private static int $connectionId;

	public static function setUpBeforeClass(): void
	{
		$installSql = dirname(__DIR__, 5) . '/www/duurzaamgebouw/exactonline/install/install.sql';
		if (!is_file($installSql) || !class_exists(ConnectionController::class)) {
			self::markTestSkipped('The exactonline module is not available');
		}

		self::startPermissionFixtures();
		try {
			self::createTables($installSql, ['exact_connection']);
			self::$user = self::createUser('exactuser');

			go()->getDbConnection()->insert('exact_connection', [
				'description' => 'Test connection',
				'clientId' => 'test-client-id',
				'clientSecret' => 'test-client-secret',
				'productsId' => 'test-product',
				'accessToken' => 'test-access-token',
				'refreshToken' => 'test-refresh-token'
			])->execute();
			self::$connectionId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		try {
			if (isset(self::$connectionId)) {
				go()->getDbConnection()->delete('exact_connection', ['id' => self::$connectionId])->execute();
			}
			self::uninstallModuleTables();
		} finally {
			self::stopPermissionFixtures();
		}
	}

	protected function setUp(): void
	{
		self::actAs(self::$user->id);
	}

	protected function tearDown(): void
	{
		self::actAsAdmin();
	}

	public function testStoreHasNoSecretsForUsers(): void
	{
		$output = $this->callAction(new ConnectionController(), 'actionStore', [[]]);

		$this->assertStringContainsString('Test connection', $output);
		foreach (['test-client-id', 'test-client-secret', 'test-access-token', 'test-refresh-token'] as $secret) {
			$this->assertStringNotContainsString($secret, $output);
		}
	}

	public function testStoreHasAllPropertiesForAdministrators(): void
	{
		self::actAsAdmin();
		$output = $this->callAction(new ConnectionController(), 'actionStore', [[]]);

		$this->assertStringContainsString('Test connection', $output);
		$this->assertStringContainsString('test-client-secret', $output);
	}

	public function testUserCantDeleteThroughStore(): void
	{
		$this->callAction(new ConnectionController(), 'actionStore', [['delete_keys' => json_encode([self::$connectionId])]]);

		$this->assertNotEmpty(go()->getDbConnection()->selectSingleValue('id')->from('exact_connection')->where(['id' => self::$connectionId])->single());
	}

	public static function adminActions(): array
	{
		return [
			'connection/update' => [ConnectionController::class, 'actionUpdate', fn() => [self::$connectionId]],
			'connection/create' => [ConnectionController::class, 'actionCreate', fn() => []],
			'connection/submit' => [ConnectionController::class, 'actionSubmit', fn() => [['id' => self::$connectionId]]],
			'oauth/getAccessToken' => [OauthController::class, 'actionGetAccessToken', fn() => [['id' => self::$connectionId, 'reset' => 1]]],
			'oauth/callback' => [OauthController::class, 'actionCallback', fn() => []],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('adminActions')]
	public function testActionIsForAdministrators(string $controller, string $action, callable $args): void
	{
		$this->assertDenied(fn() => $this->callAction(new $controller(), $action, $args()), $action);

		// the tokens are not reset
		$this->assertSame('test-access-token', go()->getDbConnection()->selectSingleValue('accessToken')->from('exact_connection')->where(['id' => self::$connectionId])->single());
	}
}
