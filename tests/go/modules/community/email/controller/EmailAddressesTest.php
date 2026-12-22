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
 * Email/addresses suggests the recipients of the sent messages of the accounts that the user may read, for the
 * autocomplete of recipients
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
		foreach (['INBOX' => 'inbox', 'Sent' => 'sent'] as $name => $role) {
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
		// received: its sender and recipients aren't suggested
		$index->addMessage($ids['inbox'], self::message(4, [new Address('pieter@example.com', 'Pieter')], [], new Address('piek@example.com', 'Piek')));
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
		$message->internaldate = new DateTime('2026-12-0' . $uid . ' 10:00:00');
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
		// piet is in all three sent messages, last with an empty name; pieter and piek only in a received one
		$this->assertSame([['name' => 'Piet Jansen', 'email' => 'piet@example.com']], $this->addresses(['text' => 'pie']));
		// as often: the most recent first
		$this->assertSame([
			['name' => 'Paula', 'email' => 'paula@example.com'],
			['name' => null, 'email' => 'pa_ul@example.com'],
		], $this->addresses(['text' => 'Pa']));
		$this->assertSame(['paula@example.com'], array_column($this->addresses(['text' => 'pa', 'limit' => 1]), 'email'));
	}

	public function testMatchesAWordOfTheName(): void
	{
		$this->actAs('reader');
		$this->assertSame(['anna@example.com'], array_column($this->addresses(['text' => 'vries']), 'email'));
		$this->assertSame(['anna@example.com'], array_column($this->addresses(['text' => 'de v']), 'email'));
		$this->assertSame([], $this->addresses(['text' => 'ries']), 'not inside a word');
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
