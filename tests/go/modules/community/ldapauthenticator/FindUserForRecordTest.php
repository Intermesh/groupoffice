<?php

namespace go\modules\community\ldapauthenticator;

use Exception;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

/**
 * The LDAP sync and login find the user of an LDAP account by username or e-mail address,
 * but don't take over a user of another LDAP account with the same e-mail address #1664
 */
class FindUserForRecordTest extends TestCase
{
	private static ?User $user = null;
	private static string $domain;
	private static string $email;

	public static function setUpBeforeClass(): void
	{
		try {
			if (!go()->getModule('community', 'ldapauthenticator')) {
				self::assertNotFalse(Module::get()->install(), 'Could not install ldapauthenticator module');
			}

			self::$domain = uniqid('ldapfind') . '.example.com';
			self::$email = 'kiosk@' . self::$domain;

			$user = new User();
			$user->username = 'kiosk1@' . self::$domain;
			$user->displayName = 'Kiosk 1';
			$user->email = self::$email;
			self::assertTrue($user->save(), $user->getValidationErrorsAsString());
			self::$user = $user;
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (self::$user) {
			User::delete(['id' => self::$user->id]);
			self::$user = null;
		}
	}

	public function testFindsUserByUsernameWithoutLdapLookup(): void
	{
		$user = Module::findUserForRecord('kiosk1@' . self::$domain, 'other@' . self::$domain, 'CN=Kiosk1', function () {
			$this->fail('The LDAP account must not be looked up for a user found by username');
		});

		$this->assertSame(self::$user->id, $user->id);
	}

	public function testReturnsNullForNewUser(): void
	{
		$this->assertNull(Module::findUserForRecord('kiosk2@' . self::$domain, 'other@' . self::$domain, 'CN=Kiosk2', fn() => null));
	}

	public function testTakesOverUserWithoutLdapAccount(): void
	{
		// for example when switching to LDAP authentication or after a rename in LDAP
		$user = Module::findUserForRecord('kiosk2@' . self::$domain, self::$email, 'CN=Kiosk2', fn() => null);

		$this->assertSame(self::$user->id, $user->id);
	}

	public function testTakesOverUserOfSameLdapAccount(): void
	{
		$user = Module::findUserForRecord('kiosk2@' . self::$domain, self::$email, 'CN=Kiosk2,DC=example', fn() => 'cn=kiosk2,dc=example');

		$this->assertSame(self::$user->id, $user->id);
	}

	public function testRefusesUserWithLookAlikeEmail(): void
	{
		// The database ignores accents, so it finds kiosk@ for kiösk@
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('only differs in accents');
		Module::findUserForRecord('kiosk2@' . self::$domain, 'kiösk@' . self::$domain, 'CN=Kiosk2', fn() => null);
	}

	public function testRefusesUserOfOtherLdapAccountWithSameEmail(): void
	{
		$lookedUp = null;
		try {
			Module::findUserForRecord('kiosk2@' . self::$domain, self::$email, 'CN=Kiosk2', function (string $username) use (&$lookedUp) {
				$lookedUp = $username;
				return 'CN=Kiosk1';
			});
			$this->fail('The user of another LDAP account must not be taken over');
		} catch (Exception $e) {
			$this->assertStringContainsString(self::$email, $e->getMessage());
		}

		$this->assertSame('kiosk1@' . self::$domain, $lookedUp);
		$this->assertSame('kiosk1@' . self::$domain, User::findById(self::$user->id)->username);
	}

	public function testFindsGroupMember(): void
	{
		$this->assertSame(self::$user->id, Module::findGroupMember('Kiosk1@' . self::$domain, null)->id);
		$this->assertSame(self::$user->id, Module::findGroupMember('kiosk2@' . self::$domain, 'Kiosk@' . self::$domain)->id);
		$this->assertNull(Module::findGroupMember(null, null));
	}

	public function testLookAlikeIsNoGroupMember(): void
	{
		$this->assertNull(Module::findGroupMember('kiösk1@' . self::$domain, null));
		$this->assertNull(Module::findGroupMember('kiosk2@' . self::$domain, 'kiösk@' . self::$domain));
	}
}
