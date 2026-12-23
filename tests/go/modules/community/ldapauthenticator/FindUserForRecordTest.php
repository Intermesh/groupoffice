<?php

namespace go\modules\community\ldapauthenticator;

use Exception;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

/**
 * The LDAP sync and login find the user of an LDAP account by username or e-mail address. The database ignores accents,
 * but a user that only looks like the LDAP account may not be taken over.
 */
class FindUserForRecordTest extends TestCase
{
	private static User $user;
	private static string $domain;

	public static function setUpBeforeClass(): void
	{
		if (!go()->getModule('community', 'ldapauthenticator')) {
			self::assertNotFalse(Module::get()->install(), 'Could not install ldapauthenticator module');
		}

		self::$domain = uniqid('ldapfind') . '.example.com';

		$user = new User();
		$user->username = 'kiosk1@' . self::$domain;
		$user->displayName = 'Kiosk 1';
		$user->email = 'kiosk@' . self::$domain;
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		self::$user = $user;
	}

	public static function tearDownAfterClass(): void
	{
		User::delete(['id' => self::$user->id]);
	}

	public function testFindsUserByUsername(): void
	{
		$this->assertSame(self::$user->id, Module::findUserForRecord('Kiosk1@' . self::$domain, 'other@' . self::$domain)->id);
		$this->assertSame(self::$user->id, Module::findUserForRecord('kiosk1@' . self::$domain, null)->id);
	}

	public function testFindsUserByEmail(): void
	{
		$this->assertSame(self::$user->id, Module::findUserForRecord('kiosk2@' . self::$domain, 'Kiosk@' . self::$domain)->id);
	}

	public function testReturnsNullForNewUser(): void
	{
		$this->assertNull(Module::findUserForRecord('kiosk2@' . self::$domain, 'other@' . self::$domain));
	}

	public function testRefusesUserWithLookAlikeEmail(): void
	{
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('only differs in accents');
		Module::findUserForRecord('kiosk2@' . self::$domain, 'kiösk@' . self::$domain);
	}

	public function testRefusesUserWithLookAlikeUsername(): void
	{
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('only differs in accents');
		Module::findUserForRecord('kiösk1@' . self::$domain, 'other@' . self::$domain);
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
