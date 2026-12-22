<?php

namespace go\modules\community\email\controller;

use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\sync\EmailIndex;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Mailbox/empty and Mailbox/markRead change all messages of a mailbox through Email/set, which checks the permission
 * of every message. The mail server of the fixture can't be reached, so a permitted change fails there: the tests
 * check which messages are chosen and who may change them.
 */
class MailboxEmptyTest extends TestCase
{
	use AccountFixtureTrait;

	private int $inboxId;

	private int $trashId;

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

		foreach (['inboxId' => ['INBOX', 'inbox'], 'trashId' => ['Trash', 'trash']] as $property => [$name, $role]) {
			go()->getDbConnection()->insert('email_mailbox', [
				'emailAccountId' => $this->account->id,
				'name' => $name,
				'imapName' => $name,
				'role' => $role,
			])->execute();
			$this->$property = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		}

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$index->addMessage($this->trashId, self::message(1, ['\\Seen']));
		$index->addMessage($this->trashId, self::message(2, []));
		$index->addMessage($this->inboxId, self::message(3, []));
		$index->flush();
	}

	protected function tearDown(): void
	{
		// a sync that a failed change asked for, for an account that is gone after the test
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		$this->tearDownAccount();
	}

	private static function message(int $uid, array $flags): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->flags = $flags;
		$message->internaldate = new DateTime('2026-12-0' . $uid . ' 10:00:00');
		$message->size = 100;
		$message->subject = 'Message ' . $uid;
		$message->messageId = $uid . '@x';
		$message->from = new Address('alice@example.com', 'Alice');
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		return $message;
	}

	public function testStrangerDoesntFindTheMailbox(): void
	{
		$this->actAs('stranger');
		$this->expectException(InvalidArguments::class);
		(new Mailbox())->empty(['mailboxId' => $this->trashId]);
	}

	public function testOnlyTheTrashAndSpamCanBeEmptied(): void
	{
		$this->actAs('owner');
		$this->expectException(InvalidArguments::class);
		(new Mailbox())->empty(['mailboxId' => $this->inboxId]);
	}

	public function testReaderMayNotEmptyOrMarkRead(): void
	{
		$this->actAs('reader');
		$this->assertSame(['destroyed' => 0, 'notDestroyed' => 2], (new Mailbox())->empty(['mailboxId' => $this->trashId])->getArray());
		$this->assertSame(['updated' => 0, 'notUpdated' => 1], (new Mailbox())->markRead(['mailboxId' => $this->trashId])->getArray());
	}

	public function testEmptyingChoosesAllMessagesOfTheMailbox(): void
	{
		$this->actAs('user');
		$result = (new Mailbox())->empty(['mailboxId' => $this->trashId])->getArray();
		// the mail server can't be reached: both fail there
		$this->assertSame(2, $result['destroyed'] + $result['notDestroyed']);
		$this->assertSame(0, $result['destroyed']);
	}

	public function testMarkReadChoosesTheUnreadMessagesOfTheMailbox(): void
	{
		$this->actAs('delegate');
		$result = (new Mailbox())->markRead(['mailboxId' => $this->trashId])->getArray();
		$this->assertSame(1, $result['updated'] + $result['notUpdated']);

		$result = (new Mailbox())->markRead(['mailboxId' => $this->inboxId])->getArray();
		$this->assertSame(1, $result['updated'] + $result['notUpdated']);
	}
}
