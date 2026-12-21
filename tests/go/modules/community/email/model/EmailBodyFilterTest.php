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
 * The body filter of Email/query: the IMAP server searches the bodies of one mailbox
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
	public function testNeedsInMailbox(): void
	{
		$this->actAs('reader');
		$this->expectException(UnsupportedFilter::class);
		$this->query(['emailAccountId' => $this->account->id, 'body' => 'invoice']);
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
