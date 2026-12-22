<?php

namespace go\modules\community\email\install;

use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\EmailAccount;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * An upgrade that installs the module keeps the order of the accounts of the old e-mail module
 */
class CopyLegacyAccountOrderTest extends TestCase
{
	use AccountFixtureTrait;

	private ?EmailAccount $second = null;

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
		$this->second = new EmailAccount();
		$this->second->setValues(['userId' => self::$users['owner']->id, 'host' => '127.0.0.1', 'port' => 1, 'username' => 'second']);
		$this->assertTrue($this->second->save(), $this->second->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		go()->getDbConnection()->delete('em_accounts_sort', ['account_id' => [$this->account->id, $this->second->id]])->execute();
		$this->actAs('admin');
		EmailAccount::delete(['id' => $this->second->id]);
		$this->tearDownAccount();
	}

	private function order(string $role): array
	{
		return go()->getDbConnection()->selectSingleValue('emailAccountId')->from('email_account_user')
			->where(['userId' => self::$users[$role]->id])
			->andWhere('sortOrder', 'IS NOT', null)
			->orderBy(['sortOrder' => 'ASC'])->all();
	}

	public function testOrderIsCopied(): void
	{
		$db = go()->getDbConnection();
		$ownerId = self::$users['owner']->id;
		$readerId = self::$users['reader']->id;
		// the highest number is on top in the old module
		foreach ([[$this->account->id, $ownerId, 1], [$this->second->id, $ownerId, 2], [$this->account->id, $readerId, 2], [$this->second->id, $readerId, 1]] as [$accountId, $userId, $order]) {
			$db->insert('em_accounts_sort', ['account_id' => $accountId, 'user_id' => $userId, 'order' => $order])->execute();
		}
		// the reader sorted the accounts in this module already
		$db->replace('email_account_user', ['emailAccountId' => $this->account->id, 'userId' => $readerId, 'sortOrder' => 7])->execute();

		CopyLegacyAccountOrder::run();
		CopyLegacyAccountOrder::run();

		$this->assertEquals([$this->second->id, $this->account->id], $this->order('owner'));
		$this->assertEquals(7, $db->selectSingleValue('sortOrder')->from('email_account_user')
			->where(['userId' => $readerId, 'emailAccountId' => $this->account->id])->single());
	}
}
