<?php

namespace go\modules\community\email\controller;

use go\base\mail\imap\ReplayServer;
use go\core\jmap\exception\InvalidArguments;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\Mailbox as MailboxModel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Sharing a mailbox on the IMAP server (RFC 4314) with Mailbox/getImapAcl and Mailbox/setImapAcl, and the rights of
 * the IMAP user in Mailbox.myRights
 *
 * Only who may manage the account may read or change the ACL. The account of the fixture points to a closed port, so
 * a method that would connect for another user fails with another exception than the guard's.
 */
class MailboxImapAclTest extends TestCase
{
	use AccountFixtureTrait;

	const GREETING = "* OK IMAP test server ready\r\n";

	private int $mailboxId;

	private ?ReplayServer $server = null;

	private int $tag = 1;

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
			'emailAccountId' => $this->account->id, 'name' => 'Projects', 'imapName' => 'Projects', 'imapRights' => 'lrswipkxtea',
		])->execute();
		$this->mailboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->tearDownAccount();
	}

	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	/**
	 * Let the account connect to a server that plays the commands after the login
	 *
	 * @param \Closure(): array $commands See {@see command()}
	 */
	private function serve(\Closure $commands): void
	{
		$this->tag = 1;
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', self::GREETING], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1 ACL] Logged in\r\n"]],
			$commands(),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
		));
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();
	}

	private function assertReplayComplete(): void
	{
		$log = $this->server->finish();
		$this->server = null;
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	public function testManagerReadsTheAcl(): void
	{
		$this->serve(fn() => $this->command('GETACL "Projects"', "* ACL \"Projects\" owner lrswipkxtea \"anne@example.com\" lrs\r\n"));

		$this->actAs('owner');
		$result = (new Mailbox())->getImapAcl(['mailboxId' => $this->mailboxId])->getArray();
		$this->assertReplayComplete();

		$this->assertSame((string) $this->mailboxId, $result['mailboxId']);
		$this->assertSame([
			['identifier' => 'owner', 'rights' => 'lrswipkxtea'],
			['identifier' => 'anne@example.com', 'rights' => 'lrs'],
		], $result['acl']);
	}

	public function testManagerSharesAndStopsSharing(): void
	{
		$this->serve(fn() => array_merge(
			// each letter once, in the order of the RFC
			$this->command('SETACL "Projects" "anne@example.com" lrswi'),
			$this->command('GETACL "Projects"', "* ACL \"Projects\" owner lrswipkxtea \"anne@example.com\" lrswi\r\n"),
		));
		$this->actAs('owner');
		$result = (new Mailbox())->setImapAcl(['mailboxId' => $this->mailboxId, 'identifier' => 'anne@example.com', 'rights' => 'iwslrr'])->getArray();
		$this->assertReplayComplete();
		$this->assertSame('lrswi', $result['acl'][1]['rights']);

		$this->serve(fn() => array_merge(
			$this->command('DELETEACL "Projects" "anne@example.com"'),
			$this->command('GETACL "Projects"', "* ACL \"Projects\" owner lrswipkxtea\r\n"),
		));
		$result = (new Mailbox())->setImapAcl(['mailboxId' => $this->mailboxId, 'identifier' => 'anne@example.com', 'rights' => ''])->getArray();
		$this->assertReplayComplete();
		$this->assertCount(1, $result['acl']);
	}

	public function testRefusalOfTheServerIsAnError(): void
	{
		$this->serve(fn() => $this->command('SETACL "Projects" "anne@example.com" lr', '', 'NO Permission denied'));
		$this->actAs('owner');
		try {
			(new Mailbox())->setImapAcl(['mailboxId' => $this->mailboxId, 'identifier' => 'anne@example.com', 'rights' => 'lr']);
			$this->fail('The refusal was not reported');
		} catch (\Exception $e) {
			$this->assertNotInstanceOf(InvalidArguments::class, $e);
		}
		$this->assertReplayComplete();
	}

	public static function notManagers(): array
	{
		return [['writer'], ['user'], ['reader'], ['stranger']];
	}

	/**
	 * The guard fires before the server is reached: the closed port would throw another exception
	 */
	#[DataProvider('notManagers')]
	public function testOnlyManagersReadTheAcl(string $role): void
	{
		$this->actAs($role);
		$this->expectException(InvalidArguments::class);
		(new Mailbox())->getImapAcl(['mailboxId' => $this->mailboxId]);
	}

	#[DataProvider('notManagers')]
	public function testOnlyManagersChangeTheAcl(string $role): void
	{
		$this->actAs($role);
		$this->expectException(InvalidArguments::class);
		(new Mailbox())->setImapAcl(['mailboxId' => $this->mailboxId, 'identifier' => 'anne@example.com', 'rights' => 'lr']);
	}

	public static function invalidArguments(): array
	{
		return [
			'unknown right' => [['identifier' => 'anne@example.com', 'rights' => 'lrz']],
			'rights with a space' => [['identifier' => 'anne@example.com', 'rights' => 'lr a']],
			'rights not a string' => [['identifier' => 'anne@example.com', 'rights' => ['l']]],
			'no identifier' => [['identifier' => ' ', 'rights' => 'lr']],
			'identifier with a line break' => [['identifier' => "anne\r\nA9 LOGOUT", 'rights' => 'lr']],
			'the account itself' => [['identifier' => 'Owner', 'rights' => 'l']],
			'unknown mailbox' => [['identifier' => 'anne@example.com', 'rights' => 'lr', 'mailboxId' => 'x']],
		];
	}

	/**
	 * Invalid arguments are refused before the server is reached
	 */
	#[DataProvider('invalidArguments')]
	public function testInvalidArguments(array $params): void
	{
		$this->actAs('owner');
		$this->expectException(InvalidArguments::class);
		(new Mailbox())->setImapAcl($params + ['mailboxId' => $this->mailboxId]);
	}

	/**
	 * The rights of the IMAP user limit what the user may do: a folder that another user shares to read only
	 */
	public function testImapRightsLimitMyRights(): void
	{
		go()->getDbConnection()->update('email_mailbox', ['imapRights' => 'lrs'], ['id' => $this->mailboxId])->execute();
		$this->actAs('owner');
		$mailbox = MailboxModel::findById($this->mailboxId);
		$this->assertSame([
			'mayReadItems' => true,
			'mayAddItems' => false,
			'mayRemoveItems' => false,
			'maySetSeen' => true,
			'maySetKeywords' => false,
			'mayCreateChild' => false,
			'mayRename' => false,
			'mayDelete' => false,
			'maySubmit' => true,
		], $mailbox->getMyRights());
		$this->assertFalse($mailbox->getMayShare(), 'without the right to administer');

		// without ACL on the server, the IMAP user may do everything
		go()->getDbConnection()->update('email_mailbox', ['imapRights' => null], ['id' => $this->mailboxId])->execute();
		$mailbox = MailboxModel::findById($this->mailboxId);
		$this->assertTrue($mailbox->getMyRights()['mayDelete']);
		$this->assertFalse($mailbox->getMayShare(), 'without ACL on the server');
	}

	public function testOnlyManagersMayShare(): void
	{
		$this->actAs('owner');
		$this->assertTrue(MailboxModel::findById($this->mailboxId)->getMayShare());
		$this->actAs('writer');
		$this->assertFalse(MailboxModel::findById($this->mailboxId)->getMayShare());
	}
}
