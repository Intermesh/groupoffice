<?php

namespace go\modules\community\email\sieve;

use DateTimeImmutable;
use DateTimeZone;
use go\core\sieve\Script;
use PHPUnit\Framework\TestCase;

/**
 * The automatic reply is the rule "Out of office" of the old sieve module, with its period in whole days
 */
class VacationRuleTest extends TestCase
{
	const SCRIPT = <<<'SIEVE'
require ["date","fileinto","imap4flags","relational","vacation"];
# rule:[Standard vacation rule]
if false # true
{
	vacation :days 3 :addresses "olivia@lakeside.example" "I am on vacation";
	stop;
}
# rule:[Out of office]
if allof (currentdate :value "ge" "date" "2026-12-24", currentdate :value "le" "date" "2027-01-02")
{
	vacation :days 5 :addresses ["olivia@lakeside.example","info@lakeside.example"] :subject "Away" :from "olivia@lakeside.example" "Back on the 3rd";
}
# rule:[Spam]
if header :contains "X-Spam-Flag" "YES"
{
	fileinto "Spam";
	stop;
}

SIEVE;

	private static function zone(): DateTimeZone
	{
		return new DateTimeZone('Europe/Amsterdam');
	}

	private static function utc(string $date): DateTimeImmutable
	{
		return new DateTimeImmutable($date, new DateTimeZone('UTC'));
	}

	public function testReadsTheRuleOfTheOldModule(): void
	{
		$rule = VacationRule::fromScript(Script::parse(self::SCRIPT));
		$this->assertTrue($rule->exists());
		$this->assertTrue($rule->isEditable());

		$properties = $rule->toProperties(self::zone());
		$this->assertTrue($properties['isEnabled']);
		$this->assertEquals(self::utc('2026-12-23 23:00:00'), $properties['fromDate'], 'The start of the first day in the time zone');
		$this->assertEquals(self::utc('2027-01-02 22:59:59'), $properties['toDate'], 'The end of the last day in the time zone');
		$this->assertSame('Away', $properties['subject']);
		$this->assertSame('Back on the 3rd', $properties['textBody']);
	}

	public function testNoRule(): void
	{
		$rule = VacationRule::fromScript(Script::parse("# rule:[Spam]\nif true\n{\n\tkeep;\n}\n"));
		$this->assertFalse($rule->exists());
		$this->assertTrue($rule->isEditable());
		$this->assertSame(['isEnabled' => false, 'fromDate' => null, 'toDate' => null, 'subject' => null, 'textBody' => null], $rule->toProperties(self::zone()));
	}

	/**
	 * A change keeps the other properties of the action and moves the rule to the end, like the old module does
	 */
	public function testChangeKeepsTheRestOfTheRule(): void
	{
		$script = Script::parse(self::SCRIPT);
		VacationRule::fromScript($script)->apply($script, [
			'isEnabled' => false,
			'fromDate' => self::utc('2027-02-01 08:00:00'),
			'toDate' => null,
			'subject' => null,
			'textBody' => "Skiing.\n.\nBack soon",
		], self::zone(), ['other@example.com']);

		$this->assertSame(['Standard vacation rule', 'Spam', 'Out of office'], array_column($script->rules, 'name'));
		$this->assertStringEndsWith(<<<'SIEVE'
# rule:[Out of office]
if false # currentdate :value "ge" "date" "2027-02-01"
{
	vacation :days 5 :addresses ["olivia@lakeside.example", "info@lakeside.example"] :from "olivia@lakeside.example" text:
Skiing.
..
Back soon
.
;
}

SIEVE, $script->toString());

		$again = VacationRule::fromScript(Script::parse($script->toString()))->toProperties(self::zone());
		$this->assertFalse($again['isEnabled']);
		$this->assertEquals(self::utc('2027-01-31 23:00:00'), $again['fromDate']);
		$this->assertNull($again['toDate']);
		$this->assertNull($again['subject']);
		$this->assertSame("Skiing.\n.\nBack soon", $again['textBody'], 'The text comes back as it was');
	}

	public function testNewRule(): void
	{
		$script = Script::parse("require [\"fileinto\"];\n# rule:[Spam]\nif header :contains \"X-Spam-Flag\" \"YES\"\n{\n\tfileinto \"Spam\";\n\tstop;\n}\n");
		VacationRule::fromScript($script)->apply($script, [
			'isEnabled' => true, 'fromDate' => null, 'toDate' => null, 'subject' => 'Away', 'textBody' => 'Gone fishing',
		], self::zone(), ['john@example.com', 'j.doe@example.com']);

		$this->assertSame(<<<'SIEVE'
require ["fileinto","vacation"];
# rule:[Spam]
if header :contains "X-Spam-Flag" "YES"
{
	fileinto "Spam";
	stop;
}
# rule:[Out of office]
if true
{
	vacation :days 3 :addresses ["john@example.com", "j.doe@example.com"] :subject "Away" "Gone fishing";
}

SIEVE, $script->toString());
	}

	/**
	 * A rule that was changed by hand into something else isn't overwritten
	 */
	public function testRuleChangedByHandIsNotEditable(): void
	{
		$rules = [
			'other test' => "if header :contains \"to\" \"me\" { vacation \"x\"; }",
			'raw' => "if true { vacation \"x\"; } else { keep; }",
			'no vacation' => "if true { keep; }",
			'two vacations' => "if true { vacation \"x\"; vacation :handle \"b\" \"y\"; }",
			'zone' => "if currentdate :zone \"+0100\" :value \"ge\" \"date\" \"2027-01-01\" { vacation \"x\"; }",
			'anyof' => "if anyof (currentdate :value \"ge\" \"date\" \"2027-01-01\", currentdate :value \"le\" \"date\" \"2027-01-02\") { vacation \"x\"; }",
		];
		foreach ($rules as $case => $text) {
			$script = Script::parse("require [\"date\",\"relational\",\"vacation\"];\n# rule:[Out of office]\n" . $text . "\n");
			$rule = VacationRule::fromScript($script);
			$this->assertFalse($rule->isEditable(), $case);
			try {
				$rule->apply($script, ['isEnabled' => false, 'fromDate' => null, 'toDate' => null, 'subject' => null, 'textBody' => 'y'], self::zone(), []);
				$this->fail($case . ' was changed');
			} catch (\LogicException) {
			}
		}
	}
}
