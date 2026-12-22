<?php

namespace go\modules\community\email\controller;

use go\core\http\PostResponseProcessor;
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
 * The read-only JMAP methods of Mailbox, Email and Thread: who may read the account sees its index, others see nothing
 * and don't start a sync of it
 */
class MailboxEmailTest extends TestCase
{
	use AccountFixtureTrait;

	private int $inboxId;

	private int $archiveId;

	/**
	 * @var array<string, string> Email IDs by name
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

		foreach (['inboxId' => ['INBOX', 'inbox'], 'archiveId' => ['Archive', 'archive']] as $property => [$name, $role]) {
			go()->getDbConnection()->insert('email_mailbox', [
				'emailAccountId' => $this->account->id,
				'name' => $name,
				'imapName' => $name,
				'role' => $role,
			])->execute();
			$this->$property = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		}

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$this->emails['first'] = (string) $index->addMessage($this->inboxId, self::message(1, '2026-12-01 10:00:00', [
			'subject' => 'Kickoff', 'messageId' => 'first@x', 'flags' => ['\\Seen'],
		]));
		$this->emails['reply'] = (string) $index->addMessage($this->inboxId, self::message(2, '2026-12-02 10:00:00', [
			'subject' => 'Re: Kickoff', 'messageId' => 'reply@x', 'inReplyTo' => 'first@x', 'from' => new Address('bob@example.com', 'Bob'),
		]));
		$this->emails['other'] = (string) $index->addMessage($this->inboxId, self::message(3, '2026-12-03 10:00:00', [
			'subject' => 'Quote', 'messageId' => 'other@x', 'flags' => ['\\Flagged'], 'xForwardedMessageId' => 'first@x',
		]));
		// the first message is in the archive too
		go()->getDbConnection()->insert('email_map', [
			'mailboxId' => $this->archiveId, 'uid' => 8, 'emailId' => $this->emails['first'], 'receivedAt' => '2026-12-01 10:00:00',
		])->execute();
	}

	protected function tearDown(): void
	{
		$this->clearTasks();
		$this->tearDownAccount();
	}

	private static function message(int $uid, string $receivedAt, array $values): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->flags = [];
		$message->internaldate = new DateTime($receivedAt);
		$message->size = 100;
		$message->from = new Address('alice@example.com', 'Alice');
		$message->to = [new Address('owner@example.com')];
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		foreach ($values as $name => $value) {
			$message->$name = $value;
		}
		return $message;
	}

	/**
	 * @return callable[] The tasks that run after the response, like a sync
	 */
	private function tasks(): array
	{
		return (new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->getValue(PostResponseProcessor::get());
	}

	/**
	 * Remove the sync tasks: they would run when the tests end, for an account that is gone
	 */
	private function clearTasks(): void
	{
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
	}

	public function testReaderSeesTheIndex(): void
	{
		$this->actAs('reader');

		$mailboxes = (new Mailbox())->query(['filter' => ['emailAccountId' => $this->account->id]])->getArray();
		$this->assertEqualsCanonicalizing([(string) $this->inboxId, (string) $this->archiveId], array_map('strval', $mailboxes['ids']));

		$inbox = (new Mailbox())->get(['ids' => [$this->inboxId]])->getArray()['list'][0];
		$this->assertSame('inbox', $inbox['role']);
		$this->assertTrue($inbox['myRights']['mayReadItems']);
		$this->assertFalse($inbox['myRights']['maySetSeen'], 'read permission only allows reading');
		$this->assertSame(2, $inbox['totalThreads']);

		$query = (new Email())->query(['filter' => ['inMailbox' => $this->inboxId]])->getArray();
		$this->assertSame([$this->emails['other'], $this->emails['reply'], $this->emails['first']], array_map('strval', $query['ids']));

		$email = (new Email())->get(['ids' => [$this->emails['first']]])->getArray()['list'][0];
		$this->assertSame('Kickoff', $email['subject']);
		$this->assertEquals([['name' => 'Alice', 'email' => 'alice@example.com']], $email['from']);
		$this->assertEquals([['name' => null, 'email' => 'owner@example.com']], $email['to']);
		$this->assertNull($email['cc']);
		$this->assertEquals([$this->inboxId => true, $this->archiveId => true], $email['mailboxIds']);
		$this->assertEquals(['$seen' => true], $email['keywords']);
		$this->assertSame(['first@x'], $email['messageId']);

		$thread = (new Thread())->get(['ids' => [$email['threadId']]])->getArray()['list'][0];
		$this->assertSame([$this->emails['first'], $this->emails['reply']], $thread['emailIds']);
	}

	public function testUnreadInboxIsCountedPerThread(): void
	{
		$this->actAs('reader');
		// "Quote" has no $seen and is a thread of its own, "Re: Kickoff" too: two unread threads
		$this->assertSame(2, (new Mailbox())->get(['ids' => [$this->inboxId]])->getArray()['list'][0]['unreadThreads']);
	}

	public function testCollapseThreads(): void
	{
		$this->actAs('reader');
		$query = (new Email())->query(['filter' => ['inMailbox' => $this->inboxId], 'collapseThreads' => true, 'calculateTotal' => true])->getArray();
		$this->assertSame([$this->emails['other'], $this->emails['reply']], array_map('strval', $query['ids']));
		$this->assertSame(2, $query['total']);
		$this->assertTrue($query['collapseThreads']);

		// in the archive only the first message of the thread is there
		$query = (new Email())->query(['filter' => ['inMailbox' => $this->archiveId], 'collapseThreads' => true])->getArray();
		$this->assertSame([$this->emails['first']], array_map('strval', $query['ids']));
	}

	/**
	 * Threads collapse among the messages that match, as RFC 8621 defines it: "Kickoff" from Alice is found, although
	 * Bob's newer reply in its thread doesn't match. Also with the mailbox in a condition of its own, as the list of the
	 * client sends it.
	 */
	public function testCollapseThreadsAmongMatches(): void
	{
		$this->actAs('reader');
		foreach ([
			['inMailbox' => $this->inboxId, 'from' => 'Alice'],
			['operator' => 'AND', 'conditions' => [['inMailbox' => $this->inboxId], ['from' => 'Alice']]],
		] as $filter) {
			$query = (new Email())->query(['filter' => $filter, 'collapseThreads' => true, 'calculateTotal' => true])->getArray();
			$this->assertSame([$this->emails['other'], $this->emails['first']], array_map('strval', $query['ids']));
			$this->assertSame(2, $query['total']);
		}

		// the first of the thread in the sort order
		$query = (new Email())->query([
			'filter' => ['inMailbox' => $this->inboxId],
			'sort' => [['property' => 'receivedAt', 'isAscending' => true]],
			'collapseThreads' => true,
		])->getArray();
		$this->assertSame([$this->emails['first'], $this->emails['other']], array_map('strval', $query['ids']));

		// paging counts threads, not messages
		$query = (new Email())->query(['filter' => ['inMailbox' => $this->inboxId], 'collapseThreads' => true, 'position' => 1, 'limit' => 1])->getArray();
		$this->assertSame([$this->emails['reply']], array_map('strval', $query['ids']));
	}

	public static function filters(): array
	{
		return [
			'keyword' => [['hasKeyword' => '$flagged'], ['other']],
			'not keyword' => [['notKeyword' => '$seen'], ['other', 'reply']],
			'from name' => [['from' => 'Bob'], ['reply']],
			'text in subject' => [['text' => 'quote'], ['other']],
			'text in address' => [['text' => 'bob@example.com'], ['reply']],
			// "contains", as RFC 8621 defines it
			'part of the subject' => [['subject' => 'kick'], ['reply', 'first']],
			'text in part of the subject' => [['text' => 'Re: Kick'], ['reply']],
			'part of an address' => [['from' => 'bob@example'], ['reply']],
			'pattern of the client' => [['subject' => 'Kick%'], ['first']],
			'after' => [['after' => '2026-12-02T00:00:00Z'], ['other', 'reply']],
			'other mailbox' => [['inMailboxOtherThan' => [0]], ['other', 'reply', 'first']],
			// not the reply, whose In-Reply-To is first@x
			'message id' => [['header' => ['Message-ID', 'first@x']], ['first']],
			'message id in brackets' => [['header' => ['message-id', '<reply@x>']], ['reply']],
			'in reply to' => [['header' => ['In-Reply-To', 'first@x']], ['reply']],
			'has header' => [['header' => ['In-Reply-To']], ['reply']],
			'forwarded message' => [['header' => ['X-Forwarded-Message-Id', 'first@x']], ['other']],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('filters')]
	public function testFilters(array $filter, array $expected): void
	{
		$this->actAs('reader');
		$filter['emailAccountId'] = $this->account->id;
		$query = (new Email())->query(['filter' => $filter])->getArray();
		$this->assertSame(array_map(fn($name) => $this->emails[$name], $expected), array_map('strval', $query['ids']));
	}

	/**
	 * Email/get reads the message ID headers of RFC 8621 from the index, as header:{name}:asMessageIds
	 */
	public function testIdHeaderProperties(): void
	{
		$this->actAs('reader');
		$properties = ['header:In-Reply-To:asMessageIds', 'header:x-forwarded-message-id:asMessageIds'];
		$list = (new Email())->get(['ids' => [$this->emails['reply'], $this->emails['other']], 'properties' => $properties])->getArray()['list'];
		$byId = array_column($list, null, 'id');
		$this->assertSame(['first@x'], $byId[$this->emails['reply']]['header:In-Reply-To:asMessageIds']);
		$this->assertNull($byId[$this->emails['reply']]['header:x-forwarded-message-id:asMessageIds']);
		$this->assertNull($byId[$this->emails['other']]['header:In-Reply-To:asMessageIds']);
		$this->assertSame(['first@x'], $byId[$this->emails['other']]['header:x-forwarded-message-id:asMessageIds']);
	}

	public static function unsupportedHeaderProperties(): array
	{
		return [
			'message IDs of a header not in the index' => ['header:Subject:asMessageIds'],
			'an unsupported form' => ['header:In-Reply-To:asDate'],
			'the headers of a list of messages' => ['header:Subject:asText'],
		];
	}

	/**
	 * Only the message ID headers are in the index. The other forms and headers are read from the mail server, see
	 * EmailBodyReaderTest, so only for messages given by ids.
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('unsupportedHeaderProperties')]
	public function testUnsupportedHeaderProperty(string $property): void
	{
		$this->actAs('reader');
		$this->expectException(\go\core\jmap\exception\InvalidArguments::class);
		(new Email())->get(['ids' => $property === 'header:Subject:asText' ? null : [$this->emails['reply']], 'properties' => [$property]]);
	}

	/**
	 * The index has only the message ID headers, so another header can't be filtered on
	 */
	public function testUnsupportedHeader(): void
	{
		$this->actAs('reader');
		$this->expectException(\go\core\jmap\exception\UnsupportedFilter::class);
		(new Email())->query(['filter' => ['emailAccountId' => $this->account->id, 'header' => ['Subject', 'Kickoff']]]);
	}

	/**
	 * Without access to the account, the index can't be read and the account isn't synced on request
	 */
	public function testStrangerSeesNothing(): void
	{
		$this->clearTasks();
		$this->actAs('stranger');

		$this->assertSame([], (new Mailbox())->query(['filter' => ['emailAccountId' => $this->account->id]])->getArray()['ids']);
		$this->assertSame([], (new Email())->query(['filter' => ['inMailbox' => $this->inboxId]])->getArray()['ids']);
		$this->assertSame([], $this->tasks(), 'no sync of an account the user may not read');

		$this->assertEquals([(string) $this->inboxId], array_map('strval', (new Mailbox())->get(['ids' => [$this->inboxId]])->getArray()['notFound']));
		$this->assertEquals([$this->emails['first']], array_map('strval', (new Email())->get(['ids' => [$this->emails['first']]])->getArray()['notFound']));
		$email = go()->getDbConnection()->selectSingleValue('threadId')->from('email_email')->where('id', '=', $this->emails['first'])->single();
		$this->assertEquals([(string) $email], array_map('strval', (new Thread())->get(['ids' => [$email]])->getArray()['notFound']));

		// the reader opens the mailbox: the account is synced after the response
		\go\modules\community\email\sync\AccountSync::enable((int) $this->account->id);
		$this->actAs('reader');
		self::chooseClient('reader', 'email');
		(new Email())->query(['filter' => ['inMailbox' => $this->inboxId]]);
		self::chooseClient('reader', 'legacy');
		$this->assertCount(2, $this->tasks(), 'the sync and the previews of the listed messages');

		// the previews were asked for already
		$this->clearTasks();
		(new Email())->query(['filter' => ['inMailbox' => $this->inboxId]]);
		$this->assertCount(0, $this->tasks(), 'no sync for a reader who uses the old module');
	}

	/**
	 * A copy without attachments is made only of a message that the user may read
	 */
	public function testStrangerGetsNoCopyWithoutAttachments(): void
	{
		$this->actAs('stranger');
		try {
			(new Email())->withoutAttachments(['emailId' => $this->emails['first']]);
			$this->fail('A user who may not read the account got a copy of its message');
		} catch (\go\core\exception\NotFound) {
		}

		$this->expectException(\go\core\jmap\exception\InvalidArguments::class);
		(new Email())->withoutAttachments(['emailId' => 'community-email-message-1']);
	}

	/**
	 * A user who can't read the account no longer gets anything after the access was taken away
	 */
	public function testAccessRevoked(): void
	{
		$this->revokeAccess('reader');
		$this->actAs('reader');
		$this->assertSame([], (new Email())->query(['filter' => ['emailAccountId' => $this->account->id]])->getArray()['ids']);
	}
}
