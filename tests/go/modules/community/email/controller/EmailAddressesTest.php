<?php

namespace go\modules\community\email\controller;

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
 * Email/addresses suggests the recipients of the sent messages and the senders of received messages of the accounts
 * that the user may read, for the autocomplete of recipients
 */
class EmailAddressesTest extends TestCase
{
	use AccountFixtureTrait;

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
		$ids = [];
		foreach (['INBOX' => 'inbox', 'Sent' => 'sent', 'Spam' => 'junk', 'All Mail' => 'all'] as $name => $role) {
			go()->getDbConnection()->insert('email_mailbox', [
				'emailAccountId' => $this->account->id,
				'name' => $name,
				'imapName' => $name,
				'role' => $role,
			])->execute();
			$ids[$role] = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		}

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$index->addMessage($ids['sent'], self::message(1, [new Address('piet@example.com', 'Piet Old'), new Address('anna@example.com', 'Anna de Vries')]));
		$index->addMessage($ids['sent'], self::message(2, [new Address('piet@example.com', 'Piet Jansen')], [new Address('pa_ul@example.com')]));
		$index->addMessage($ids['sent'], self::message(3, [new Address('paula@example.com', 'Paula'), new Address('piet@example.com', '')]));
		// received: its sender is suggested after the addresses the user wrote to, its other recipients aren't
		$index->addMessage($ids['inbox'], self::message(4, [new Address('pieter@example.com', 'Pieter')], [], new Address('piek@example.com', 'Piek')));
		$index->addMessage($ids['inbox'], self::message(5, [new Address('owner@example.com')], [], new Address('noreply@example.com', 'Pietje Notifications')));
		// the user's own address, as the sender of a copy to themselves
		$index->addMessage($ids['inbox'], self::message(6, [new Address('owner@example.com')], [], new Address('owner@example.com', 'Pierre Owner')));
		$index->addMessage($ids['junk'], self::message(7, [new Address('owner@example.com')], [], new Address('piepschuim@example.com', 'Spam')));
		// "All Mail" has the sent messages too, with the user as the sender
		$index->addMessage($ids['all'], self::message(8, [new Address('someone@example.com')], [], new Address('pietra@example.com', 'Pietra')));
		$index->flush();

	}

	protected function tearDown(): void
	{
		$this->tearDownAccount();
	}

	/**
	 * @param Address[] $to
	 * @param Address[] $cc
	 */
	private static function message(int $uid, array $to, array $cc = [], ?Address $from = null): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->flags = [];
		$message->internaldate = new DateTime(sprintf('2026-12-%02d 10:00:00', $uid));
		$message->size = 100;
		$message->subject = 'Message ' . $uid;
		$message->messageId = $uid . '@addresses';
		$message->from = $from ?? new Address('owner@example.com', 'Owner');
		$message->to = $to;
		$message->cc = $cc;
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		return $message;
	}

	private function addresses(array $params): array
	{
		return (new Email())->addresses($params)->getArray()['list'];
	}

	public function testMostUsedFirstWithTheLatestName(): void
	{
		$this->actAs('reader');
		// piet is in all three sent messages, last with an empty name; then piek, the sender of a received message. Not
		// pieter, a recipient of it, nor the noreply sender, the user's own address, spam or "All Mail" only.
		$this->assertSame([
			['name' => 'Piet Jansen', 'email' => 'piet@example.com'],
			['name' => 'Piek', 'email' => 'piek@example.com'],
		], $this->addresses(['text' => 'pie']));
		// as often: the most recent first
		$this->assertSame([
			['name' => 'Paula', 'email' => 'paula@example.com'],
			['name' => null, 'email' => 'pa_ul@example.com'],
		], $this->addresses(['text' => 'Pa']));
		$this->assertSame(['paula@example.com'], array_column($this->addresses(['text' => 'pa', 'limit' => 1]), 'email'));
	}

	/**
	 * Those the user wrote to come first, also when a sender of received mail was used more often
	 */
	public function testWrittenToBeforeReceived(): void
	{
		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$inbox = (int) go()->getDbConnection()->selectSingleValue('id')->from('email_mailbox')
			->where(['emailAccountId' => $this->account->id, 'role' => 'inbox'])->single();
		foreach ([10, 11, 12, 13] as $uid) {
			$index->addMessage($inbox, self::message($uid, [new Address('owner@example.com')], [], new Address('annemarie@example.com', 'Annemarie')));
		}
		$index->flush();

		$this->actAs('reader');
		$this->assertSame(['anna@example.com', 'annemarie@example.com'], array_column($this->addresses(['text' => 'ann']), 'email'));
	}

	/**
	 * A message in two mailboxes counts once: annet's newer message, also in the archive, comes after the two of
	 * annelies
	 */
	public function testMessageInTwoMailboxesCountsOnce(): void
	{
		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$inbox = (int) go()->getDbConnection()->selectSingleValue('id')->from('email_mailbox')
			->where(['emailAccountId' => $this->account->id, 'role' => 'inbox'])->single();
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'Archive', 'imapName' => 'Archive', 'role' => 'archive',
		])->execute();
		$archive = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		foreach ([20, 21] as $uid) {
			$index->addMessage($inbox, self::message($uid, [new Address('owner@example.com')], [], new Address('annelies@example.com', 'Annelies')));
		}
		$annet = $index->addMessage($inbox, self::message(22, [new Address('owner@example.com')], [], new Address('annet@example.com', 'Annet')));
		$index->flush();
		go()->getDbConnection()->insert('email_map', [
			'mailboxId' => $archive, 'uid' => 22, 'emailId' => $annet, 'receivedAt' => '2026-12-22 10:00:00',
		])->execute();

		$this->actAs('reader');
		$this->assertSame(['annelies@example.com', 'annet@example.com'], array_column($this->addresses(['text' => 'anne']), 'email'));
	}

	/**
	 * The address or the name starts with the text: a later word of the name doesn't match, so the indexes are used
	 */
	public function testMatchesTheStartOfTheName(): void
	{
		$this->actAs('reader');
		$this->assertSame(['anna@example.com'], array_column($this->addresses(['text' => 'Anna de']), 'email'));
		$this->assertSame([], $this->addresses(['text' => 'vries']), 'not a later word');
		$this->assertSame([], $this->addresses(['text' => 'example']), 'not the domain');
	}

	public function testWildcardsAreText(): void
	{
		$this->actAs('reader');
		$this->assertSame(['pa_ul@example.com'], array_column($this->addresses(['text' => 'pa_']), 'email'));
		$this->assertSame([], $this->addresses(['text' => '%example']));
	}

	public function testTooShortFindsNothing(): void
	{
		$this->actAs('reader');
		$this->assertSame([], $this->addresses(['text' => ' p ']));
	}

	public function testOnlyReadableAccounts(): void
	{
		$this->actAs('stranger');
		$this->assertSame([], $this->addresses(['text' => 'pie']));
	}

	public function testNeedsText(): void
	{
		$this->actAs('reader');
		$this->expectException(InvalidArguments::class);
		$this->addresses(['limit' => 5]);
	}
}
