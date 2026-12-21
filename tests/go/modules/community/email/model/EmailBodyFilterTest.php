<?php

namespace go\modules\community\email\model;

use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\UnsupportedFilter;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\email\ImapReplayTrait;
use go\modules\community\email\sync\EmailIndex;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../fixtures/ImapReplayTrait.php';

/**
 * The body filter of Email/query: the IMAP server searches the bodies of one mailbox, or of all mailboxes of an
 * account
 */
class EmailBodyFilterTest extends TestCase
{
	use AccountFixtureTrait;
	use ImapReplayTrait;

	private int $inboxId;

	/**
	 * @var array<int, int> E-mail IDs by INBOX UID
	 */
	private array $emails = [];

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
			'emailAccountId' => $this->account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox',
		])->execute();
		$this->inboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		foreach ([5, 6, 7] as $uid) {
			$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
			$message->flags = [];
			$message->internaldate = new DateTime('2026-12-01 10:00:0' . $uid);
			$message->size = 100;
			$message->subject = 'Message ' . $uid;
			$message->from = new Address('alice@example.com');
			$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
			$this->emails[$uid] = $index->addMessage($this->inboxId, $message);
		}
		$index->flush();
	}

	protected function tearDown(): void
	{
		// Email/query with inMailbox requests a sync after the response, for an account that is gone by then
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		$this->stopServer();
		$this->tearDownAccount();
	}

	private function query(array $filter): array
	{
		return array_map('strval', (new EmailController())->query(['filter' => $filter])->getArray()['ids']);
	}

	public function testFindsTheMessagesTheServerFinds(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			// UID 9 isn't in the index yet: it's left out
			$this->command('UID SEARCH BODY "invoice \\"2026\\""', "* SEARCH 7 5 9\r\n"),
		));

		$this->actAs('reader');
		$ids = $this->query(['inMailbox' => $this->inboxId, 'body' => 'invoice "2026"']);
		$this->assertReplayComplete();

		$this->assertSame([(string) $this->emails[7], (string) $this->emails[5]], $ids);
	}

	public function testCombinesWithTheOtherFilters(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID SEARCH BODY "invoice"', "* SEARCH 5 6 7\r\n"),
		));

		$this->actAs('reader');
		$ids = $this->query(['inMailbox' => $this->inboxId, 'body' => 'invoice', 'subject' => 'Message 6']);
		$this->assertReplayComplete();

		$this->assertSame([(string) $this->emails[6]], $ids);
	}

	/**
	 * The search field of the web client: the subject and addresses in the index, or the bodies on the server
	 */
	public function testTextOrBody(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID SEARCH BODY "Message 6"', "* SEARCH 5\r\n"),
		));

		$this->actAs('reader');
		$ids = $this->query(['operator' => 'AND', 'conditions' => [
			['inMailbox' => $this->inboxId],
			['operator' => 'OR', 'conditions' => [
				['text' => 'Message 6'],
				['inMailbox' => $this->inboxId, 'body' => 'Message 6'],
			]],
		]]);
		$this->assertReplayComplete();

		$this->assertEqualsCanonicalizing([(string) $this->emails[5], (string) $this->emails[6]], $ids);
	}

	public function testNothingFound(): void
	{
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID SEARCH BODY "nothing"', "* SEARCH\r\n"),
		));

		$this->actAs('reader');
		$ids = $this->query(['inMailbox' => $this->inboxId, 'body' => 'nothing']);
		$this->assertReplayComplete();

		$this->assertSame([], $ids);
	}

	/**
	 * The bodies aren't in the index, so the server must know which mailbox to search. Nothing connects: the account
	 * points to a closed port.
	 */
	public function testNeedsInMailboxOrEmailAccountId(): void
	{
		$this->actAs('reader');
		$this->expectException(UnsupportedFilter::class);
		$this->query(['body' => 'invoice']);
	}

	/**
	 * Adds the mailbox Sent with a message of UID 3, and a mailbox that only holds others
	 *
	 * @return int The ID of the message in Sent
	 */
	private function addSent(): int
	{
		$db = go()->getDbConnection();
		$db->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'Projects', 'imapName' => 'Projects', 'noSelect' => true,
		])->execute();
		$db->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'Sent', 'imapName' => 'Sent', 'role' => 'sent',
		])->execute();
		$sentId = (int) $db->getPDO()->lastInsertId();

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$message = new Message(ImapMailbox::forName(new Connection(), 'Sent'), 3);
		$message->flags = [];
		$message->internaldate = new DateTime('2026-12-02 10:00:00');
		$message->size = 100;
		$message->subject = 'Sent message';
		$message->from = new Address('owner@example.com');
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		$id = $index->addMessage($sentId, $message);
		$index->flush();
		return $id;
	}

	/**
	 * Without inMailbox the server searches every mailbox of the account that can hold messages, on one connection
	 */
	public function testSearchesAllMailboxesOfTheAccount(): void
	{
		$sent = $this->addSent();
		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			$this->command('UID SEARCH BODY "invoice"', "* SEARCH 6\r\n"),
			// not Projects, which only holds other mailboxes
			$this->select('Sent', 1),
			$this->command('UID SEARCH BODY "invoice"', "* SEARCH 3\r\n"),
		));

		$this->actAs('reader');
		$ids = $this->query(['emailAccountId' => $this->account->id, 'body' => 'invoice']);
		$this->assertReplayComplete();

		$this->assertSame([(string) $sent, (string) $this->emails[6]], $ids);
	}

	/**
	 * A mailbox can be gone on the server since the last sync: the search goes on with the others
	 */
	public function testLeavesOutAMailboxTheServerCanNotSearch(): void
	{
		$sent = $this->addSent();
		$this->serve(fn() => array_merge(
			$this->command('SELECT "INBOX"', '', 'NO Mailbox doesn\'t exist'),
			$this->select('Sent', 1),
			$this->command('UID SEARCH BODY "invoice"', "* SEARCH 3\r\n"),
		));

		$this->actAs('reader');
		$ids = $this->query(['emailAccountId' => $this->account->id, 'body' => 'invoice']);
		$this->assertReplayComplete();

		$this->assertSame([(string) $sent], $ids);
	}

	/**
	 * A user without access to the account doesn't make the server search any mailbox: nothing connects
	 */
	public function testStrangerDoesNotSearchTheAccount(): void
	{
		$this->addSent();
		$this->actAs('stranger');
		$this->assertSame([], $this->query(['emailAccountId' => $this->account->id, 'body' => 'invoice']));
	}

	/**
	 * A line break would end the IMAP command and start another
	 */
	public function testTextMustBeOneLine(): void
	{
		$this->actAs('reader');
		$this->expectException(InvalidArguments::class);
		$this->query(['inMailbox' => $this->inboxId, 'body' => "invoice\r\nA3 DELETE INBOX"]);
	}

	/**
	 * A user without access to the account doesn't make the server search: nothing connects
	 */
	public function testStrangerDoesNotSearch(): void
	{
		$this->actAs('stranger');
		$this->assertSame([], $this->query(['inMailbox' => $this->inboxId, 'body' => 'invoice']));
	}
}
