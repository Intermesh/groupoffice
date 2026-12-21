<?php

namespace go\core\sieve;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Filter scripts in the format of Roundcube and the old sieve module: what the editor can show becomes rules, the rest
 * stays as it was, and nothing that a rule contains can add commands to the script
 */
class ScriptTest extends TestCase
{
	/**
	 * The default script of a GroupOffice account, as the old sieve module writes it
	 */
	const DEFAULT_SCRIPT = <<<'SIEVE'
require ["date","fileinto","imap4flags","include","relational","vacation"];
# rule:[includeGlobal]
if false # true
{
	include :global "default";
}
# rule:[Standard vacation rule]
if false # true
{
	vacation :days 3 :addresses "olivia@lakeside.example" "I am on vacation";
	stop;
}
# rule:[Spam]
if header :contains "X-Spam-Flag" "YES"
{
	setflag "\\Seen";
	fileinto "Spam";
	stop;
}
# rule:[Out of office]
if false # allof (currentdate :value "ge" "date" "2026-12-16", currentdate :value "le" "date" "2026-12-16")
{
	vacation :days 3 :addresses ["olivia@lakeside.example","info@lakeside.example"] :subject "Away" "I am on vacation";
}

SIEVE;

	private static function rule(array $override = []): array
	{
		return array_replace([
			'name' => 'My rule',
			'disabled' => false,
			'join' => false,
			'tests' => [['test' => 'header', 'not' => false, 'type' => 'contains', 'arg1' => 'Subject', 'arg2' => 'hello']],
			'actions' => [['type' => 'fileinto', 'target' => 'INBOX/Hello']],
		], $override);
	}

	private static function text(array ...$rules): string
	{
		$script = new Script();
		$script->rules = $rules;
		return $script->toString();
	}

	public function testDefaultScript(): void
	{
		$script = Script::parse(self::DEFAULT_SCRIPT);

		$this->assertSame(['includeGlobal', 'Standard vacation rule', 'Spam', 'Out of office'], array_column($script->rules, 'name'));
		$this->assertSame([], array_filter($script->rules, fn($rule) => isset($rule['raw'])), 'The editor can show every rule');

		$vacation = $script->rules[1];
		$this->assertTrue($vacation['disabled']);
		$this->assertSame([['test' => 'true', 'not' => false]], $vacation['tests']);
		$this->assertSame(['type' => 'vacation', 'days' => 3, 'addresses' => 'olivia@lakeside.example', 'reason' => 'I am on vacation'], $vacation['actions'][0]);

		$spam = $script->rules[2];
		$this->assertFalse($spam['disabled']);
		$this->assertSame(['test' => 'header', 'not' => false, 'type' => 'contains', 'arg1' => 'X-Spam-Flag', 'arg2' => 'YES'], $spam['tests'][0]);
		$this->assertSame(['type' => 'setflag', 'target' => '\\Seen'], $spam['actions'][0]);

		$outOfOffice = $script->rules[3];
		$this->assertTrue($outOfOffice['join']);
		$this->assertSame(['test' => 'currentdate', 'not' => false, 'type' => 'value-ge', 'part' => 'date', 'arg' => '2026-12-16'], $outOfOffice['tests'][0]);
		$this->assertSame(['olivia@lakeside.example', 'info@lakeside.example'], $outOfOffice['actions'][0]['addresses']);

		$this->assertSame(str_replace('["olivia@lakeside.example","info@lakeside.example"]', '["olivia@lakeside.example", "info@lakeside.example"]', self::DEFAULT_SCRIPT), $script->toString(), 'The script is written as it was');
	}

	/**
	 * The editor of the old sieve module writes the same format
	 */
	public function testScriptOfTheOldModule(): void
	{
		if (!\GO::modules()->isInstalled('sieve')) {
			$this->markTestSkipped('The old sieve module is required');
		}
		// loads the file with go_sieve_script too
		$sieve = new \GO\Sieve\Util\Sieve();
		$old = new \GO\Sieve\Util\go_sieve_script('', ['fileinto', 'vacation', 'imap4flags', 'body', 'copy', 'date', 'relational', 'regex', 'reject', 'subaddress', 'index'], $sieve);
		$old->add_rule([
			'name' => 'Everything', 'disabled' => false, 'join' => true,
			'tests' => [
				['test' => 'header', 'not' => true, 'type' => 'regex', 'arg1' => ['Subject', 'X-Subject'], 'arg2' => 'a.*b'],
				['test' => 'address', 'not' => false, 'type' => 'is', 'part' => 'domain', 'arg1' => 'From', 'arg2' => 'example.com'],
				['test' => 'size', 'not' => false, 'type' => 'over', 'arg' => '10M'],
				['test' => 'body', 'not' => false, 'type' => 'contains', 'arg' => 'invoice'],
				['test' => 'exists', 'not' => false, 'arg' => 'X-Spam'],
			],
			'actions' => [
				['type' => 'fileinto', 'target' => 'INBOX/Copies', 'copy' => true],
				['type' => 'redirect', 'target' => 'archive@example.com'],
				['type' => 'addflag', 'target' => '\\Flagged'],
				['type' => 'reject', 'target' => 'No thanks'],
				['type' => 'stop'],
			],
		]);
		$old->add_rule(['name' => 'Off', 'disabled' => true, 'join' => false, 'tests' => [['test' => 'header', 'not' => false, 'type' => 'contains', 'arg1' => 'Subject', 'arg2' => 'x']], 'actions' => [['type' => 'discard']]]);
		$text = $old->as_text();

		$script = Script::parse($text);
		$this->assertCount(2, $script->rules);
		$this->assertArrayNotHasKey('raw', $script->rules[0], $text);
		$this->assertArrayNotHasKey('raw', $script->rules[1], $text);
		$tests = $script->rules[0]['tests'];
		$this->assertSame(['Subject', 'X-Subject'], $tests[0]['arg1']);
		$this->assertTrue($tests[0]['not']);
		$this->assertSame('domain', $tests[1]['part']);
		$this->assertSame(['test' => 'size', 'not' => false, 'type' => 'over', 'arg' => '10M'], $tests[2]);
		$this->assertSame('text', $tests[3]['part'], 'The old module adds :text to body :contains');
		$this->assertSame(['type' => 'fileinto', 'copy' => true, 'target' => 'INBOX/Copies'], $script->rules[0]['actions'][0]);
		$this->assertTrue($script->rules[1]['disabled']);

		// and the old module reads what this writes
		$read = (new \GO\Sieve\Util\go_sieve_script($script->toString(), [], $sieve))->as_array();
		$this->assertSame('Everything', $read[0]['name']);
		$this->assertSame(['Subject', 'X-Subject'], $read[0]['tests'][0]['arg1']);
		$this->assertTrue($read[1]['disabled']);
	}

	public static function raw(): array
	{
		return [
			'elsif' => ["if header :is \"x\" \"1\" { keep; } elsif true { stop; } else { discard; }"],
			'unknown action' => ["if true { addheader \"X\" \"y\"; }"],
			'unknown test' => ["if spamtest :value \"ge\" \"5\" { discard; }"],
			'unknown tag' => ["if true { keep :flags \"\\\\Seen\"; }"],
			'nested anyof' => ["if anyof (allof (true, true), true) { keep; }"],
			'comment inside' => ["if true\n{\n\t# keep it\n\tkeep;\n}"],
			'nested if' => ["if true { if false { keep; } }"],
			'tag given twice' => ["if header :contains :is \"a\" \"b\" { keep; }"],
			'comparator on size' => ["if size :comparator \"i;octet\" :over 1 { keep; }"],
			'multi-line test value' => ["if header :is \"x\" text:\nline\n.\n{ keep; }"],
			'disabled with a remark' => ["if false # switched off by the admin\n{\n\tkeep;\n}"],
		];
	}

	/**
	 * What the editor can't show stays as it was, with the name of the rule
	 */
	#[DataProvider('raw')]
	public function testRulesTheEditorCanNotShowStayAsTheyWere(string $rule): void
	{
		$text = "require [\"editheader\",\"spamtest\"];\n# rule:[Kept]\n" . $rule . "\n# rule:[Spam]\nif header :contains \"X-Spam-Flag\" \"YES\"\n{\n\tfileinto \"Spam\";\n}\n";
		$script = Script::parse($text);

		$this->assertSame(['name' => 'Kept', 'raw' => $rule], $script->rules[0]);
		$this->assertArrayNotHasKey('raw', $script->rules[1]);
		$this->assertSame(
			"require [\"editheader\",\"fileinto\",\"spamtest\"];\n# rule:[Kept]\n" . $rule . "\n# rule:[Spam]\nif header :contains \"X-Spam-Flag\" \"YES\"\n{\n\tfileinto \"Spam\";\n}\n",
			$script->toString(),
			'The extensions of the script stay, for the raw rule'
		);
	}

	public function testCommentsBetweenRulesStay(): void
	{
		$text = "# Made by hand\n\nkeep;\n# the next one matters\ndiscard;\n# the end\n";
		$script = Script::parse($text);
		$this->assertSame('# Made by hand', $script->prefix);
		$this->assertSame(['name' => null, 'disabled' => false, 'join' => false, 'tests' => [], 'actions' => [['type' => 'keep']]], $script->rules[0]);
		$this->assertSame(['name' => null, 'raw' => "# the next one matters\ndiscard;"], $script->rules[1]);
		$this->assertSame(['name' => null, 'raw' => '# the end'], $script->rules[2]);
		$this->assertSame("# Made by hand\n\nkeep;\n# the next one matters\ndiscard;\n# the end\n", $script->toString());
	}

	public function testInvalidScriptStaysAsItWas(): void
	{
		$text = "require \"fileinto\";\nif header :contains \"subject\" \"x\" { fileinto \"A\" }\n";
		$script = Script::parse($text);
		$this->assertSame([['name' => null, 'raw' => rtrim($text)]], $script->rules);
		$this->assertSame($text, $script->toString());
	}

	public function testRequireFollowsTheRules(): void
	{
		$script = Script::parse(self::DEFAULT_SCRIPT);
		$script->rules = [$script->rules[2]];
		$this->assertStringStartsWith("require [\"fileinto\",\"imap4flags\"];\n", $script->toString(), 'Extensions that no rule uses anymore are gone');

		$this->assertSame('', self::text(), 'An empty script');
		$this->assertStringStartsWith(
			"require [\"body\",\"copy\",\"envelope\",\"fileinto\",\"index\",\"mailbox\",\"regex\",\"relational\",\"subaddress\"];\n",
			self::text(self::rule([
				'tests' => [
					['test' => 'header', 'not' => false, 'type' => 'count-gt', 'arg1' => 'To', 'arg2' => '5', 'index' => 1],
					['test' => 'envelope', 'not' => false, 'type' => 'regex', 'part' => 'user', 'arg1' => 'from', 'arg2' => 'x'],
					['test' => 'body', 'not' => false, 'type' => 'contains', 'arg' => 'y'],
				],
				'actions' => [['type' => 'fileinto', 'target' => 'A', 'copy' => true, 'create' => true]],
			]))
		);
	}

	public function testValuesSurviveWritingAndReading(): void
	{
		$reason = "I'm away.\n.\nA line with a dot\n..and two\nBack on \"Monday\" \\o/\n";
		$text = self::text(self::rule([
			'name' => 'Away [until] Monday',
			'tests' => [['test' => 'header', 'not' => false, 'type' => 'is', 'arg1' => ['Subject', 'X-"Odd"'], 'arg2' => 'a "quoted" \\ value']],
			'actions' => [
				['type' => 'fileinto', 'target' => 'INBOX/With "quote"'],
				['type' => 'vacation', 'days' => 3, 'addresses' => ['a@example.com', 'b@example.com'], 'subject' => 'Away "now"', 'from' => 'me@example.com', 'mime' => true, 'reason' => $reason],
			],
		]));

		$rule = Script::parse($text)->rules[0];
		$this->assertSame('Away [until] Monday', $rule['name']);
		$this->assertSame(['Subject', 'X-"Odd"'], $rule['tests'][0]['arg1']);
		$this->assertSame('a "quoted" \\ value', $rule['tests'][0]['arg2']);
		$this->assertSame('INBOX/With "quote"', $rule['actions'][0]['target']);
		$this->assertSame(['type' => 'vacation', 'mime' => true, 'days' => 3, 'addresses' => ['a@example.com', 'b@example.com'], 'subject' => 'Away "now"', 'from' => 'me@example.com', 'reason' => $reason], $rule['actions'][1]);
	}

	public static function injected(): array
	{
		$redirect = "\nredirect \"evil@example.com\";\n";
		return [
			'line break in the name' => [['name' => "x]" . $redirect . "# rule:[y"]],
			'line break in a test of a disabled rule' => [['disabled' => true, 'tests' => [['test' => 'header', 'not' => false, 'type' => 'contains', 'arg1' => 'Subject', 'arg2' => "x\n{ }" . $redirect . "if false /*"]]]],
			'line break in a test' => [['tests' => [['test' => 'exists', 'not' => false, 'arg' => "X" . $redirect]]]],
			'match type' => [['tests' => [['test' => 'header', 'not' => false, 'type' => 'is "a" "b" { redirect "evil@example.com"; } if header :contains', 'arg1' => 'a', 'arg2' => 'b']]]],
			'address part' => [['tests' => [['test' => 'address', 'not' => false, 'type' => 'is', 'part' => 'domain "a" "b" { redirect "evil@example.com"; } if address :all', 'arg1' => 'From', 'arg2' => 'x']]]],
			'size' => [['tests' => [['test' => 'size', 'not' => false, 'type' => 'over', 'arg' => '1 { redirect "evil@example.com"; } if size :over 1']]]],
			'index' => [['tests' => [['test' => 'header', 'not' => false, 'type' => 'is', 'index' => '1 :last "a" "b" { redirect "evil@example.com"; } if header', 'arg1' => 'a', 'arg2' => 'b']]]],
			'days' => [['actions' => [['type' => 'vacation', 'days' => '3 "x"; redirect "evil@example.com"; vacation', 'reason' => 'x']]]],
			'unknown test' => [['tests' => [['test' => 'true { redirect "evil@example.com"; } if true', 'not' => false]]]],
			'unknown action' => [['actions' => [['type' => 'redirect "evil@example.com"; keep', 'target' => 'x']]]],
		];
	}

	/**
	 * A value can't end a string, comment or command and add one of its own
	 */
	#[DataProvider('injected')]
	public function testValuesCanNotAddCommands(array $override): void
	{
		try {
			$text = self::text(self::rule($override));
		} catch (\InvalidArgumentException) {
			$this->addToAssertionCount(1);
			return;
		}
		$this->assertStringNotContainsString("\nredirect", $text);
		foreach (Script::parse($text)->rules as $rule) {
			foreach ($rule['actions'] ?? [] as $action) {
				$this->assertNotSame('redirect', $action['type'], "A command was added:\n" . $text);
			}
			$this->assertArrayNotHasKey('raw', $rule, "A command was added:\n" . $text);
		}
	}

	public function testQuotedValuesAreEscaped(): void
	{
		$text = self::text(self::rule([
			'tests' => [['test' => 'header', 'not' => false, 'type' => 'contains', 'arg1' => 'Subject', 'arg2' => 'x" "y" { redirect "evil@example.com"; } if header :contains "a']],
			'actions' => [['type' => 'fileinto', 'target' => 'x"; redirect "evil@example.com"; #'], ['type' => 'keep', 'redirect "evil@example.com"; keep' => true]],
		]));
		$rule = Script::parse($text)->rules[0];
		$this->assertSame(['fileinto', 'keep'], array_column($rule['actions'], 'type'), $text);
		$this->assertSame('x"; redirect "evil@example.com"; #', $rule['actions'][0]['target']);
	}

	/**
	 * A renamed mailbox: the rules that file into it, or into a mailbox in it, follow; similar names and raw rules don't
	 */
	public function testRenameMailbox(): void
	{
		$text = "require [\"copy\",\"fileinto\"];\n"
			. "# rule:[a]\nif header :contains \"subject\" \"a\"\n{\n\tfileinto \"Projects\";\n}\n"
			. "# rule:[b]\nif header :contains \"subject\" \"b\"\n{\n\tfileinto :copy \"Projects/2026\";\n\tstop;\n}\n"
			. "# rule:[c]\nif header :contains \"subject\" \"c\"\n{\n\tfileinto \"Projects old\";\n\tredirect \"Projects\";\n}\n"
			. "# rule:[raw]\nif header :is \"x\" \"1\" { fileinto \"Projects\"; } elsif true { keep; }\n";
		$script = Script::parse($text);

		$this->assertTrue($script->renameMailbox('Projects', 'Work', '/'));
		$actions = array_map(fn(array $rule) => $rule['actions'] ?? $rule['raw'], $script->rules);
		$this->assertSame('Work', $actions[0][0]['target']);
		$this->assertSame('Work/2026', $actions[1][0]['target']);
		$this->assertTrue($actions[1][0]['copy']);
		$this->assertSame('Projects old', $actions[2][0]['target'], 'Another mailbox that starts with the name');
		$this->assertSame('Projects', $actions[2][1]['target'], 'A redirect to an address');
		$this->assertStringContainsString('fileinto "Projects"', $actions[3], 'A raw rule');
		$this->assertStringContainsString('fileinto "Work";', $script->toString());

		$this->assertFalse(Script::parse($text)->renameMailbox('Other', 'Work', '/'));

		// without a hierarchy, "Projects/2026" is another mailbox
		$flat = Script::parse($text);
		$this->assertTrue($flat->renameMailbox('Projects', 'Work', ''));
		$this->assertSame('Projects/2026', $flat->rules[1]['actions'][0]['target']);
	}
}
