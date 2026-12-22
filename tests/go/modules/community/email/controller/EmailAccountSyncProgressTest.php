<?php

namespace go\modules\community\email\controller;

use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\sync\EmailIndex;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * EmailAccount/syncProgress: how far the first sync of the accounts is, for the accounts that the user may read
 */
class EmailAccountSyncProgressTest extends TestCase
{
	use AccountFixtureTrait;

	private int $inboxId;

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
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id,
			'name' => 'INBOX',
			'imapName' => 'INBOX',
			'role' => 'inbox',
			'totalEmails' => 10,
			'fillUid' => 8,
			'syncedAt' => new DateTime(),
		])->execute();
		$this->inboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		foreach ([9, 10] as $uid) {
			$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
			$message->internaldate = new DateTime('2026-12-01 10:00:00');
			$message->size = 100;
			$message->subject = 'Message ' . $uid;
			$message->from = new Address('alice@example.com');
			$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
			$index->addMessage($this->inboxId, $message);
		}
		$index->flush();
	}

	protected function tearDown(): void
	{
		$this->tearDownAccount();
	}

	private function progress(): ?array
	{
		$list = (new EmailAccount())->syncProgress([])['list'];
		foreach ($list as $item) {
			if ($item['id'] === (string) $this->account->id) {
				return $item;
			}
		}
		return null;
	}

	public function testReaderSeesTheProgress(): void
	{
		$this->actAs('reader');
		$this->assertSame(['id' => (string) $this->account->id, 'indexed' => 2, 'total' => 10], $this->progress());
	}

	public function testStrangerDoesntSeeTheAccount(): void
	{
		$this->actAs('stranger');
		$this->assertNull($this->progress());
	}

	public function testCompleteAccountIsLeftOut(): void
	{
		go()->getDbConnection()->update('email_mailbox', ['fillUid' => null], ['id' => $this->inboxId])->execute();
		$this->actAs('owner');
		$this->assertNull($this->progress());
	}
}
