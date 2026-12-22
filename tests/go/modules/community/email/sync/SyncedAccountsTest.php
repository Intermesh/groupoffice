<?php

namespace go\modules\community\email\sync;

use go\core\model\Token;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\EmailAccount;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Only the accounts of users who use the module are synced
 */
class SyncedAccountsTest extends TestCase
{
	use AccountFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		try {
			self::setUpUsers();
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
	}

	protected function tearDown(): void
	{
		foreach (array_keys(self::$users) as $role) {
			self::chooseClient($role, 'legacy');
		}
		go()->getDbConnection()->delete('email_user_settings', ['userId' => User::ID_SUPER_ADMIN])->execute();
		$this->setLegacyEnabled(true);
		$this->tearDownAccount();
	}

	private function setLegacyEnabled(bool $enabled): void
	{
		go()->getDbConnection()->update('core_module', ['enabled' => $enabled], ['name' => 'email', 'package' => null])->execute();
		go()->getCache()->delete('module-legacy/email');
	}

	private function isSynced(bool $online = false): bool
	{
		return in_array($this->account->id, SyncedAccounts::ids($online)->all());
	}

	public function testNobodyChose(): void
	{
		$this->assertFalse($this->isSynced());
		foreach (['owner', 'reader', 'admin'] as $role) {
			$this->actAs($role);
			$this->assertFalse(SyncedAccounts::mayRequest((int) $this->account->id), $role);
			$this->assertFalse(AccountSync::isWanted($this->account, 0), $role);
		}
	}

	public function testOwnerChose(): void
	{
		self::chooseClient('owner', 'email');
		$this->assertTrue($this->isSynced());
		$this->actAs('owner');
		$this->assertTrue(AccountSync::isWanted($this->account, 0));
	}

	public function testDesktopIsNoChoice(): void
	{
		self::chooseClient('owner', 'desktop');
		$this->assertFalse($this->isSynced());
	}

	public function testSharedWithAUser(): void
	{
		self::chooseClient('reader', 'email');
		$this->assertTrue($this->isSynced());
	}

	public function testUserWithoutAccess(): void
	{
		self::chooseClient('stranger', 'email');
		$this->assertFalse($this->isSynced());
	}

	public function testDisabledUser(): void
	{
		self::chooseClient('owner', 'email');
		go()->getDbConnection()->update('core_user', ['enabled' => 0], ['id' => self::$users['owner']->id])->execute();
		try {
			$this->assertFalse($this->isSynced());
		} finally {
			go()->getDbConnection()->update('core_user', ['enabled' => 1], ['id' => self::$users['owner']->id])->execute();
		}
	}

	/**
	 * An administrator can read every account, which must not start the sync of all of them. An account they open is
	 * synced on request.
	 */
	public function testAdministratorDoesntSyncAllAccounts(): void
	{
		go()->getDbConnection()->replace('email_user_settings', ['userId' => User::ID_SUPER_ADMIN, 'mailClient' => 'email'])->execute();
		go()->getDbConnection()->replace('core_acl_group', ['aclId' => $this->account->getAclId(), 'groupId' => \go\core\model\Group::ID_ADMINS, 'level' => 50])->execute();
		$this->assertFalse($this->isSynced());
		$this->actAs('admin');
		$this->assertTrue(SyncedAccounts::mayRequest((int) $this->account->id));
	}

	/**
	 * Without the old module everyone uses this one, whatever they chose before
	 */
	public function testWithoutTheOldModule(): void
	{
		$this->setLegacyEnabled(false);
		$this->assertTrue($this->isSynced());
	}

	public function testOnline(): void
	{
		self::chooseClient('owner', 'email');
		$this->assertFalse($this->isSynced(true));

		$db = go()->getDbConnection();
		$db->insert('core_client', ['deviceId' => 'test', 'platform' => 'test', 'name' => 'test', 'version' => '1', 'ip' => '127.0.0.1',
			'lastSeen' => new DateTime(), 'createdAt' => new DateTime(), 'status' => 'allowed', 'userId' => self::$users['owner']->id])->execute();
		$clientId = $db->getPDO()->lastInsertId();
		try {
			$token = new Token();
			$token->userId = self::$users['owner']->id;
			$token->clientId = $clientId;
			$token->setAuthenticated();
			$this->assertTrue($this->isSynced(true), 'the token was used now');

			// used an hour ago
			$db->update('core_auth_token', ['expiresAt' => (new DateTime('-1 hour'))->add(new \DateInterval(Token::LIFETIME))], ['clientId' => $clientId])->execute();
			$this->assertFalse($this->isSynced(true));
		} finally {
			// with its token
			$db->delete('core_client', ['id' => $clientId])->execute();
		}
	}

	/**
	 * The AI tools read the index, also for a user of the old module
	 */
	public function testPickedForAnAssistant(): void
	{
		if (!go()->getModule('community', 'mcp')) {
			$this->markTestSkipped('community/mcp is not installed');
		}
		$db = go()->getDbConnection();
		$db->insert('mcp_key', ['userId' => self::$users['owner']->id, 'name' => 'test', 'createdAt' => new DateTime(), 'expiresAt' => new DateTime('+1 day')])->execute();
		$keyId = (int) $db->getPDO()->lastInsertId();
		try {
			$this->assertFalse($this->isSynced());
			$db->insert('mcp_key_entity', ['keyId' => $keyId, 'entityTypeId' => EmailAccount::entityType()->getId(), 'entityId' => (string) $this->account->id])->execute();
			$this->assertTrue($this->isSynced());
			$db->update('mcp_key', ['expiresAt' => new DateTime('-1 day')], ['id' => $keyId])->execute();
			$this->assertFalse($this->isSynced());
		} finally {
			$db->delete('mcp_key', ['id' => $keyId])->execute();
		}
	}
}
