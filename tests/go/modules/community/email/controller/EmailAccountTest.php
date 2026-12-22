<?php

namespace go\modules\community\email\controller;

use go\core\validate\ErrorCode;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\EmailAccount as EmailAccountModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * The JMAP methods of e-mail accounts enforce the ACL of the account. Read permission only allows reading, write
 * permission allows changing the settings, but only users with the "Change accounts" right may create accounts and
 * change the server settings. The passwords are never returned.
 */
class EmailAccountTest extends TestCase
{
	use AccountFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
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
		$this->tearDownAccount();
	}

	public function testUserWithoutAccessCantGetQueryOrChange(): void
	{
		$this->actAs('stranger');
		$id = $this->account->id;

		$result = (new EmailAccount())->get(['ids' => [$id]])->getArray();
		$this->assertEmpty($result['list']);
		$this->assertContains($id, $result['notFound']);

		$result = (new EmailAccount())->query(['filter' => ['userId' => self::$users['owner']->id]])->getArray();
		$this->assertNotContains($id, $result['ids']);

		$result = (new EmailAccount())->set(['update' => [$id => ['saveSent' => false]]])->getArray();
		$this->assertSetError($result, 'notUpdated', $id, 'notFound');

		$result = (new EmailAccount())->set(['destroy' => [$id]])->getArray();
		$this->assertSetError($result, 'notDestroyed', $id, 'notFound');

		$this->assertTrue($this->storedAccount()['save_sent'] == 1);
	}

	public function testReaderCanReadButNotChange(): void
	{
		$this->actAs('reader');
		$id = $this->account->id;

		$result = (new EmailAccount())->get(['ids' => [$id]])->getArray();
		$this->assertCount(1, $result['list']);
		$this->assertSame('127.0.0.1', $result['list'][0]['host']);

		$result = (new EmailAccount())->query(['filter' => ['userId' => self::$users['owner']->id]])->getArray();
		$this->assertContains($id, $result['ids']);

		$result = (new EmailAccount())->set(['update' => [$id => ['saveSent' => false]]])->getArray();
		$this->assertSetError($result, 'notUpdated', $id, 'forbidden');

		$result = (new EmailAccount())->set(['update' => [$id => ['host' => 'evil.example.com']]])->getArray();
		$this->assertSetError($result, 'notUpdated', $id, 'forbidden');

		$result = (new EmailAccount())->set(['destroy' => [$id]])->getArray();
		$this->assertSetError($result, 'notDestroyed', $id, 'forbidden');

		$stored = $this->storedAccount();
		$this->assertEquals(1, $stored['save_sent']);
		$this->assertSame('127.0.0.1', $stored['host']);
	}

	public function testWriterMayChangeSettingsButNotServerSettings(): void
	{
		$this->actAs('writer');
		$id = $this->account->id;

		$result = (new EmailAccount())->set(['update' => [$id => ['saveSent' => false, 'sentMailbox' => 'Sent items']]])->getArray();
		$this->assertArrayHasKey($id, $result['updated'] ?? [], var_export($result['notUpdated'] ?? null, true));
		$this->assertStringNotContainsString('secret', json_encode($result), "the response of an update has no passwords");
		$stored = $this->storedAccount();
		$this->assertEquals(0, $stored['save_sent']);
		$this->assertSame('Sent items', $stored['sent']);

		foreach (['host' => 'evil.example.com', 'port' => 25, 'username' => 'someone', 'password' => 'guess', 'smtpHost' => 'evil.example.com', 'smtpPassword' => 'guess', 'userId' => self::$users['writer']->id] as $property => $value) {
			$result = (new EmailAccount())->set(['update' => [$id => [$property => $value]]])->getArray();
			$this->assertArrayHasKey($id, $result['notUpdated'] ?? [], $property . ' was changed');
			$this->assertSame(ErrorCode::FORBIDDEN, $result['notUpdated'][$id]->validationErrors[$property]['code'] ?? null, $property);
		}

		$stored = $this->storedAccount();
		$this->assertSame('127.0.0.1', $stored['host']);
		$this->assertSame('owner', $stored['username']);
		$this->assertSame('imap-secret', \go\core\util\Crypt::decrypt($stored['password']));
		$this->assertEquals(self::$users['owner']->id, $stored['user_id']);
	}

	/**
	 * A writer chooses the template of the account: one they may read, none, or the default of the user
	 */
	public function testTheTemplateOfTheAccount(): void
	{
		$own = $this->template('writer');
		$private = $this->template('owner');
		$id = $this->account->id;
		try {
			$this->actAs('writer');
			$result = (new EmailAccount())->set(['update' => [$id => ['template' => ['templateId' => $private->id]]]])->getArray();
			$this->assertSame(ErrorCode::NOT_FOUND, $result['notUpdated'][$id]->validationErrors['template']['code'] ?? null, var_export($result, true));

			$result = (new EmailAccount())->set(['update' => [$id => ['template' => ['templateId' => $own->id]]]])->getArray();
			$this->assertArrayHasKey($id, $result['updated'] ?? [], var_export($result['notUpdated'] ?? null, true));
			$this->assertEquals(['templateId' => $own->id], (new EmailAccount())->get(['ids' => [$id], 'properties' => ['template']])->getArray()['list'][0]['template']);
			$this->assertEquals($own->id, \go\modules\community\email\template\Templates::default((int) $id)?->id);

			(new EmailAccount())->set(['update' => [$id => ['template' => ['templateId' => null]]]]);
			$this->assertSame([null], $this->accountTemplateRows(), "no template");

			$this->actAs('reader');
			$result = (new EmailAccount())->set(['update' => [$id => ['template' => null]]])->getArray();
			$this->assertSetError($result, 'notUpdated', $id, 'forbidden');
			$this->assertSame([null], $this->accountTemplateRows());

			$this->actAs('writer');
			(new EmailAccount())->set(['update' => [$id => ['template' => null]]]);
			$this->assertSame([], $this->accountTemplateRows(), "the default of the user");
		} finally {
			$this->actAs('admin');
			\go\core\model\EmailTemplate::delete(['id' => [$own->id, $private->id]]);
		}
	}

	private function template(string $role): \go\core\model\EmailTemplate
	{
		$this->actAs($role);
		$template = new \go\core\model\EmailTemplate();
		$template->setModule(['package' => 'community', 'name' => 'email']);
		$template->name = "EmailAccountTest " . $role;
		$this->assertTrue($template->save(), $template->getValidationErrorsAsString());
		return $template;
	}

	private function accountTemplateRows(): array
	{
		return (new \go\core\db\Query())->selectSingleValue('templateId')->from('email_account_template')
			->where('accountId', '=', $this->account->id)->all();
	}

	public function testOwnerWithoutChangeAccountsMayNotChangeServerSettings(): void
	{
		$this->actAs('owner');
		$id = $this->account->id;

		$result = (new EmailAccount())->set(['update' => [$id => ['host' => 'evil.example.com']]])->getArray();
		$this->assertSetError($result, 'notUpdated', $id, 'invalidProperties');
		$this->assertSame('127.0.0.1', $this->storedAccount()['host']);
	}

	public function testUserWithChangeAccountsMayChangeServerSettings(): void
	{
		$this->actAs('changer');
		$id = $this->account->id;

		$result = (new EmailAccount())->set(['update' => [$id => ['host' => 'imap.example.com', 'imapEncryption' => 'ssl', 'port' => 993, 'password' => 'new-secret']]])->getArray();
		$this->assertArrayHasKey($id, $result['updated'] ?? [], var_export($result['notUpdated'] ?? null, true));

		$stored = $this->storedAccount();
		$this->assertSame('imap.example.com', $stored['host']);
		$this->assertSame('ssl', $stored['imap_encryption']);
		$this->assertSame('new-secret', \go\core\util\Crypt::decrypt($stored['password']));
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function createProvider(): array
	{
		return [
			'owner without the right' => ['owner', false],
			'writer without the right' => ['writer', false],
			'user with "Change accounts"' => ['changer', true],
			'administrator' => ['admin', true],
		];
	}

	#[DataProvider('createProvider')]
	public function testOnlyUsersWithChangeAccountsMayCreate(string $role, bool $allowed): void
	{
		$this->actAs($role);

		$result = (new EmailAccount())->set(['create' => ['new' => [
			'host' => 'imap.example.com',
			'username' => 'new',
			'password' => 'secret'
		]]])->getArray();

		if (!$allowed) {
			$this->assertSetError($result, 'notCreated', 'new', 'forbidden');
			return;
		}

		$this->assertArrayHasKey('new', $result['created'] ?? [], var_export($result['notCreated'] ?? null, true));
		$id = $result['created']['new']['id'];
		try {
			$account = EmailAccountModel::findById($id);
			$this->assertEquals($role === 'admin' ? 1 : self::$users[$role]->id, $account->getUserId(), 'a new account belongs to the current user');

			// the user of a new account manages it
			$this->actAs($role);
			$this->assertSame(\go\core\model\Acl::LEVEL_MANAGE, EmailAccountModel::findById($id)->getPermissionLevel());
		} finally {
			$this->actAs('admin');
			EmailAccountModel::delete(['id' => $id]);
		}
	}

	public function testPasswordsAreNeverReturned(): void
	{
		foreach (['owner', 'reader', 'admin'] as $role) {
			$this->actAs($role);
			$result = (new EmailAccount())->get(['ids' => [$this->account->id]])->getArray();
			$this->assertCount(1, $result['list'], $role);
			$account = $result['list'][0];
			$this->assertSame('owner', $account['username']);
			foreach (['password', 'smtpPassword', 'smtp_password', 'oauth2_account'] as $property) {
				$this->assertArrayNotHasKey($property, $account, $role . ' got ' . $property);
			}
			$json = json_encode($result);
			$this->assertStringNotContainsString('imap-secret', $json);
			$this->assertStringNotContainsString('smtp-secret', $json);
			$this->assertStringNotContainsString('GOCRYPT', $json);

			// also not when they're asked for
			foreach (['password', 'smtpPassword', 'imapConnectionSettings'] as $property) {
				try {
					(new EmailAccount())->get(['ids' => [$this->account->id], 'properties' => [$property]]);
					$this->fail('The property could be asked for: ' . $property);
				} catch (\go\core\jmap\exception\InvalidArguments $e) {
					$this->assertStringContainsString($property, $e->getMessage());
				}
			}
		}

		// stored encrypted
		$stored = $this->storedAccount();
		$this->assertStringStartsWith('{GOCRYPT2}', $stored['password']);
		$this->assertStringStartsWith('{GOCRYPT2}', $stored['smtp_password']);
	}

	public function testFindAndSetNeedsChangeAccounts(): void
	{
		$this->actAs('writer');
		$result = (new EmailAccount())->findAndSet(['username' => 'owner', 'password' => 'reset'])->getArray();
		$this->assertArrayHasKey($this->account->id, $result['notUpdated'] ?? [], 'the password was changed without the right');
		$this->assertSame('imap-secret', \go\core\util\Crypt::decrypt($this->storedAccount()['password']));

		// a user without access doesn't find it
		$this->actAs('stranger');
		try {
			(new EmailAccount())->findAndSet(['username' => 'owner', 'password' => 'reset']);
			$this->fail('The stranger found the account');
		} catch (\go\core\exception\NotFound $e) {
			$this->assertTrue(true);
		}

		$this->actAs('changer');
		$result = (new EmailAccount())->findAndSet(['username' => 'owner', 'password' => 'reset', 'smtp_username' => 'smtp-user', 'smtp_password' => 'smtp-reset', 'host' => 'evil.example.com'])->getArray();
		$this->assertArrayHasKey($this->account->id, $result['updated'] ?? [], var_export($result['notUpdated'] ?? null, true));

		$stored = $this->storedAccount();
		$this->assertSame('reset', \go\core\util\Crypt::decrypt($stored['password']));
		$this->assertSame('smtp-user', $stored['smtp_username']);
		$this->assertSame('smtp-reset', \go\core\util\Crypt::decrypt($stored['smtp_password']));
		$this->assertEquals(1, $stored['force_smtp_login']);
		$this->assertSame('127.0.0.1', $stored['host'], 'only the passwords and SMTP user name may be set');
	}

	/**
	 * The account has its ACL in the column acl_id instead of aclId
	 */
	public function testChangesReportsLostAccess(): void
	{
		$this->actAs('reader');
		$state = (new EmailAccount())->get(['ids' => []])->getArray()['state'];

		$this->revokeAccess('reader');

		$this->actAs('reader');
		$result = (new EmailAccount())->changes(['sinceState' => $state])->getArray();
		$this->assertContains($this->account->id, $result['removed']);
		$this->assertEmpty($result['changed']);
	}

	public function testChangesAfterDestroy(): void
	{
		$this->actAs('owner');
		$state = (new EmailAccount())->get(['ids' => []])->getArray()['state'];

		$result = (new EmailAccount())->set(['destroy' => [$this->account->id]])->getArray();
		$this->assertContains($this->account->id, $result['destroyed'] ?? [], var_export($result['notDestroyed'] ?? null, true));

		$result = (new EmailAccount())->changes(['sinceState' => $state])->getArray();
		$this->assertContains($this->account->id, $result['removed']);
		$this->assertEmpty($this->storedIdentitiesOfAccount(), 'the identities are deleted with the account');
	}

	/**
	 * Detecting the settings of an address connects to servers, so it needs the right that creating accounts needs
	 */
	public function testDetectNeedsChangeAccounts(): void
	{
		$this->actAs('owner');
		try {
			(new EmailAccount())->detect(['email' => 'someone@example.com']);
			$this->fail('A user without the "Change accounts" right detected settings');
		} catch (\go\core\exception\Forbidden) {
		}

		// the right passes the guard; an invalid address stops before anything connects
		$this->actAs('changer');
		$this->expectException(\go\core\jmap\exception\InvalidArguments::class);
		(new EmailAccount())->detect(['email' => 'not an address']);
	}

	/**
	 * Verifying connects to servers, so it needs the "Change accounts" right
	 */
	public function testVerifyNeedsChangeAccounts(): void
	{
		$params = ['id' => $this->account->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'owner', 'smtpHost' => '127.0.0.1', 'smtpPort' => 1];

		$this->actAs('owner');
		try {
			(new EmailAccount())->verify($params);
			$this->fail('A user without the "Change accounts" right verified settings');
		} catch (\go\core\exception\Forbidden) {
		}

		// the port is closed, so nothing logs in
		$this->actAs('changer');
		$result = (new EmailAccount())->verify($params)->getArray();
		$this->assertSame('failed', $result['imapLogin']);
		$this->assertSame('failed', $result['smtpLogin']);
	}

	/**
	 * The "Change accounts" right alone doesn't give the stored passwords of an account the user can't access
	 */
	public function testVerifyNeedsAccessToTheAccount(): void
	{
		// before the user reads the account: the permission levels are cached for the rest of the process
		$this->revokeAccess('changer');
		$this->actAs('changer');
		$this->expectException(\go\core\exception\NotFound::class);
		(new EmailAccount())->verify(['id' => $this->account->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'owner']);
	}

	/**
	 * A client creates an account and then its identity, which becomes the default one
	 */
	public function testFirstIdentityOfNewAccountIsDefault(): void
	{
		$this->actAs('changer');
		$result = (new EmailAccount())->set(['create' => ['new' => [
			'host' => '127.0.0.1', 'port' => 1, 'username' => 'changer', 'password' => 'secret'
		]]])->getArray();
		$this->assertArrayHasKey('new', $result['created'] ?? [], var_export($result['notCreated'] ?? null, true));
		$accountId = $result['created']['new']['id'];
		$this->assertNotFalse(go()->getDbConnection()->selectSingleValue('emailAccountId')->from('email_account_sync')->where(['emailAccountId' => $accountId])->single(),
			'a new account with a password syncs without waiting for the cron job');

		try {
			$ids = [];
			foreach (['first@example.com', 'second@example.com'] as $email) {
				$result = (new Identity())->set(['create' => ['i' => ['emailAccountId' => $accountId, 'name' => 'Changer', 'email' => $email]]])->getArray();
				$this->assertArrayHasKey('i', $result['created'] ?? [], var_export($result['notCreated'] ?? null, true));
				$ids[] = $result['created']['i']['id'];
			}
			$list = array_column((new Identity())->get(['ids' => $ids])->getArray()['list'], 'isDefault', 'email');
			$this->assertSame(['first@example.com' => true, 'second@example.com' => false], $list);
		} finally {
			$this->actAs('admin');
			EmailAccountModel::delete(['id' => $accountId]);
		}
	}

	private function storedIdentitiesOfAccount(): array
	{
		return go()->getDbConnection()->select('*')->from('em_aliases')->where(['account_id' => $this->account->id])->all();
	}

	private function storedAccount(): array
	{
		return go()->getDbConnection()->select('*')->from('em_accounts')->where(['id' => $this->account->id])->single();
	}
}
