<?php

namespace go\modules\community\email\controller;

use go\base\mail\imap\ReplayServer;
use go\core\fs\Blob;
use go\core\jmap\exception\InvalidArguments;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\model\SieveScript as SieveScriptModel;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../../../../base/mail/imap/ReplayServer.php';
require_once __DIR__ . '/../../../../base/mail/imap/ImapRecorder.php';

/**
 * SieveScript (RFC 9661): the index follows the ManageSieve server, changes are made there first, and only users who
 * may manage the account reach the filters
 */
class SieveScriptTest extends TestCase
{
	use AccountFixtureTrait;

	const CAPABILITIES = "\"IMPLEMENTATION\" \"Dovecot Pigeonhole\"\r\n\"SIEVE\" \"fileinto vacation\"\r\n\"SASL\" \"PLAIN\"\r\n\"VERSION\" \"1.0\"\r\nOK \"Ready.\"\r\n";

	const FILTERS = "require \"fileinto\";\r\nif header :contains \"subject\" \"invoice\" { fileinto \"Invoices\"; }\r\n";

	private ?ReplayServer $server = null;

	/**
	 * @var string[] Blobs that a test made
	 */
	private array $blobIds = [];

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
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->tearDownAccount();
		foreach (array_unique($this->blobIds) as $blobId) {
			// only when nothing else uses the same content
			$blob = Blob::findById($blobId);
			if ($blob && !$blob->isUsed()) {
				Blob::delete(['id' => $blobId]);
			}
		}
	}

	/**
	 * A ManageSieve session: the greeting, the login, the commands and the logout
	 */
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
	 * The commands of a sync: the list and the content of every script
	 *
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

	/**
	 * Let the account connect to ManageSieve sessions that play these transcripts, one after the other
	 */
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

	private function query(): array
	{
		return (new SieveScript())->query(['filter' => ['emailAccountId' => $this->account->id], 'sort' => [['property' => 'name']]])->getArray();
	}

	private function get(?array $ids = null): array
	{
		return (new SieveScript())->get(['ids' => $ids])->getArray()['list'];
	}

	private function set(array $params): array
	{
		return (new SieveScript())->set($params)->getArrayCopy();
	}

	private function blob(string $content): string
	{
		$blob = Blob::fromString($content);
		$blob->type = 'application/sieve';
		$blob->name = 'test.sieve';
		$this->assertTrue($blob->save());
		$this->blobIds[] = $blob->id;
		return $blob->id;
	}

	public function testQueryReadsTheScriptsFromTheServer(): void
	{
		$this->serve(
			self::session(self::list(['filters' => [self::FILTERS, true], 'old' => ["keep;\r\n", false]])),
			// the next query: "old" was deleted and the filters changed by another program
			self::session(self::list(['filters' => ["keep;\r\n", true]])),
		);

		$this->actAs('owner');
		$ids = $this->query()['ids'];
		$this->assertCount(2, $ids);
		$scripts = array_column($this->get($ids), null, 'name');
		$this->assertTrue($scripts['filters']['isActive']);
		$this->assertFalse($scripts['old']['isActive']);
		$this->assertSame((string) $this->account->id, $scripts['filters']['emailAccountId']);
		$this->blobIds[] = $scripts['filters']['blobId'];
		$this->blobIds[] = $scripts['old']['blobId'];
		$blob = Blob::findReadable($scripts['filters']['blobId']);
		$this->assertNotNull($blob, 'The user may read the content');
		$this->assertSame(self::FILTERS, $blob->getFile()->getContents());

		$state = (new SieveScript())->get(['ids' => []])->getArray()['state'];
		$this->assertSame([(string) $scripts['filters']['id']], $this->query()['ids']);
		$changes = (new SieveScript())->changes(['sinceState' => $state])->getArray();
		$this->assertSame([(string) $scripts['filters']['id']], array_map('strval', $changes['updated']));
		$this->assertSame([(string) $scripts['old']['id']], array_map('strval', $changes['destroyed']));
		$this->assertReplayComplete();
	}

	/**
	 * Filters are account settings: users without manage permission don't reach them, and nothing connects
	 */
	public function testOnlyManagersReachTheFilters(): void
	{
		$this->serve(self::session(self::list(['filters' => [self::FILTERS, true]])));
		$this->actAs('owner');
		$id = $this->query()['ids'][0];
		$this->blobIds[] = SieveScriptModel::findById($id)->getBlobId();
		$this->assertReplayComplete();

		foreach (['writer', 'reader', 'stranger'] as $role) {
			$this->actAs($role);
			try {
				$this->query();
				$this->fail($role . ' may query the filters');
			} catch (InvalidArguments) {
			}
			$this->assertSame([], $this->get([$id]), $role . ' may read the filters');
			$this->assertSame([], $this->get(), $role . ' may read the filters');
			$result = $this->set(['destroy' => [$id]]);
			$this->assertSame('notFound', $result['notDestroyed'][$id]->type);
			$result = $this->set(['create' => ['c1' => ['emailAccountId' => $this->account->id, 'name' => 'x', 'blobId' => $this->blob("keep;")]]]);
			$this->assertContains($result['notCreated']['c1']->type, ['forbidden', 'invalidProperties']);

			$this->assertNull(Blob::findReadable(SieveScriptModel::findById($id)->getBlobId()), $role . ' may read the content');
		}
	}

	public function testCreateAndActivate(): void
	{
		$this->serve(
			self::session(
				self::command('LISTSCRIPTS', "OK\r\n"),
				self::command("PUTSCRIPT \"filters\" {" . strlen(self::FILTERS) . "+}\r\n" . self::FILTERS),
				self::list(['filters' => [self::FILTERS, false]]),
				self::command('SETACTIVE "filters"'),
				self::list(['filters' => [self::FILTERS, true]]),
			),
		);

		$this->actAs('owner');
		$result = $this->set([
			'create' => ['c1' => ['emailAccountId' => $this->account->id, 'name' => 'filters', 'blobId' => $this->blob(self::FILTERS)]],
			'onSuccessActivateScript' => '#c1',
		]);
		$this->assertReplayComplete();

		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		$id = $result['created']['c1']['id'];
		$this->assertTrue(SieveScriptModel::findById($id)->getIsActive());
	}

	public function testInvalidScript(): void
	{
		$script = "fileinot \"x\";\r\n";
		$this->serve(self::session(
			self::command('LISTSCRIPTS', "OK\r\n"),
			self::command("PUTSCRIPT \"broken\" {" . strlen($script) . "+}\r\n" . $script, "NO \"line 1: error: unknown command 'fileinot'.\"\r\n"),
			self::list([]),
		));

		$this->actAs('owner');
		$result = $this->set([
			'create' => ['c1' => ['emailAccountId' => $this->account->id, 'name' => 'broken', 'blobId' => $this->blob($script)]],
			// not activated when a change failed
			'onSuccessActivateScript' => '#c1',
		]);
		$this->assertReplayComplete();

		$this->assertSame('invalidSieve', $result['notCreated']['c1']->type);
		$this->assertStringContainsString('fileinot', $result['notCreated']['c1']->description);
	}

	public function testPropertiesThatCanNotBeSet(): void
	{
		$this->actAs('owner');
		$result = $this->set(['create' => [
			'active' => ['emailAccountId' => $this->account->id, 'name' => 'x', 'blobId' => $this->blob("keep;"), 'isActive' => true],
			'name' => ['emailAccountId' => $this->account->id, 'name' => "x\r\nLOGOUT", 'blobId' => $this->blob("keep;")],
			'blob' => ['emailAccountId' => $this->account->id, 'name' => 'x'],
		]]);
		$this->assertSame(['isActive'], $result['notCreated']['active']->properties);
		$this->assertSame(['name'], $result['notCreated']['name']->properties);
		$this->assertSame(['blobId'], $result['notCreated']['blob']->properties);
	}

	public function testRenameReplaceAndDestroy(): void
	{
		$this->serve(
			self::session(self::list(['filters' => ["keep;\r\n", true], 'old' => ["keep;\r\n", false]])),
			self::session(
				self::command("PUTSCRIPT \"filters\" {" . strlen(self::FILTERS) . "+}\r\n" . self::FILTERS),
				self::command('RENAMESCRIPT "filters" "mail filters"'),
				self::command('DELETESCRIPT "old"'),
				self::list(['mail filters' => [self::FILTERS, true]]),
			),
		);

		$this->actAs('owner');
		$ids = $this->query()['ids'];
		$scripts = array_column($this->get($ids), null, 'name');
		$this->blobIds[] = $scripts['filters']['blobId'];

		$result = $this->set([
			'update' => [$scripts['filters']['id'] => ['name' => 'mail filters', 'blobId' => $this->blob(self::FILTERS)]],
			'destroy' => [$scripts['old']['id']],
		]);
		$this->assertReplayComplete();

		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		$this->assertNull($result['notDestroyed']);
		$script = SieveScriptModel::findById($scripts['filters']['id']);
		$this->assertSame('mail filters', $script->getName(), 'The renamed script keeps its ID');
		$this->assertSame(sha1(self::FILTERS), $script->getBlobId());
		$this->assertNull(SieveScriptModel::findById($scripts['old']['id']));

		// the active script can't be deleted, without asking the server
		$result = $this->set(['destroy' => [$script->id]]);
		$this->assertSame('sieveIsActive', $result['notDestroyed'][$script->id]->type);
	}

	public function testValidate(): void
	{
		$this->serve(self::session(self::command("CHECKSCRIPT {6+}\r\nkeep;\n", "NO \"line 1: error\"\r\n")));

		$this->actAs('owner');
		$result = (new SieveScript())->validate(['emailAccountId' => $this->account->id, 'blobId' => $this->blob("keep;\n")])->getArrayCopy();
		$this->assertReplayComplete();
		$this->assertSame('invalidSieve', $result['error']->type);

		$this->actAs('writer');
		$this->expectException(InvalidArguments::class);
		(new SieveScript())->validate(['emailAccountId' => $this->account->id, 'blobId' => $this->blob("keep;\n")]);
	}
	public function testGetRules(): void
	{
		$script = "require [\"fileinto\"];\n# rule:[Invoices]\nif header :contains \"subject\" \"invoice\"\n{\n\tfileinto \"Invoices\";\n}\n# rule:[Odd]\nif true { addheader \"X\" \"y\"; }\n";
		$this->serve(self::session(self::list(['other' => ["keep;\r\n", false], 'default' => [$script, true]])));

		$this->actAs('owner');
		$result = (new SieveScript())->getRules(['emailAccountId' => $this->account->id])->getArrayCopy();
		$this->assertReplayComplete();
		$this->blobIds[] = $result['blobId'];

		$this->assertSame('default', $result['scriptName']);
		$this->assertSame(sha1($script), $result['blobId']);
		$this->assertSame(['fileinto', 'vacation'], $result['extensions']);
		$this->assertSame([
			['name' => 'Invoices', 'disabled' => false, 'join' => false, 'tests' => [['test' => 'header', 'not' => false, 'type' => 'contains', 'arg1' => 'subject', 'arg2' => 'invoice']], 'actions' => [['type' => 'fileinto', 'target' => 'Invoices']]],
			['name' => 'Odd', 'raw' => 'if true { addheader "X" "y"; }'],
		], $result['rules']);
	}

	public function testSetRules(): void
	{
		$old = "require [\"fileinto\"];\n# rule:[Spam]\nif header :contains \"X-Spam-Flag\" \"YES\"\n{\n\tfileinto \"Spam\";\n}\n";
		$new = "require [\"fileinto\"];\n# rule:[Spam]\nif false # header :contains \"X-Spam-Flag\" \"YES\"\n{\n\tfileinto \"Spam\";\n}\n# rule:[Odd]\nif true { addheader \"X\" \"y\"; }\n";
		$this->serve(self::session(
			self::list(['default' => [$old, true]]),
			self::command("PUTSCRIPT \"default\" {" . strlen($new) . "+}\r\n" . $new),
			self::list(['default' => [$new, true]]),
		));

		$this->actAs('owner');
		$result = (new SieveScript())->setRules([
			'emailAccountId' => $this->account->id,
			'ifInBlobId' => sha1($old),
			'rules' => [
				['name' => 'Spam', 'disabled' => true, 'join' => false, 'tests' => [['test' => 'header', 'not' => false, 'type' => 'contains', 'arg1' => 'X-Spam-Flag', 'arg2' => 'YES']], 'actions' => [['type' => 'fileinto', 'target' => 'Spam']]],
				['name' => 'Odd', 'raw' => 'if true { addheader "X" "y"; }'],
			],
		])->getArrayCopy();
		$this->assertReplayComplete();
		$this->blobIds[] = sha1($old);
		$this->blobIds[] = sha1($new);

		$this->assertNull($result['error']);
		$this->assertSame(sha1($new), $result['blobId']);
		$this->assertTrue($result['rules'][0]['disabled']);
		$this->assertFalse(\go\modules\community\email\model\VacationResponse::findById($this->account->id)->getIsEnabled(), 'The automatic reply follows the script');
	}

	/**
	 * Without an active script, a new one is made and activated
	 */
	public function testSetRulesWithoutAScript(): void
	{
		$new = "# rule:[All]\nkeep;\n";
		$this->serve(self::session(
			self::list([]),
			self::command("PUTSCRIPT \"default\" {" . strlen($new) . "+}\r\n" . $new),
			self::command('SETACTIVE "default"'),
			self::list(['default' => [$new, true]]),
		));
		$this->actAs('owner');
		$result = (new SieveScript())->setRules(['emailAccountId' => $this->account->id, 'ifInBlobId' => null, 'rules' => [['name' => 'All', 'actions' => [['type' => 'keep']]]]])->getArrayCopy();
		$this->assertReplayComplete();
		$this->blobIds[] = sha1($new);
		$this->assertNull($result['error']);
		$this->assertSame('default', $result['scriptName']);
	}

	public function testSetRulesRefusesAChangedScript(): void
	{
		$this->serve(self::session(self::list(['default' => ["keep;\n", true]])));
		$this->actAs('owner');
		try {
			(new SieveScript())->setRules(['emailAccountId' => $this->account->id, 'ifInBlobId' => sha1("discard;\n"), 'rules' => []]);
			$this->fail('A changed script was overwritten');
		} catch (\go\core\jmap\exception\StateMismatch) {
		}
		$this->assertReplayComplete();
		$this->blobIds[] = sha1("keep;\n");
	}

	public function testSetRulesErrors(): void
	{
		$script = "keep;\n";
		$invalid = "require [\"fileinto\"];\n# rule:[Broken]\nif true\n{\n\tfileinto \"x\";\n}\n";
		$this->serve(
			// a value that can't be written: nothing is sent
			self::session(self::list(['default' => [$script, true]])),
			// the server refuses the script
			self::session(
				self::list(['default' => [$script, true]]),
				self::command("PUTSCRIPT \"default\" {" . strlen($invalid) . "+}\r\n" . $invalid, "NO \"line 5: error: unknown mailbox\"\r\n"),
			),
		);
		$this->actAs('owner');
		$id = $this->account->id;
		$this->blobIds[] = sha1($script);

		$result = (new SieveScript())->setRules(['emailAccountId' => $id, 'rules' => [['name' => "x\nredirect \"evil@example.com\";", 'actions' => [['type' => 'keep']]]]])->getArrayCopy();
		$this->assertSame('invalidProperties', $result['error']->type);

		$result = (new SieveScript())->setRules(['emailAccountId' => $id, 'rules' => [['name' => 'Broken', 'disabled' => false, 'join' => false, 'tests' => [['test' => 'true', 'not' => false]], 'actions' => [['type' => 'fileinto', 'target' => 'x']]]]])->getArrayCopy();
		$this->assertReplayComplete();
		$this->assertSame('invalidSieve', $result['error']->type);
		$this->assertStringContainsString('unknown mailbox', $result['error']->description);
		$this->assertSame('Broken', $result['rules'][0]['name'], 'The rules of the client come back, to correct them');
	}

	public function testOnlyManagersReachTheRules(): void
	{
		foreach (['writer', 'reader', 'stranger'] as $role) {
			$this->actAs($role);
			foreach (['getRules', 'setRules'] as $method) {
				try {
					(new SieveScript())->$method(['emailAccountId' => $this->account->id, 'rules' => []]);
					$this->fail($role . ' may call ' . $method);
				} catch (InvalidArguments) {
				}
			}
		}
	}
}
