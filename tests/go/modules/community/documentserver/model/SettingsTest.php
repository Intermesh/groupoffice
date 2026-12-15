<?php
namespace go\modules\community\documentserver\model;

use go\core\auth\TemporaryState;
use go\core\exception\UserMessage;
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
	private static bool $installed = false;

	public static function setUpBeforeClass(): void
	{
		if (!go()->getModule('community', 'documentserver')) {
			$state = go()->getAuthState();
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			try {
				self::assertNotFalse(\go\modules\community\documentserver\Module::get()->install(), 'Could not install documentserver module');
				self::$installed = true;
			} finally {
				go()->setAuthState($state);
			}
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$installed) {
			$state = go()->getAuthState();
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			\go\modules\community\documentserver\Module::get()->uninstall();
			go()->setAuthState($state);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->secret = Settings::get()->documentServerSecret;
		$settings = Settings::get();
		$settings->documentServerSecret = 'jwtSecretForTestThatIsLongEnough123';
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
		$this->assertStringNotContainsString('jwtSecretForTestThatIsLongEnough123', json_encode($settings));
	}

	public function testSecretCanBeUsedOnTheServer()
	{
		Settings::flushCache();
		go()->getCache()->delete(Settings::class);
		$this->assertSame('jwtSecretForTestThatIsLongEnough123', Settings::get()->documentServerSecret);
	}

	public function testShortSecretIsRefused()
	{
		$settings = Settings::get();
		$settings->documentServerSecret = str_repeat('a', Settings::MIN_SECRET_LENGTH - 1);

		try {
			$settings->save();
			$this->fail('A secret shorter than ' . Settings::MIN_SECRET_LENGTH . ' bytes was saved');
		} catch (UserMessage $e) {
			$this->assertStringContainsString((string) Settings::MIN_SECRET_LENGTH, $e->getMessage());
		}

		Settings::flushCache();
		go()->getCache()->delete(Settings::class);
		$this->assertSame('jwtSecretForTestThatIsLongEnough123', Settings::get()->documentServerSecret, 'The short secret was stored');
	}

	public function testSecretOfMinimumLengthAndEmptySecretAreAccepted()
	{
		$settings = Settings::get();
		$secret = str_repeat('a', Settings::MIN_SECRET_LENGTH);
		$settings->documentServerSecret = $secret;
		$this->assertTrue($settings->save());
		$this->assertSame($secret, $settings->jwtSecret());

		// An empty secret turns JWT off
		$settings->documentServerSecret = '';
		$this->assertTrue($settings->save());
	}

	public function testShortSecretIsRefusedWhenUsed()
	{
		// Like a short secret in the configuration file, which isn't saved through the settings
		$settings = Settings::get();
		$settings->documentServerSecret = 's3cr3t';

		$this->expectException(UserMessage::class);
		$settings->jwtSecret();
	}
}
