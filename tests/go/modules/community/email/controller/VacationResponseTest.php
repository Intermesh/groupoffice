<?php

namespace go\modules\community\email\controller;

use go\base\mail\imap\ReplayServer;
use go\core\jmap\exception\InvalidArguments;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\VacationResponse as VacationResponseModel;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../../../../base/mail/imap/ReplayServer.php';
require_once __DIR__ . '/../../../../base/mail/imap/ImapRecorder.php';

/**
 * VacationResponse (RFC 8621, section 8): the rule "Out of office" of the active Sieve script, read from and written to
 * the ManageSieve server, for users who may manage the account
 */
class VacationResponseTest extends TestCase
{
	use AccountFixtureTrait;

	const CAPABILITIES = "\"IMPLEMENTATION\" \"Dovecot Pigeonhole\"\r\n\"SIEVE\" \"fileinto vacation date relational\"\r\n\"SASL\" \"PLAIN\"\r\n\"VERSION\" \"1.0\"\r\nOK \"Ready.\"\r\n";

	const SPAM = "require [\"fileinto\"];\n# rule:[Spam]\nif header :contains \"X-Spam-Flag\" \"YES\"\n{\n\tfileinto \"Spam\";\n\tstop;\n}\n";

	const AWAY = "require [\"date\",\"fileinto\",\"relational\",\"vacation\"];\n# rule:[Spam]\nif header :contains \"X-Spam-Flag\" \"YES\"\n{\n\tfileinto \"Spam\";\n\tstop;\n}\n"
		. "# rule:[Out of office]\nif allof (currentdate :value \"ge\" \"date\" \"2026-12-24\", currentdate :value \"le\" \"date\" \"2027-01-02\")\n{\n"
		. "\tvacation :days 3 :addresses \"owner@example.com\" :subject \"Away\" \"Back on the 3rd\";\n}\n";

	private ?ReplayServer $server = null;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
		// the dates of the rule are days in the time zone of the owner
		go()->getDbConnection()->update('core_user', ['timezone' => 'Europe/Amsterdam'], ['id' => self::$users['owner']->id])->execute();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->tearDownAccount();
	}

	private static function session(array ...$commands): array
	{
		return array_merge(
			[['S', self::CAPABILITIES],
				['C', "AUTHENTICATE \"PLAIN\" \"" . base64_encode("\0owner\0imap-secret") . "\"\r\n"], ['S', "OK \"Logged in.\"\r\n"]],
			...$commands,
			...[[['C', "LOGOUT\r\n"], ['S', "OK \"Logout completed.\"\r\n"], ['wait', '']]]
		);
	}

	private static function command(string $command, string $response = "OK\r\n"): array
	{
		return [['C', $command . "\r\n"], ['S', $response]];
	}

	/**
	 * @param array<string, array{string, bool}> $scripts Content and whether it's active, by name
	 */
	private static function list(array $scripts): array
	{
		$list = '';
		foreach ($scripts as $name => [, $active]) {
			$list .= '"' . $name . '"' . ($active ? ' ACTIVE' : '') . "\r\n";
		}
		$commands = self::command('LISTSCRIPTS', $list . "OK\r\n");
		foreach ($scripts as $name => [$content]) {
			$commands = array_merge($commands, self::command('GETSCRIPT "' . $name . '"', '{' . strlen($content) . "}\r\n" . $content . "\r\nOK\r\n"));
		}
		return $commands;
	}

	private static function put(string $name, string $content): array
	{
		return self::command("PUTSCRIPT \"" . $name . "\" {" . strlen($content) . "+}\r\n" . $content);
	}

	private function serve(array ...$sessions): void
	{
		$transcript = [];
		foreach ($sessions as $i => $session) {
			if ($i > 0) {
				$transcript[] = ['accept'];
			}
			array_push($transcript, ...$session);
		}
		$this->server = ReplayServer::forTranscript($transcript);
		go()->getDbConnection()->update('em_accounts', ['sieve_port' => $this->server->port, 'sieve_usetls' => 0], ['id' => $this->account->id])->execute();
	}

	private function assertReplayComplete(): void
	{
		$log = $this->server->finish();
		$this->server = null;
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	private function get(?array $ids): array
	{
		return json_decode(json_encode((new VacationResponse())->get(['ids' => $ids])->getArray()), true);
	}

	private function set(array $params): array
	{
		return (new VacationResponse())->set($params)->getArrayCopy();
	}

	public function testGetReadsTheReplyFromTheServer(): void
	{
		$this->serve(
			self::session(self::list(['default' => [self::AWAY, true]])),
			// without IDs, the accounts that were read before are read again: the reply was switched off elsewhere
			self::session(self::list(['default' => [self::SPAM, true]])),
		);
		$this->actAs('owner');
		$id = (string) $this->account->id;

		$result = $this->get([$id]);
		$this->assertEquals([[
			'id' => $id,
			'isEnabled' => true,
			'fromDate' => '2026-12-23T23:00:00+00:00',
			'toDate' => '2027-01-02T22:59:59+00:00',
			'subject' => 'Away',
			'textBody' => 'Back on the 3rd',
			'htmlBody' => null,
		]], array_map(fn($r) => array_intersect_key($r, array_flip(['id', 'isEnabled', 'fromDate', 'toDate', 'subject', 'textBody', 'htmlBody'])), $result['list']));
		$state = $result['state'];

		$result = $this->get(null);
		$this->assertFalse($result['list'][0]['isEnabled']);
		$this->assertNull($result['list'][0]['textBody']);
		$this->assertNotSame($state, $result['state'], 'The state changes with the reply');
		$this->assertReplayComplete();
	}

	/**
	 * The reply is an account setting: users without manage permission don't reach it, and nothing connects
	 */
	public function testOnlyManagersReachTheReply(): void
	{
		$id = (string) $this->account->id;
		foreach (['writer', 'reader', 'stranger'] as $role) {
			$this->actAs($role);
			$this->assertSame([], $this->get([$id])['list'], $role . ' may read the reply');
			$this->assertSame([$id], $this->get([$id])['notFound']);
			$result = $this->set(['update' => [$id => ['isEnabled' => true, 'textBody' => 'x']]]);
			$this->assertContains($result['notUpdated'][$id]->type, ['forbidden', 'notFound'], $role . ' may change the reply');
		}
		$this->assertNull(VacationResponseModel::findById($id));
	}

	public function testEnableInTheActiveScript(): void
	{
		$this->serve(self::session(
			self::list(['default' => [self::SPAM, true]]),
			self::put('default', self::AWAY),
			self::list(['default' => [self::AWAY, true]]),
		));

		$this->actAs('owner');
		$id = (string) $this->account->id;
		$result = $this->set(['update' => [$id => [
			'isEnabled' => true,
			'fromDate' => '2026-12-23T23:00:00Z',
			'toDate' => '2027-01-02T12:00:00+01:00',
			'subject' => 'Away',
			'textBody' => 'Back on the 3rd',
		]]]);
		$this->assertReplayComplete();

		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		$this->assertSame([$id => null], $result['updated']);
		$this->assertNotSame($result['oldState'], $result['newState']);
		$this->assertSame('Back on the 3rd', VacationResponseModel::findById($id)->getTextBody());
	}

	/**
	 * Without an active script, a new one gets the rule, with the addresses of the identities
	 */
	public function testEnableWithoutAScript(): void
	{
		$script = "require [\"vacation\"];\n# rule:[Out of office]\nif true\n{\n\tvacation :days 3 :addresses \"owner@example.com\" \"Out\";\n}\n";
		$this->serve(self::session(
			self::list(['default' => ["keep;\n", false]]),
			self::put('default-2', $script),
			self::command('SETACTIVE "default-2"'),
			self::list(['default' => ["keep;\n", false], 'default-2' => [$script, true]]),
		));

		$this->actAs('owner');
		$id = (string) $this->account->id;
		$result = $this->set(['update' => [$id => ['isEnabled' => true, 'htmlBody' => '<p>Out</p>']]]);
		$this->assertReplayComplete();
		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		$this->assertTrue(VacationResponseModel::findById($id)->getIsEnabled());
	}

	public function testDisableWithoutAScriptChangesNothing(): void
	{
		$this->serve(self::session(self::list([])));
		$this->actAs('owner');
		$id = (string) $this->account->id;
		$result = $this->set(['update' => [$id => ['isEnabled' => false]]]);
		$this->assertReplayComplete();
		$this->assertSame([$id => null], $result['updated']);
		$this->assertFalse(VacationResponseModel::findById($id)->getIsEnabled());
	}

	public function testRuleChangedByHandIsLeftAlone(): void
	{
		$script = "require [\"vacation\"];\n# rule:[Out of office]\nif header :contains \"to\" \"me\"\n{\n\tvacation \"Custom\";\n}\n";
		$this->serve(self::session(self::list(['default' => [$script, true]])));
		$this->actAs('owner');
		$id = (string) $this->account->id;
		$result = $this->set(['update' => [$id => ['isEnabled' => false]]]);
		$this->assertReplayComplete();
		$this->assertSame('forbidden', $result['notUpdated'][$id]->type);
	}

	public function testInvalidChanges(): void
	{
		$this->actAs('owner');
		$id = (string) $this->account->id;
		$result = $this->set([
			'create' => ['c1' => ['isEnabled' => true]],
			'destroy' => [$id],
			'update' => [$id => ['isEnabled' => 'yes']],
		]);
		$this->assertSame('singleton', $result['notCreated']['c1']->type);
		$this->assertSame('singleton', $result['notDestroyed'][$id]->type);
		$this->assertSame(['isEnabled'], $result['notUpdated'][$id]->properties);

		$cases = [
			'id' => [['id' => '5'], 'id'],
			'date' => [['fromDate' => '24-12-2026'], 'fromDate'],
			'subject' => [['subject' => "Away\r\nBcc: x@example.com"], 'subject'],
			'textBody' => [['textBody' => ['x']], 'textBody'],
		];
		foreach ($cases as $case => [$patch, $property]) {
			$result = $this->set(['update' => [$id => $patch]]);
			$this->assertSame('invalidProperties', $result['notUpdated'][$id]->type, $case);
			$this->assertSame([$property], $result['notUpdated'][$id]->properties, $case);
		}

		// the period is checked after reading the dates that stay
		$this->serve(self::session(self::list(['default' => [self::AWAY, true]])));
		$result = $this->set(['update' => [$id => ['toDate' => '2026-12-01T00:00:00Z']]]);
		$this->assertReplayComplete();
		$this->assertSame('invalidProperties', $result['notUpdated'][$id]->type);
	}
}
