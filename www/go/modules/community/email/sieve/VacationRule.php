<?php

namespace go\modules\community\email\sieve;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use go\core\sieve\Script;

/**
 * The automatic reply of an account: the rule "Out of office" in the active Sieve script, like the out of office
 * settings of the old sieve module write it
 *
 * ```
 * # rule:[Out of office]
 * if allof (currentdate :value "ge" "date" "2026-12-24", currentdate :value "le" "date" "2027-01-02")
 * {
 * 	vacation :days 3 :addresses ["john@example.com","j.doe@example.com"] :subject "Away" "I am on vacation";
 * }
 * ```
 *
 * The period is in whole days, which the server compares with its own date. A rule without dates has the test "true".
 * A disabled rule is off. The rule is kept last in the script, so filters that stop, like the one for spam, come first.
 *
 * The properties are those of VacationResponse (RFC 8621, section 8): isEnabled, fromDate, toDate, subject and
 * textBody. Sieve sends a plain text reply, so there is no htmlBody.
 */
final class VacationRule
{
	/**
	 * The name of the rule, as the old sieve module uses it
	 */
	const NAME = 'Out of office';

	/**
	 * The number of days before a sender gets the reply again, when the rule doesn't have it yet
	 */
	const DAYS = 3;

	/**
	 * @param array<string, mixed>|null $rule The rule from the script, or null when there is none
	 */
	private function __construct(private ?array $rule)
	{
	}

	/**
	 * The rule of a script
	 */
	public static function fromScript(Script $script): self
	{
		foreach ($script->rules as $rule) {
			if (($rule['name'] ?? null) === self::NAME) {
				return new self($rule);
			}
		}
		return new self(null);
	}

	/**
	 * Whether the script has the rule
	 */
	public function exists(): bool
	{
		return $this->rule !== null;
	}

	/**
	 * Whether the rule can be read and changed here: it's not changed by hand into something else, like a rule with
	 * other tests, and has one vacation action
	 */
	public function isEditable(): bool
	{
		if ($this->rule === null) {
			return true;
		}
		if (isset($this->rule['raw']) || count($this->vacationActions()) !== 1) {
			return false;
		}
		foreach ($this->rule['tests'] as $test) {
			if (self::dateOf($test) === null && !($test['test'] === 'true' && !$test['not'])) {
				return false;
			}
		}
		return count($this->rule['tests']) <= 1 || !empty($this->rule['join']);
	}

	/**
	 * The properties of VacationResponse, with the dates in UTC
	 *
	 * @param DateTimeZone $timeZone The zone of the dates of the rule
	 * @return array{isEnabled: bool, fromDate: ?DateTimeImmutable, toDate: ?DateTimeImmutable, subject: ?string, textBody: ?string}
	 */
	public function toProperties(DateTimeZone $timeZone): array
	{
		$properties = ['isEnabled' => false, 'fromDate' => null, 'toDate' => null, 'subject' => null, 'textBody' => null];
		if ($this->rule === null || isset($this->rule['raw'])) {
			return $properties;
		}
		$properties['isEnabled'] = empty($this->rule['disabled']);
		foreach ($this->rule['tests'] as $test) {
			$date = self::dateOf($test);
			if ($date === null) {
				continue;
			}
			$day = DateTimeImmutable::createFromFormat('!Y-m-d', $date[1], $timeZone);
			if ($day === false) {
				continue;
			}
			$utc = new DateTimeZone('UTC');
			if ($date[0] === 'from') {
				$properties['fromDate'] = $day->setTimezone($utc);
			} else {
				// to the end of the day
				$properties['toDate'] = $day->modify('+1 day')->modify('-1 second')->setTimezone($utc);
			}
		}
		$vacation = $this->vacationActions()[0] ?? null;
		if ($vacation !== null) {
			$properties['subject'] = isset($vacation['subject']) && $vacation['subject'] !== '' ? (string) $vacation['subject'] : null;
			$reason = (string) ($vacation['reason'] ?? '');
			// a multi-line string ends with a line break, which isn't part of the text
			$properties['textBody'] = str_ends_with($reason, "\n") ? substr($reason, 0, -1) : $reason;
		}
		return $properties;
	}

	/**
	 * Change the rule in the script, or add it
	 *
	 * @param array{isEnabled: bool, fromDate: ?DateTimeInterface, toDate: ?DateTimeInterface, subject: ?string, textBody: ?string} $properties
	 * @param DateTimeZone $timeZone The zone of the dates of the rule
	 * @param string[] $addresses The addresses of the account, for a new rule: the server only replies to mail sent to
	 *   one of them
	 * @throws \LogicException When the rule isn't editable
	 */
	public function apply(Script $script, array $properties, DateTimeZone $timeZone, array $addresses): void
	{
		if (!$this->isEditable()) {
			throw new \LogicException("The rule " . self::NAME . " can't be changed here");
		}

		$tests = [];
		if (isset($properties['fromDate'])) {
			$tests[] = ['test' => 'currentdate', 'not' => false, 'type' => 'value-ge', 'part' => 'date', 'arg' => self::day($properties['fromDate'], $timeZone)];
		}
		if (isset($properties['toDate'])) {
			$tests[] = ['test' => 'currentdate', 'not' => false, 'type' => 'value-le', 'part' => 'date', 'arg' => self::day($properties['toDate'], $timeZone)];
		}
		if (!$tests) {
			$tests[] = ['test' => 'true', 'not' => false];
		}

		// keep the other properties of the action, like :from, and the other actions of the rule
		$actions = $this->rule['actions'] ?? [];
		$index = 0;
		foreach ($actions as $i => $action) {
			if ($action['type'] === 'vacation') {
				$index = $i;
			}
		}
		$vacation = $actions[$index] ?? ['type' => 'vacation', 'days' => self::DAYS];
		if (empty($vacation['addresses']) && $addresses) {
			$vacation['addresses'] = count($addresses) === 1 ? reset($addresses) : array_values($addresses);
		}
		if (isset($properties['subject']) && $properties['subject'] !== '') {
			$vacation['subject'] = $properties['subject'];
		} else {
			unset($vacation['subject']);
		}
		// the reason is the text, not a MIME part
		unset($vacation['mime']);
		$vacation['reason'] = (string) ($properties['textBody'] ?? '');
		$actions[$index] = $vacation;

		$rule = [
			'name' => self::NAME,
			'disabled' => !$properties['isEnabled'],
			'join' => count($tests) > 1,
			'tests' => $tests,
			'actions' => array_values($actions),
		];

		// last, so filters that stop come first
		$script->rules = array_values(array_filter($script->rules, fn($other) => ($other['name'] ?? null) !== self::NAME));
		$script->rules[] = $rule;
		$this->rule = $rule;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function vacationActions(): array
	{
		return array_values(array_filter($this->rule['actions'] ?? [], fn($action) => ($action['type'] ?? null) === 'vacation'));
	}

	/**
	 * The start or end of the period in a test
	 *
	 * @param array<string, mixed> $test
	 * @return array{string, string}|null ["from" or "to", "Y-m-d"]
	 */
	private static function dateOf(array $test): ?array
	{
		if ($test['test'] !== 'currentdate' || $test['not'] || ($test['part'] ?? null) !== 'date' || isset($test['zone'])
			|| isset($test['comparator']) || !is_string($test['arg'] ?? null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $test['arg'])) {
			return null;
		}
		return match ($test['type'] ?? null) {
			'value-ge' => ['from', $test['arg']],
			'value-le' => ['to', $test['arg']],
			default => null,
		};
	}

	private static function day(DateTimeInterface $date, DateTimeZone $timeZone): string
	{
		return DateTimeImmutable::createFromInterface($date)->setTimezone($timeZone)->format('Y-m-d');
	}
}
