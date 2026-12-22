<?php

namespace go\modules\community\email\controller;

use go\base\mail\imap\ReplayServer;
use go\core\auth\TemporaryState;
use go\core\exception\NotFound;
use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\mail\Address;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\calendar\model\Calendar;
use go\modules\community\calendar\model\CalendarEvent;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\ImapReplayTrait;
use go\modules\community\email\sync\EmailIndex;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../fixtures/ImapReplayTrait.php';

/**
 * Email/invitation: the calendar invitation of a message is processed for the user who reads it
 */
class EmailInvitationTest extends TestCase
{
	use AccountFixtureTrait;
	use ImapReplayTrait;

	private int $emailId;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
		try {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			foreach (['reader', 'user'] as $role) {
				self::grantModuleRights('community', 'calendar', self::$users[$role], []);
			}
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (['reader', 'user'] as $role) {
			if (isset(self::$users[$role])) {
				self::revokeModuleRights('community', 'calendar', self::$users[$role]);
			}
		}
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox', 'delimiter' => '/',
		])->execute();
		$inboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 6);
		$message->internaldate = new DateTime('2026-12-15 10:00:00');
		$message->size = 100;
		$message->subject = 'Invitation: Planning';
		$message->from = new Address('alice@example.com', 'Alice');
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$this->emailId = (int) $index->addMessage($inboxId, $message);
		$index->flush();
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		$this->stopServer();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (['reader', 'user', 'owner'] as $role) {
			$calendarIds = go()->getDbConnection()->selectSingleValue('id')->from('calendar_calendar')->where('ownerId', '=', self::$users[$role]->id)->all();
			if ($calendarIds) {
				Calendar::delete(['id' => $calendarIds]);
			}
		}
		\go\modules\community\calendar\Module::onGarbageCollection();
		$this->tearDownAccount();
	}

	/**
	 * The invitation, to the reader of the account
	 */
	private function ics(string $uid): string
	{
		return "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//Test//EN\r\nMETHOD:REQUEST\r\nBEGIN:VEVENT\r\nUID:$uid\r\n" .
			"DTSTAMP:20261201T100000Z\r\nDTSTART:20271001T100000Z\r\nDTEND:20271001T110000Z\r\nSUMMARY:Planning\r\n" .
			"ORGANIZER;CN=Alice:mailto:alice@example.com\r\n" .
			"ATTENDEE;CN=Reader;PARTSTAT=NEEDS-ACTION;RSVP=TRUE:mailto:" . self::$users['reader']->email . "\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
	}

	/**
	 * The commands of one connection that reads the invitation, as an attachment named invite.ics
	 */
	private function readsInvitation(string $ics): array
	{
		return array_merge(
			$this->select('INBOX'),
			$this->command('UID FETCH 6 (BODYSTRUCTURE)', "* 2 FETCH (UID 6 BODYSTRUCTURE ((\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 10 1 NIL NIL NIL NIL)" .
				"(\"APPLICATION\" \"OCTET-STREAM\" (\"NAME\" \"invite.ics\") NIL NIL \"7BIT\" " . strlen($ics) . " NIL (\"ATTACHMENT\" (\"FILENAME\" \"invite.ics\")) NIL NIL) \"MIXED\" (\"BOUNDARY\" \"b\") NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 6 BODY.PEEK[2]', "* 2 FETCH (UID 6 BODY[2] {" . strlen($ics) . "}\r\n" . $ics . ")\r\n"),
		);
	}

	/**
	 * Serve a connection per closure, one after the other
	 */
	private function serveConnections(\Closure ...$connections): void
	{
		$transcript = [];
		foreach ($connections as $i => $commands) {
			$this->tag = 1;
			if ($i > 0) {
				$transcript[] = ['accept'];
			}
			array_push($transcript,
				['S', "* OK IMAP test server ready\r\n"], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1 UIDPLUS MOVE] Logged in\r\n"],
				...$commands(),
				...$this->command('LOGOUT', "* BYE Logging out\r\n"),
			);
		}
		$transcript[] = ['wait', ''];
		$this->server = ReplayServer::forTranscript($transcript);
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();
	}

	private function eventIdsOf(string $role, string $uid): array
	{
		return go()->getDbConnection()->selectSingleValue('e.eventId')
			->from('calendar_event', 'e')
			->join('calendar_calendar_event', 'ce', 'ce.eventId = e.eventId')
			->join('calendar_calendar', 'c', 'c.id = ce.calendarId')
			->where('e.uid', '=', $uid)
			->andWhere('c.ownerId', '=', self::$users[$role]->id)
			->all();
	}

	/**
	 * The invited reader gets the event in their own calendar, not in the calendar of the owner of the account. A user
	 * who isn't invited gets the event without it being saved.
	 */
	public function testInvitationIsProcessedForTheCaller(): void
	{
		$uid = uniqid('email-invitation');
		$ics = $this->ics($uid);
		$this->serveConnections(fn() => $this->readsInvitation($ics), fn() => $this->readsInvitation($ics));

		$this->actAs('reader');
		$itip = (new Email())->invitation(['emailId' => (string) $this->emailId])['itip'];
		$this->assertSame('REQUEST', $itip['method']);
		$this->assertInstanceOf(CalendarEvent::class, $itip['event']);
		$this->assertSame($uid, $itip['event']->uid);
		$this->assertNotEmpty($itip['event']->id);

		$this->actAs('user');
		$itip = (new Email())->invitation(['emailId' => (string) $this->emailId])['itip'];
		$this->assertSame('REQUEST', $itip['method']);
		$this->assertSame(go()->t('You are not invited to this event', 'community', 'calendar'), $itip['feedback']);
		$this->assertEmpty($itip['event']->id);
		$this->assertReplayComplete();

		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->assertCount(1, $this->eventIdsOf('reader', $uid));
		$this->assertCount(0, $this->eventIdsOf('user', $uid));
		$this->assertCount(0, $this->eventIdsOf('owner', $uid));
	}

	/**
	 * A user without access to the account can't read or process the invitation. Nothing connects to the mail server.
	 */
	public function testStrangerGetsNotFound(): void
	{
		$this->actAs('stranger');
		$this->expectException(NotFound::class);
		(new Email())->invitation(['emailId' => (string) $this->emailId]);
	}
}
