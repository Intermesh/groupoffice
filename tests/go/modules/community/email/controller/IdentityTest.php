<?php

namespace go\modules\community\email\controller;

use go\core\validate\ErrorCode;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\Identity as IdentityModel;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * The identities (em_aliases) follow the ACL of their e-mail account. Read permission only allows reading, changing
 * needs write permission. With the config option "email_disable_aliases" only users with the "Change accounts" right
 * may add and delete identities or change their address. The default identity can't be deleted.
 */
class IdentityTest extends TestCase
{
	use AccountFixtureTrait;

	private array $config;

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
		$this->config = go()->getConfig();
		$this->setUpAccount();
	}

	protected function tearDown(): void
	{
		go()->setConfig($this->config);
		$this->tearDownAccount();
	}

	private function disableAliases(): void
	{
		$config = go()->getConfig();
		$config['email_disable_aliases'] = true;
		go()->setConfig($config);
	}

	public function testPropertiesFollowRfc8621(): void
	{
		$this->actAs('reader');
		$result = (new Identity())->get(['ids' => [$this->identity->id]])->getArray();
		$this->assertCount(1, $result['list']);
		$identity = $result['list'][0];

		$this->assertSame('Owner', $identity['name']);
		$this->assertSame('owner@example.com', $identity['email']);
		$this->assertSame("Regards,\nOwner", $identity['textSignature']);
		$this->assertStringContainsString('Regards,<br', $identity['htmlSignature']);
		$this->assertSame((string) $this->account->id, $identity['emailAccountId']);
		$this->assertTrue($identity['isDefault']);
		$this->assertFalse($identity['mayDelete']);
		$this->assertArrayNotHasKey('accountId', $identity, 'accountId has a meaning in JMAP');
		$this->assertArrayNotHasKey('account_id', $identity);
		$this->assertArrayNotHasKey('signature', $identity);
	}

	public function testUserWithoutAccessCantGetQueryOrChange(): void
	{
		$this->actAs('stranger');
		$id = $this->identity->id;

		$result = (new Identity())->get(['ids' => [$id]])->getArray();
		$this->assertEmpty($result['list']);
		$this->assertContains($id, $result['notFound']);

		$result = (new Identity())->query(['filter' => ['emailAccountId' => $this->account->id]])->getArray();
		$this->assertEmpty($result['ids']);

		$result = (new Identity())->set(['update' => [$id => ['name' => 'Hacked']]])->getArray();
		$this->assertSetError($result, 'notUpdated', $id, 'notFound');

		$result = (new Identity())->set(['create' => ['new' => ['emailAccountId' => $this->account->id, 'email' => 'evil@example.com']]])->getArray();
		$this->assertSetError($result, 'notCreated', 'new', 'forbidden');

		$this->assertSame('Owner', $this->storedIdentity($id)['name']);
		$this->assertCount(1, $this->storedIdentities());
	}

	public function testReaderCanReadButNotChange(): void
	{
		$this->actAs('reader');
		$id = $this->identity->id;

		$result = (new Identity())->query(['filter' => ['emailAccountId' => $this->account->id]])->getArray();
		$this->assertSame([$id], $result['ids']);

		$result = (new Identity())->set(['update' => [$id => ['name' => 'Changed']]])->getArray();
		$this->assertSetError($result, 'notUpdated', $id, 'forbidden');

		$result = (new Identity())->set(['create' => ['new' => ['emailAccountId' => $this->account->id, 'email' => 'other@example.com']]])->getArray();
		$this->assertSetError($result, 'notCreated', 'new', 'forbidden');

		$this->assertSame('Owner', $this->storedIdentity($id)['name']);
		$this->assertCount(1, $this->storedIdentities());
	}

	public function testWriterMayChangeCreateAndDestroy(): void
	{
		$this->actAs('writer');

		$result = (new Identity())->set(['update' => [$this->identity->id => ['name' => 'Changed', 'textSignature' => 'Bye']]])->getArray();
		$this->assertArrayHasKey($this->identity->id, $result['updated'] ?? [], var_export($result['notUpdated'] ?? null, true));
		$stored = $this->storedIdentity($this->identity->id);
		$this->assertSame('Changed', $stored['name']);
		$this->assertSame('Bye', $stored['signature']);

		$result = (new Identity())->set(['create' => ['new' => ['emailAccountId' => $this->account->id, 'name' => 'Sales', 'email' => 'sales@example.com']]])->getArray();
		$this->assertArrayHasKey('new', $result['created'] ?? [], var_export($result['notCreated'] ?? null, true));
		$newId = $result['created']['new']['id'];
		$this->assertCount(2, $this->storedIdentities());

		$result = (new Identity())->get(['ids' => [$newId]])->getArray();
		$this->assertTrue($result['list'][0]['mayDelete']);
		$this->assertFalse($result['list'][0]['isDefault']);

		$result = (new Identity())->set(['destroy' => [$newId]])->getArray();
		$this->assertContains($newId, $result['destroyed'] ?? [], var_export($result['notDestroyed'] ?? null, true));
		$this->assertCount(1, $this->storedIdentities());
	}

	public function testDefaultIdentityCantBeDestroyed(): void
	{
		$this->actAs('owner');
		$result = (new Identity())->set(['destroy' => [$this->identity->id]])->getArray();
		$this->assertSetError($result, 'notDestroyed', $this->identity->id, 'forbidden');
		$this->assertCount(1, $this->storedIdentities());
	}

	public function testAccountCantBeChanged(): void
	{
		$this->actAs('admin');
		$result = (new Identity())->set(['update' => [$this->identity->id => ['emailAccountId' => '999999']]])->getArray();
		$this->assertArrayHasKey($this->identity->id, $result['notUpdated'] ?? []);
		$this->assertEquals($this->account->id, $this->storedIdentity($this->identity->id)['account_id']);
	}

	/**
	 * The account tells a client whether to offer adding and deleting identities
	 */
	public function testAccountMayChangeIdentities(): void
	{
		$may = function (string $role): bool {
			$this->actAs($role);
			return (new EmailAccount())->get(['ids' => [$this->account->id], 'properties' => ['mayChangeIdentities']])->getArray()['list'][0]['mayChangeIdentities'];
		};
		$this->assertTrue($may('writer'));
		$this->assertFalse($may('reader'), 'changing identities needs write permission');

		$this->disableAliases();
		$this->assertFalse($may('owner'), 'without aliases only users with the "Change accounts" right add addresses');
		$this->assertTrue($may('changer'));
	}

	public function testDisabledAliasesNeedChangeAccounts(): void
	{
		$this->disableAliases();

		// the owner manages the account, but may not add addresses
		$this->actAs('owner');
		$result = (new Identity())->set(['create' => ['new' => ['emailAccountId' => $this->account->id, 'email' => 'ceo@example.com']]])->getArray();
		$this->assertArrayHasKey('new', $result['notCreated'] ?? []);
		$this->assertSame(ErrorCode::FORBIDDEN, $result['notCreated']['new']->validationErrors['email']['code'] ?? null);

		$result = (new Identity())->set(['update' => [$this->identity->id => ['email' => 'ceo@example.com']]])->getArray();
		$this->assertArrayHasKey($this->identity->id, $result['notUpdated'] ?? []);
		$this->assertSame('owner@example.com', $this->storedIdentity($this->identity->id)['email']);

		// the name and signature may be changed
		$result = (new Identity())->set(['update' => [$this->identity->id => ['name' => 'Changed']]])->getArray();
		$this->assertArrayHasKey($this->identity->id, $result['updated'] ?? [], var_export($result['notUpdated'] ?? null, true));

		// an alias added by someone else can't be deleted either
		go()->getDbConnection()->insert('em_aliases', ['account_id' => $this->account->id, 'name' => 'Sales', 'email' => 'sales@example.com'])->execute();
		$aliasId = (string) go()->getDbConnection()->getPDO()->lastInsertId();
		$result = (new Identity())->set(['destroy' => [$aliasId]])->getArray();
		$this->assertSetError($result, 'notDestroyed', $aliasId, 'forbidden');

		$this->actAs('changer');
		$result = (new Identity())->set(['create' => ['new' => ['emailAccountId' => $this->account->id, 'email' => 'ceo@example.com']]])->getArray();
		$this->assertArrayHasKey('new', $result['created'] ?? [], var_export($result['notCreated'] ?? null, true));
		$result = (new Identity())->set(['destroy' => [$aliasId]])->getArray();
		$this->assertContains($aliasId, $result['destroyed'] ?? [], var_export($result['notDestroyed'] ?? null, true));
	}

	/**
	 * The identities get their ACL from the column acl_id of the account
	 */
	public function testChangesReportsLostAccess(): void
	{
		$this->actAs('reader');
		$state = (new Identity())->get(['ids' => []])->getArray()['state'];

		$this->revokeAccess('reader');

		$this->actAs('reader');
		$result = (new Identity())->changes(['sinceState' => $state])->getArray();
		$this->assertContains($this->identity->id, $result['removed']);
	}

	private function storedIdentity(string $id): array
	{
		return go()->getDbConnection()->select('*')->from('em_aliases')->where(['id' => $id])->single();
	}

	private function storedIdentities(): array
	{
		return go()->getDbConnection()->select('*')->from('em_aliases')->where(['account_id' => $this->account->id])->all();
	}
}
