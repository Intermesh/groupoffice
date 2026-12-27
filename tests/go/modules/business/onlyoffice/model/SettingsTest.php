<?php
namespace go\modules\business\onlyoffice\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

/**
 * Secrets in module settings, like the JWT secret of the document server, are write only. They must not be sent to
 * the browser, like in the settings of Module/get, but stay usable on the server.
 */
class SettingsTest extends TestCase
{
	private $authState;
	private string $secret;
	/** @var int|null ID of the module record made by this test */
	private static ?int $moduleId = null;

	/**
	 * The settings only need the module record. Installing and uninstalling the whole module leaves the mapping of
	 * entities wrong in this version, which breaks the tests that run after this one.
	 */
	public static function setUpBeforeClass(): void
	{
		if (!go()->getModule('business', 'onlyoffice')) {
			go()->getDbConnection()->insert('core_module', ['name' => 'onlyoffice', 'package' => 'business', 'version' => 0, 'enabled' => 1])->execute();
			self::$moduleId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
			self::clearModuleCaches();
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$moduleId)) {
			go()->getDbConnection()->delete('core_setting', ['moduleId' => self::$moduleId])->execute();
			go()->getDbConnection()->delete('core_module', ['id' => self::$moduleId])->execute();
			self::$moduleId = null;
			self::clearModuleCaches();
		}
	}

	private static function clearModuleCaches(): void
	{
		go()->getCache()->delete('entity-types');
		go()->getCache()->delete('module-business/onlyoffice');
		go()->getCache()->flush(false);
		\go\core\event\Listeners::get()->clear();
		\go\core\orm\Entity::clearCache();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->secret = Settings::get()->documentServerSecret;
		$settings = Settings::get();
		$settings->documentServerSecret = 'jwtSecretForTest';
		$this->assertTrue($settings->save());
	}

	protected function tearDown(): void
	{
		$settings = Settings::get();
		$settings->documentServerSecret = $this->secret;
		$settings->save();

		go()->setAuthState($this->authState);
	}

	public function testSecretIsNotSentToTheClient()
	{
		$settings = Settings::get();
		$this->assertNull($settings->toArray()['documentServerSecret']);
		$this->assertStringNotContainsString('jwtSecretForTest', json_encode($settings));
	}

	public function testSecretCanBeUsedOnTheServer()
	{
		Settings::flushCache();
		go()->getCache()->delete(Settings::class);
		$this->assertSame('jwtSecretForTest', Settings::get()->documentServerSecret);
	}
}
