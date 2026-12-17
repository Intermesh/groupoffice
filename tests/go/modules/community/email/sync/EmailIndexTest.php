<?php

namespace go\modules\community\email\sync;

use go\core\db\Query;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\model\Acl;
use go\core\orm\EntityType;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\Mailbox;
use go\modules\community\email\model\Thread;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * The index of an account: one Email per server ID, threads from the headers, and the changes for JMAP, which only
 * the users who may read the account get
 */
class EmailIndexTest extends TestCase
{
	use AccountFixtureTrait;

	private EmailIndex $index;

	/**
	 * @var array<string, int> Mailbox ID by name
	 */
	private array $mailboxIds = [];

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
		$this->index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		foreach (['INBOX', '[Gmail]/All Mail'] as $name) {
			go()->getDbConnection()->insert('email_mailbox', [
				'emailAccountId' => $this->account->id,
				'name' => $name,
				'imapName' => $name,
			])->execute();
			$this->mailboxIds[$name] = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		}
	}

	protected function tearDown(): void
	{
		// the index goes with the account
		$this->tearDownAccount();
	}

	private static function message(int $uid, array $values = []): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->flags = [];
		$message->internaldate = new DateTime('2026-12-01 10:00:00');
		$message->date = new DateTime('2026-12-01 09:59:00');
		$message->size = 1000;
		$message->subject = 'Subject ' . $uid;
		$message->from = new Address('from@example.com', 'From');
		$message->to = [new Address('to1@example.com'), new Address('to2@example.com', 'To 2')];
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		foreach ($values as $name => $value) {
			$message->$name = $value;
		}
		return $message;
	}

	private function threadOf(int $emailId): int
	{
		return (int) (new Query())->selectSingleValue('threadId')->from('email_email')->where('id', '=', $emailId)->single();
	}

	public function testMessage(): void
	{
		$id = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(5, ['flags' => ['\\Seen', '$Forwarded', '\\Recent']]));
		$this->index->flush();

		$email = (new Query())->select('*')->from('email_email')->where('id', '=', $id)->single();
		$this->assertSame('Subject 5', $email['subject']);
		$this->assertSame('2026-12-01 10:00:00', $email['receivedAt']);
		$this->assertSame('2026-12-01 09:59:00', $email['sentAt']);
		$this->assertSame(0, (int) $email['hasAttachment']);
		$this->assertSame(['$forwarded', '$seen'], $this->index->findKeywords([$id])[$id]);
		$this->assertSame([5 => $id], $this->index->findUids($this->mailboxIds['INBOX']));

		$addresses = (new Query())->select('type, position, name, email')->from('email_address')->where('emailId', '=', $id)
			->orderBy(['type' => 'ASC', 'position' => 'ASC'])->fetchMode(\PDO::FETCH_ASSOC)->all();
		$this->assertSame([
			['type' => '1', 'position' => '0', 'name' => 'From', 'email' => 'from@example.com'],
			['type' => '2', 'position' => '0', 'name' => null, 'email' => 'to1@example.com'],
			['type' => '2', 'position' => '1', 'name' => 'To 2', 'email' => 'to2@example.com'],
		], array_map(fn($row) => array_map(fn($v) => $v === null ? null : (string) $v, $row), $addresses));
	}

	/**
	 * A Gmail message with two labels is one Email in two mailboxes
	 */
	public function testServerIdMakesOneEmail(): void
	{
		$id = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(5, ['emailId' => '1278455344230334865']));
		$sameId = $this->index->addMessage($this->mailboxIds['[Gmail]/All Mail'], self::message(812, ['emailId' => '1278455344230334865', 'flags' => ['\\Flagged']]));
		$otherId = $this->index->addMessage($this->mailboxIds['[Gmail]/All Mail'], self::message(813, ['emailId' => '1278455344230334866']));

		$this->assertSame($id, $sameId);
		$this->assertNotSame($id, $otherId);
		$this->assertSame([812 => $id, 813 => $otherId], $this->index->findUids($this->mailboxIds['[Gmail]/All Mail']));
		// the flags are the same in every label
		$this->assertSame(['$flagged'], $this->index->findKeywords([$id])[$id]);

		// removing it from one label keeps the Email
		$this->index->removeUids($this->mailboxIds['INBOX'], [5]);
		$this->assertTrue((bool) (new Query())->selectSingleValue('id')->from('email_email')->where('id', '=', $id)->single());
	}

	public function testThreadOfTheServer(): void
	{
		$a = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(1, ['threadId' => 'T1', 'messageId' => 'a@x']));
		$b = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(2, ['threadId' => 'T1']));
		// the server's thread wins over the headers
		$c = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(3, ['threadId' => 'T2', 'inReplyTo' => 'a@x']));

		$this->assertSame($this->threadOf($a), $this->threadOf($b));
		$this->assertNotSame($this->threadOf($a), $this->threadOf($c));
	}

	/**
	 * Without thread IDs of the server, the headers make the threads, also when a reply comes before the message it
	 * replies to. A message that refers to two threads merges them.
	 */
	public function testThreadsFromHeaders(): void
	{
		$reply = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(2, ['messageId' => 'reply@x', 'inReplyTo' => 'first@x', 'references' => ['first@x']]));
		$first = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(1, ['messageId' => 'first@x']));
		$other = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(3, ['messageId' => 'other@x', 'subject' => 'Re: Subject 1']));
		$this->index->flush();

		$this->assertSame($this->threadOf($first), $this->threadOf($reply));
		// not by subject
		$this->assertNotSame($this->threadOf($first), $this->threadOf($other));

		$modSeq = Thread::entityType()->getHighestModSeq();
		$removedThread = max($this->threadOf($first), $this->threadOf($other));
		$both = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(4, ['references' => ['reply@x', 'other@x']]));
		$this->index->flush();

		$threadId = $this->threadOf($both);
		$this->assertSame($threadId, $this->threadOf($first));
		$this->assertSame($threadId, $this->threadOf($other));
		$this->assertSame(1, (int) (new Query())->selectSingleValue('count(*)')->from('email_thread')
			->where('emailAccountId', '=', $this->account->id)->single());
		$this->assertTrue((bool) (new Query())->selectSingleValue('destroyed')->from('core_change')
			->where(['entityTypeId' => Thread::entityType()->getId(), 'entityId' => $removedThread])
			->andWhere('modSeq', '>', $modSeq)->single(), 'the merged thread is destroyed');
	}

	public function testRemovingTheLastMailboxDeletesTheEmailAndItsThread(): void
	{
		$id = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(1, ['messageId' => 'a@x']));
		$threadId = $this->threadOf($id);
		$this->index->flush();
		$modSeq = Email::entityType()->getHighestModSeq();

		$this->index->removeUids($this->mailboxIds['INBOX'], [1, 99]);

		$this->assertNull((new Query())->selectSingleValue('id')->from('email_email')->where('id', '=', $id)->single());
		$this->assertNull((new Query())->selectSingleValue('id')->from('email_thread')->where('id', '=', $threadId)->single());
		$this->assertSame([], (new Query())->selectSingleValue('messageId')->from('email_message_id')->where('emailId', '=', $id)->all());
		$this->assertSame([[(string) $id, 1]], $this->changesSince(Email::entityType(), $modSeq));
	}

	/**
	 * @return array<array{0: string, 1: int}> Entity ID and destroyed
	 */
	private function changesSince(EntityType $type, int $modSeq): array
	{
		return array_map(fn(array $row) => [(string) $row['entityId'], (int) $row['destroyed']], (new Query())
			->select('entityId, destroyed')->from('core_change')
			->where('entityTypeId', '=', $type->getId())->andWhere('modSeq', '>', $modSeq)
			->orderBy(['id' => 'ASC'])->fetchMode(\PDO::FETCH_ASSOC)->all());
	}

	public function testKeywordsOnlyChangeTheEmailWhenTheyDiffer(): void
	{
		$id = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(1, ['flags' => ['\\Seen']]));
		$this->index->flush();
		$modSeq = Email::entityType()->getHighestModSeq();

		$this->index->setKeywords([$id => ['$seen']]);
		$this->index->flush();
		$this->assertSame([], $this->changesSince(Email::entityType(), $modSeq));

		$this->index->setKeywords([$id => EmailIndex::flagsToKeywords(['\\Seen', '\\Flagged'])]);
		$this->index->flush();
		$this->assertSame([[(string) $id, 0]], $this->changesSince(Email::entityType(), $modSeq));
		$this->assertSame(['$flagged', '$seen'], $this->index->findKeywords([$id])[$id]);
	}

	public function testFlagsToKeywords(): void
	{
		$this->assertSame(['$answered', '$draft', '$flagged', '$forwarded', '$seen', 'work'],
			EmailIndex::flagsToKeywords(['\\Answered', '\\Draft', '\\Flagged', '\\Seen', '\\Deleted', '\\Recent', '$Forwarded', 'Work', 'work', str_repeat('x', 101), "bad\x01"]));
	}

	/**
	 * The changes carry the ACL of the account: a user who can't read the account doesn't get them
	 */
	public function testChangesOnlyReachUsersWhoMayReadTheAccount(): void
	{
		$types = [Email::class, Thread::class, Mailbox::class];
		$states = [];
		foreach (['reader', 'stranger'] as $role) {
			foreach ($types as $cls) {
				$states[$role][$cls] = $this->stateOf($role, $cls);
			}
		}

		$this->actAs('admin');
		$id = $this->index->addMessage($this->mailboxIds['INBOX'], self::message(1));
		$this->index->mailboxChanged($this->mailboxIds['INBOX']);
		$this->index->flush();
		$threadId = $this->threadOf($id);

		$this->assertSame((int) $this->account->getAclId(), (int) (new Query())->selectSingleValue('aclId')->from('core_change')
			->where(['entityTypeId' => Email::entityType()->getId(), 'entityId' => $id])->single());

		$expected = [Email::class => (string) $id, Thread::class => (string) $threadId, Mailbox::class => (string) $this->mailboxIds['INBOX']];
		foreach ($types as $cls) {
			$this->stateOf('reader', $cls);
			$this->assertContains($expected[$cls], array_map('strval', $cls::getChanges($states['reader'][$cls], 100)['changed']), $cls);

			$this->stateOf('stranger', $cls);
			$changes = $cls::getChanges($states['stranger'][$cls], 100);
			$this->assertNotContains($expected[$cls], array_map('strval', $changes['changed']), $cls);
		}
	}

	/**
	 * The JMAP state of an entity type for a user, without cached results of other users
	 *
	 * @param class-string<Email|Thread|Mailbox> $cls
	 */
	private function stateOf(string $role, string $cls): string
	{
		$this->actAs($role);
		$cls::entityType()->clearCache();
		Acl::entityType()->clearCache();
		return $cls::getState();
	}
}
