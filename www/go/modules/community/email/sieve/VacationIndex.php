<?php

namespace go\modules\community\email\sieve;

use DateTimeZone;
use go\core\orm\EntityType;
use go\core\sieve\Script;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\VacationResponse;

/**
 * The automatic reply of an account: reads the rule of {@see VacationRule} from the active script into
 * {@see VacationResponse}, and writes changes into the script
 *
 * The dates of the rule are days in the time zone of the owner of the account.
 */
class VacationIndex
{
	/**
	 * The name of a new script, when the account has no active script yet, as the old sieve module names it
	 */
	const SCRIPT_NAME = 'default';

	public function __construct(private readonly EmailAccount $account, private readonly ScriptIndex $scripts)
	{
	}

	/**
	 * Make the reply match the active script on the server
	 *
	 * @throws \Exception When the server can't be reached or refuses a command
	 */
	public function sync(): VacationResponse
	{
		[, $script] = $this->activeScript($this->scripts->sync());
		return $this->store(VacationRule::fromScript($script ?? new Script())->toProperties($this->timeZone()));
	}

	/**
	 * Change the reply in the active script, which is created when there is none
	 *
	 * @param array<string, mixed> $changes Some of isEnabled, fromDate, toDate, subject and textBody, see
	 *   {@see VacationRule::toProperties()}
	 * @throws \LogicException When the rule was changed by hand into something this can't change
	 * @throws \InvalidArgumentException When the period ends before it starts
	 * @throws \go\core\sieve\SieveException When the server refuses the script
	 * @throws \Exception When the server can't be reached
	 */
	public function update(array $changes): VacationResponse
	{
		$scripts = $this->scripts->sync();
		[$name, $script] = $this->activeScript($scripts);
		$script ??= new Script();
		$rule = VacationRule::fromScript($script);
		if (!$rule->isEditable()) {
			throw new \LogicException("The rule " . VacationRule::NAME . " can't be changed here");
		}

		$timeZone = $this->timeZone();
		$properties = array_merge($rule->toProperties($timeZone), $changes);
		if (isset($properties['fromDate'], $properties['toDate']) && $properties['fromDate'] > $properties['toDate']) {
			throw new \InvalidArgumentException("fromDate must be before toDate");
		}

		if ($name === null && !$properties['isEnabled']) {
			// no script, so no reply: nothing to switch off
			return $this->store(VacationRule::fromScript($script)->toProperties($timeZone));
		}
		$rule->apply($script, $properties, $timeZone, $this->addresses());

		$connection = $this->scripts->connection();
		if ($name === null) {
			$name = self::SCRIPT_NAME;
			for ($i = 2; isset($scripts[$name]); $i++) {
				$name = self::SCRIPT_NAME . '-' . $i;
			}
			$connection->putScript($name, $script->toString());
			$connection->setActive($name);
		} else {
			$connection->putScript($name, $script->toString());
		}
		return $this->sync();
	}

	/**
	 * The name and content of the active script
	 *
	 * @param array<string, \go\modules\community\email\model\SieveScript> $scripts
	 * @return array{?string, ?Script}
	 * @throws \Exception
	 */
	private function activeScript(array $scripts): array
	{
		foreach ($scripts as $name => $script) {
			if ($script->getIsActive()) {
				$content = ScriptIndex::readStoredContent($script->getBlobId());
				return [(string) $name, Script::parse($content)];
			}
		}
		return [null, null];
	}

	/**
	 * Save the row when something changed
	 *
	 * @param array{isEnabled: bool, fromDate: ?\DateTimeInterface, toDate: ?\DateTimeInterface, subject: ?string, textBody: ?string} $properties
	 * @throws \Exception
	 */
	private function store(array $properties): VacationResponse
	{
		$response = VacationResponse::findById($this->account->id) ?? new VacationResponse();
		$response->applyServerState((string) $this->account->id, $properties);
		if ($response->isNew() || $response->isModified()) {
			if (!$response->save()) {
				throw new \Exception("Could not save the automatic reply of account " . $this->account->id . ": " . $response->getValidationErrorsAsString());
			}
			// write the change now, so the state of this request includes it
			EntityType::push();
		}
		return $response;
	}

	/**
	 * The time zone of the owner of the account
	 */
	private function timeZone(): DateTimeZone
	{
		$timeZone = go()->getDbConnection()
			->selectSingleValue('u.timezone')
			->from('core_user', 'u')
			->join('em_accounts', 'a', 'a.user_id = u.id')
			->where('a.id', '=', $this->account->id)
			->single();
		try {
			return new DateTimeZone($timeZone ?: 'UTC');
		} catch (\Exception) {
			return new DateTimeZone('UTC');
		}
	}

	/**
	 * The addresses of the identities of the account
	 *
	 * @return string[]
	 */
	private function addresses(): array
	{
		return go()->getDbConnection()
			->selectSingleValue('email')
			->from('em_aliases')
			->where('account_id', '=', $this->account->id)
			->andWhere('email', '!=', '')
			->orderBy(['id' => 'ASC'])
			->all();
	}
}
