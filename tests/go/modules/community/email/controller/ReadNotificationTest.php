<?php

namespace go\modules\community\email\controller;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\write\ReadNotification;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Email/sendReadNotification and the notification it sends. The mail server of the fixture can't be reached, so the
 * tests check who may send one and what is sent, not the sending itself.
 */
class ReadNotificationTest extends TestCase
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
		])->execute();
		$this->inboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$index->addMessage($this->inboxId, self::message(1, []));
		$index->addMessage($this->inboxId, self::message(2, ['$MDNSent']));
		$index->flush();
	}

	protected function tearDown(): void
	{
		$this->tearDownAccount();
	}

	private static function message(int $uid, array $flags): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->flags = $flags;
		$message->internaldate = new DateTime('2026-12-0' . $uid . ' 10:00:00');
		$message->size = 100;
		$message->subject = 'Offer ' . $uid;
		$message->messageId = $uid . '@x';
		$message->from = new Address('alice@example.com', 'Alice');
		$message->to = [new Address('sales@example.com'), new Address('Owner@Example.com')];
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		return $message;
	}

	private function emailId(int $uid): string
	{
		return (string) go()->getDbConnection()->selectSingleValue('emailId')->from('email_map')
			->where(['mailboxId' => $this->inboxId, 'uid' => $uid])->single();
	}

	public function testStrangerDoesntFindTheMessage(): void
	{
		$this->actAs('stranger');
		$this->expectException(NotFound::class);
		(new Email())->sendReadNotification(['emailId' => $this->emailId(1)]);
	}

	public function testReaderMayNotSendFromTheAccount(): void
	{
		$this->actAs('reader');
		$this->expectException(Forbidden::class);
		(new Email())->sendReadNotification(['emailId' => $this->emailId(1)]);
	}

	public function testNotSentTwice(): void
	{
		$this->actAs('user');
		$this->assertSame(['sent' => false], (new Email())->sendReadNotification(['emailId' => $this->emailId(2)])->getArray());
	}

	/**
	 * The address comes from the message on the server: without it nothing is sent
	 */
	public function testNothingSentWithoutTheHeader(): void
	{
		$this->actAs('user');
		$this->expectException(InvalidArguments::class);
		(new Email())->sendReadNotification(['emailId' => $this->emailId(1)]);
	}

	public function testRecipients(): void
	{
		$this->assertSame([], ReadNotification::recipients(null));
		$this->assertSame([['name' => 'Alice', 'email' => 'alice@example.com']], ReadNotification::recipients([
			['name' => null, 'email' => 'not an address'],
			['name' => 'Alice', 'email' => 'alice@example.com'],
		]));
		$many = array_fill(0, 9, ['name' => null, 'email' => 'a@example.com']);
		$this->assertCount(ReadNotification::MAX_RECIPIENTS, ReadNotification::recipients($many));
	}

	public function testSentFromTheIdentityTheMessageWasSentTo(): void
	{
		$this->actAs('owner');
		$other = new model\Identity();
		$email = model\Email::findById($this->emailId(1));
		$this->assertSame($this->identity, ReadNotification::identity($email, [$other, $this->identity]), 'owner@example.com is in To');

		go()->getDbConnection()->update('em_aliases', ['email' => 'someone@example.com'], ['id' => $this->identity->id])->execute();
		$identity = model\Identity::findById($this->identity->id);
		$this->assertSame($identity, ReadNotification::identity($email, [$identity]), 'else the default');
	}

	public function testBuild(): void
	{
		$this->actAs('owner');
		$email = model\Email::findById($this->emailId(1));
		$source = ReadNotification::build($email, $this->identity, [['name' => "Alice\r\nBcc: evil@example.com", 'email' => 'alice@example.com']], new DateTime('2026-12-22 10:00:00'));
		[$header, $body] = explode("\r\n\r\n", $source, 2);

		$this->assertStringContainsString("From: \"Owner\" <owner@example.com>\r\n", $header);
		$this->assertStringContainsString("To: \"Alice  Bcc: evil@example.com\" <alice@example.com>\r\n", $header, 'a name can\'t add a header');
		$this->assertStringNotContainsString("\r\nBcc:", $header);
		$this->assertStringContainsString("Subject: Read: Offer 1\r\n", $header);
		$this->assertStringContainsString("In-Reply-To: <1@x>\r\n", $header);
		$this->assertStringContainsString('Content-Type: multipart/report; report-type=disposition-notification;', $header);
		$this->assertStringContainsString("Content-Type: message/disposition-notification\r\n\r\nReporting-UA: GroupOffice\r\nFinal-Recipient: rfc822; owner@example.com\r\nOriginal-Message-ID: <1@x>\r\nDisposition: manual-action/MDN-sent-manually; displayed\r\n", $body);
		$this->assertStringContainsString('Offer 1', quoted_printable_decode($body));
	}
}
