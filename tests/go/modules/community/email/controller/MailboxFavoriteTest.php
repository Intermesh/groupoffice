<?php

namespace go\modules\community\email\controller;

use go\modules\business\ModuleTablesTrait;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\install\CopyLegacyFavorites;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * Favourite mailboxes: a property of each user, which a reader of the account may set without the mail server, and
 * the favourites of the old emailfavorites module are copied
 *
 * The account of the fixture has a closed port, so a call that connects to the mail server fails.
 */
class MailboxFavoriteTest extends TestCase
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
		return (new Mailbox())->get(['ids' => [$id], 'properties' => ['name', 'isFavorite', 'favoriteName', 'isSubscribed']])->getArray()['list'][0];
	}

	public function testReaderFavoritesAMailboxForThemselves(): void
	{
		$this->actAs('reader');
		$state = (new Mailbox())->get(['ids' => []])->getArray()['state'];
		$result = $this->set([$this->archiveId => ['isFavorite' => true, 'favoriteName' => 'Old stuff']]);
		$this->assertArrayHasKey((string) $this->archiveId, $result['updated'] ?? [], json_encode($result));

		$mailbox = $this->mailbox($this->archiveId);
		$this->assertTrue($mailbox['isFavorite']);
		$this->assertSame('Old stuff', $mailbox['favoriteName']);
		$this->assertSame('Archive ü', $mailbox['name'], 'The mailbox itself is not renamed');

		// clients of the reader learn about it
		$changes = (new Mailbox())->changes(['sinceState' => $state])->getArray();
		$this->assertContains((string) $this->archiveId, array_map('strval', $changes['updated']));

		// it's the favourite of the reader only
		$this->actAs('user');
		$this->assertFalse($this->mailbox($this->archiveId)['isFavorite']);
		$this->assertNull($this->mailbox($this->archiveId)['favoriteName']);
	}

	/**
	 * Read permission allows the properties of the user only: a reader can't rename the mailbox along with them
	 */
	public function testReaderCanNotChangeTheMailboxWithTheFavorite(): void
	{
		$this->actAs('reader');
		$result = $this->set([$this->archiveId => ['isFavorite' => true, 'name' => 'Renamed']]);
		$error = json_decode(json_encode($result['notUpdated'][(string) $this->archiveId] ?? null), true);
		$this->assertSame('forbidden', $error['type'] ?? null, json_encode($result));

		$mailbox = $this->mailbox($this->archiveId);
		$this->assertFalse($mailbox['isFavorite'], 'Nothing is stored');
		$this->assertSame('Archive ü', $mailbox['name']);
	}

	/**
	 * A subscription is on the mail server, for everyone who uses the account: a reader can't change it
	 */
	public function testReaderCanNotSubscribe(): void
	{
		$this->actAs('reader');
		$subscribed = $this->mailbox($this->archiveId)['isSubscribed'];
		$result = $this->set([$this->archiveId => ['isSubscribed' => !$subscribed]]);
		$error = json_decode(json_encode($result['notUpdated'][(string) $this->archiveId] ?? null), true);
		$this->assertSame('forbidden', $error['type'] ?? null, json_encode($result));
		$this->assertSame($subscribed, $this->mailbox($this->archiveId)['isSubscribed']);
	}

	/**
	 * With other changes the mail server goes first: when it fails, the favourite isn't saved either
	 */
	public function testNothingIsSavedWhenTheMailServerFails(): void
	{
		$this->actAs('user');
		$result = $this->set([$this->archiveId => ['isFavorite' => true, 'name' => 'Renamed']]);
		$this->assertArrayHasKey((string) $this->archiveId, $result['notUpdated'] ?? [], json_encode($result));

		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('email_mailbox_user')
			->where('mailboxId', '=', $this->archiveId)->single());
		$this->assertSame('Archive ü', $this->mailbox($this->archiveId)['name']);
	}

	public function testStrangerCanNotFavoriteTheMailbox(): void
	{
		$this->actAs('stranger');
		$result = $this->set([$this->archiveId => ['isFavorite' => true]]);
		$this->assertArrayHasKey((string) $this->archiveId, $result['notUpdated'] ?? []);
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('email_mailbox_user')
			->where('mailboxId', '=', $this->archiveId)->single());
	}

	public function testFavoriteNameIsLimited(): void
	{
		$this->actAs('reader');
		$result = $this->set([$this->archiveId => ['isFavorite' => true, 'favoriteName' => str_repeat('x', 256)]]);
		$this->assertArrayHasKey((string) $this->archiveId, $result['notUpdated'] ?? [], json_encode($result));
		$this->assertFalse($this->mailbox($this->archiveId)['isFavorite']);
	}

	/**
	 * The favourites of the emailfavorites module, by account and the name on the server, of each user
	 */
	public function testLegacyFavoritesAreCopied(): void
	{
		self::installModuleTables('community', 'emailfavorites', go()->getEnvironment()->getInstallPath() . '/go/modules/community/emailfavorites/install/install.sql');
		$db = go()->getDbConnection();
		$long = str_repeat('ä', 200);
		foreach ([
			['reader', 'Archive ü', $long],
			['user', 'INBOX', 'Mine'],
			// another account and a mailbox that isn't there
			['reader', 'Missing', 'Gone'],
		] as [$role, $mailbox, $name]) {
			$db->insert('em_folders_favorites', [
				'userId' => self::$users[$role]->id, 'account_id' => $this->account->id, 'mailbox' => $mailbox, 'name' => $name,
			])->execute();
		}
		$db->insert('em_folders_favorites', [
			'userId' => self::$users['reader']->id, 'account_id' => $this->account->id + 1000, 'mailbox' => 'INBOX', 'name' => 'Other account',
		])->execute();

		try {
			$this->assertSame(2, CopyLegacyFavorites::run());
			// again, or for one mailbox that the sync added: nothing changes
			$this->assertSame(0, CopyLegacyFavorites::run($this->archiveId));

			$this->actAs('reader');
			$this->assertSame(['isFavorite' => true, 'favoriteName' => $long], array_intersect_key($this->mailbox($this->archiveId), ['isFavorite' => 1, 'favoriteName' => 1]));
			$this->assertFalse($this->mailbox($this->inboxId)['isFavorite'], 'The favourite of another user');

			$this->actAs('user');
			$this->assertSame('Mine', $this->mailbox($this->inboxId)['favoriteName']);
		} finally {
			$db->exec('DELETE FROM em_folders_favorites');
		}
	}

	public function testNothingIsCopiedWithoutTheModule(): void
	{
		if (CopyLegacyFavorites::isAvailable()) {
			$this->markTestSkipped('The emailfavorites module is installed');
		}
		$this->assertSame(0, CopyLegacyFavorites::run());
	}
}
