<?php

namespace go\modules\community\email\controller;

use go\modules\business\ModuleTablesTrait;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\install\CopyLegacyPortletFolders;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * The mailboxes of the start page portlet: a property of each user, which a reader of the account may set without the
 * mail server, and the folders of the portlet of the old e-mail module are copied
 *
 * The account of the fixture has a closed port, so a call that connects to the mail server fails.
 */
class MailboxStartPageTest extends TestCase
{
	use AccountFixtureTrait;
	use ModuleTablesTrait;

	private int $inboxId;

	private int $archiveId;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallModuleTables();
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
		foreach (['inboxId' => ['INBOX', 'inbox'], 'archiveId' => ['Archive ü', null]] as $property => [$name, $role]) {
			go()->getDbConnection()->insert('email_mailbox', [
				'emailAccountId' => $this->account->id,
				'name' => $name,
				'imapName' => $name,
				'role' => $role,
			])->execute();
			$this->$property = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		}
	}

	protected function tearDown(): void
	{
		$this->tearDownAccount();
	}

	private function set(array $update): array
	{
		return (new Mailbox())->set(['update' => $update])->getArray();
	}

	private function mailbox(int $id): array
	{
		return (new Mailbox())->get(['ids' => [$id], 'properties' => ['isFavorite', 'showOnStartPage']])->getArray()['list'][0];
	}

	/**
	 * The ids of the mailboxes of the account on the start page of the current user
	 */
	private function onStartPage(bool $value = true): array
	{
		$ids = (new Mailbox())->query(['filter' => ['emailAccountId' => $this->account->id, 'showOnStartPage' => $value]])
			->getArray()['ids'];
		$ids = array_map('intval', $ids);
		sort($ids);
		return $ids;
	}

	public function testReaderPutsAMailboxOnTheirStartPage(): void
	{
		$this->actAs('reader');
		$result = $this->set([$this->archiveId => ['showOnStartPage' => true]]);
		$this->assertArrayHasKey((string) $this->archiveId, $result['updated'] ?? [], json_encode($result));

		$this->assertTrue($this->mailbox($this->archiveId)['showOnStartPage']);
		$this->assertSame([$this->archiveId], $this->onStartPage());
		$this->assertSame([$this->inboxId], $this->onStartPage(false));

		// it's on the start page of the reader only
		$this->actAs('user');
		$this->assertFalse($this->mailbox($this->archiveId)['showOnStartPage']);
		$this->assertSame([], $this->onStartPage());

		$this->actAs('reader');
		$this->set([$this->archiveId => ['showOnStartPage' => false]]);
		$this->assertSame([], $this->onStartPage());
	}

	public function testStrangerCanNotPutTheMailboxOnTheStartPage(): void
	{
		$this->actAs('stranger');
		$result = $this->set([$this->archiveId => ['showOnStartPage' => true]]);
		$this->assertArrayHasKey((string) $this->archiveId, $result['notUpdated'] ?? []);
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('email_mailbox_user')
			->where('mailboxId', '=', $this->archiveId)->single());
	}

	/**
	 * The filter doesn't find the mailboxes of an account that the user can't read, also when they're on the start
	 * page of another user
	 */
	public function testStrangerDoesNotFindMailboxesOnTheStartPage(): void
	{
		$this->actAs('reader');
		$this->set([$this->archiveId => ['showOnStartPage' => true]]);
		$this->assertSame([$this->archiveId], $this->onStartPage());

		$this->actAs('stranger');
		$this->assertSame([], (new Mailbox())->query(['filter' => ['showOnStartPage' => true]])->getArray()['ids']);
		$this->assertSame([], (new Mailbox())->query(['filter' => ['showOnStartPage' => false]])->getArray()['ids']);
	}

	/**
	 * The folders of the portlet of the old module, by account and the name on the server, of each user. A favourite of
	 * the user keeps its record.
	 */
	public function testLegacyPortletFoldersAreCopied(): void
	{
		$legacySql = go()->getEnvironment()->getInstallPath() . '/modules/email/install/install.sql';
		if (!CopyLegacyPortletFolders::isAvailable()) {
			self::createTables($legacySql, ['em_portlet_folders']);
		}
		$db = go()->getDbConnection();
		$this->actAs('user');
		$this->set([$this->inboxId => ['isFavorite' => true]]);

		foreach ([
			['reader', $this->account->id, 'Archive ü'],
			['user', $this->account->id, 'INBOX'],
			// a mailbox that isn't there and another account
			['reader', $this->account->id, 'Missing'],
			['reader', $this->account->id + 1000, 'INBOX'],
		] as [$role, $accountId, $folder]) {
			$db->insert('em_portlet_folders', [
				'user_id' => self::$users[$role]->id, 'account_id' => $accountId, 'folder_name' => $folder, 'mtime' => 0,
			])->execute();
		}
		// a user that was deleted
		$db->insert('em_portlet_folders', ['user_id' => 999999999, 'account_id' => $this->account->id, 'folder_name' => 'INBOX', 'mtime' => 0])->execute();

		try {
			// a new record and a changed one count 1 and 2
			$this->assertSame(3, CopyLegacyPortletFolders::run());

			$this->actAs('reader');
			$this->assertSame([$this->archiveId], $this->onStartPage());

			$this->actAs('user');
			$this->assertSame([$this->inboxId], $this->onStartPage());
			$this->assertTrue($this->mailbox($this->inboxId)['isFavorite'], 'The favourite stays');
		} finally {
			$db->exec('DELETE FROM em_portlet_folders WHERE account_id IN (' . (int) $this->account->id . ', ' . ((int) $this->account->id + 1000) . ')');
		}
	}
}
