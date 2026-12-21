<?php

namespace go\modules\community\email\controller;

use go\core\ErrorHandler;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\StateMismatch;
use go\core\jmap\SetError;
use go\core\sieve\SieveException;
use go\core\util\ArrayObject;
use go\core\util\StringUtil;
use go\modules\community\email\model;
use go\modules\community\email\sieve\ScriptIndex;
use go\modules\community\email\sieve\VacationIndex;

/**
 * The JMAP methods of the automatic reply (RFC 8621, section 8)
 *
 * There is a VacationResponse per e-mail account, with the ID of the account, instead of one "singleton". It can't be
 * created or destroyed. All methods need manage permission on the account.
 *
 * VacationResponse/get reads the reply from the server first: for the given IDs, or without IDs for the accounts that
 * have been read before. Get the reply of an account the first time with its ID.
 *
 * @extends EntityController<model\VacationResponse>
 */
class VacationResponse extends EntityController
{
	use ManagedAccountTrait;

	/**
	 * The properties that a client can change
	 */
	private const PROPERTIES = ['isEnabled', 'fromDate', 'toDate', 'subject', 'textBody', 'htmlBody'];

	protected function entityClass(): string
	{
		return model\VacationResponse::class;
	}

	/**
	 * Handles VacationResponse/get
	 *
	 * @apiPermission Checked in VacationResponse::findAccount(): manage permission on the e-mail account; the ACL of VacationResponse needs it too.
	 * @apiReadOnly
	 * @throws InvalidArguments
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-8.1
	 */
	public function get(array $params): ArrayObject
	{
		$ids = $params['ids'] ?? null;
		if ($ids !== null && !is_array($ids)) {
			throw new InvalidArguments("ids must be a list or null");
		}
		$accountIds = $ids ?? model\VacationResponse::find()->selectSingleValue('id')->all();
		foreach ($accountIds as $id) {
			$account = self::findAccount($id, $error);
			if ($account) {
				$this->read($account);
			}
		}
		// the reads may have changed the state, which is cached
		model\VacationResponse::entityType()->clearCache();
		return $this->defaultGet($params);
	}

	/**
	 * Handles VacationResponse/set
	 *
	 * Only update: the reply of every account exists. The dates are whole days in the time zone of the owner of the
	 * account. htmlBody is turned into text when there is no textBody, as Sieve replies in plain text.
	 *
	 * @apiPermission Checked in VacationResponse::findAccount(): manage permission on the e-mail account.
	 * @throws InvalidArguments|StateMismatch
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-8.2
	 */
	public function set(array $params): ArrayObject
	{
		$p = $this->paramsSet($params);
		$oldState = $this->getState();
		if (isset($p['ifInState']) && $p['ifInState'] !== $oldState) {
			throw new StateMismatch("State mismatch. The server state " . $oldState . ' does not match your state ' . $p['ifInState']);
		}

		$result = new ArrayObject([
			'accountId' => $p['accountId'],
			'created' => null,
			'updated' => null,
			'destroyed' => null,
			'notCreated' => null,
			'notUpdated' => null,
			'notDestroyed' => null,
		]);

		foreach (array_keys($p['create']) as $clientId) {
			$result['notCreated'][$clientId] = new SetError('singleton', "Every e-mail account has an automatic reply: update it");
		}
		foreach ($p['destroy'] as $id) {
			$result['notDestroyed'][$id] = new SetError('singleton', "Every e-mail account has an automatic reply: disable it");
		}
		foreach ($p['update'] as $id => $patch) {
			$error = $this->update((string) $id, (array) $patch);
			if ($error) {
				$result['notUpdated'][$id] = $error;
			} else {
				$result['updated'][$id] = null;
			}
		}

		$result['oldState'] = $oldState;
		// the changes are in the state, which is cached
		model\VacationResponse::entityType()->clearCache();
		$result['newState'] = $this->getState();
		return $result;
	}

	/**
	 * Read the reply of an account from the server. When it can't be reached, the last known reply stays.
	 */
	private function read(model\EmailAccount $account): void
	{
		$scripts = new ScriptIndex($account);
		try {
			(new VacationIndex($account, $scripts))->sync();
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Reading the automatic reply of account " . $account->id . " failed");
		} finally {
			$scripts->close();
		}
	}

	/**
	 * Change the reply of an account
	 *
	 * @param array<string, mixed> $patch
	 */
	private function update(string $id, array $patch): ?SetError
	{
		$account = self::findAccount($id, $error);
		if (!$account) {
			return $error?->type === 'forbidden' ? $error : new SetError('notFound', go()->t("Item not found"));
		}

		$unknown = array_values(array_diff(array_keys($patch), self::PROPERTIES));
		if ($unknown) {
			return new SetError('invalidProperties', "These properties can't be set: " . implode(', ', $unknown), $unknown);
		}
		try {
			$changes = self::changes($patch);
		} catch (\InvalidArgumentException $e) {
			return new SetError('invalidProperties', $e->getMessage(), [self::PROPERTIES[$e->getCode()]]);
		}

		$scripts = new ScriptIndex($account);
		try {
			(new VacationIndex($account, $scripts))->update($changes);
			return null;
		} catch (\InvalidArgumentException $e) {
			// before LogicException, which it extends
			return new SetError('invalidProperties', $e->getMessage());
		} catch (\LogicException) {
			return new SetError('forbidden', go()->t("The automatic reply was changed in the filters. Change it there.", "community", "email"));
		} catch (SieveException $e) {
			return $e->hasCode('QUOTA')
				? new SetError('overQuota', $e->getMessage())
				: new SetError('serverFail', "The mail server refused the automatic reply: " . $e->getMessage());
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Changing the automatic reply of account " . $account->id . " failed");
			return new SetError('serverFail', "The filters of the mail server couldn't be reached");
		} finally {
			$scripts->close();
		}
	}

	/**
	 * The properties of a patch, checked
	 *
	 * @param array<string, mixed> $patch
	 * @return array<string, mixed>
	 * @throws \InvalidArgumentException With the index of the property in {@see PROPERTIES} as code
	 */
	private static function changes(array $patch): array
	{
		$changes = [];
		if (array_key_exists('isEnabled', $patch)) {
			if (!is_bool($patch['isEnabled'])) {
				throw new \InvalidArgumentException("isEnabled must be true or false", 0);
			}
			$changes['isEnabled'] = $patch['isEnabled'];
		}
		foreach (['fromDate' => 1, 'toDate' => 2] as $property => $index) {
			if (!array_key_exists($property, $patch)) {
				continue;
			}
			$value = $patch[$property];
			if ($value === null) {
				$changes[$property] = null;
				continue;
			}
			// UTCDate, like 2026-12-24T00:00:00Z, or with the offset as get returns it: 2026-12-24T00:00:00+00:00
			if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/', $value)) {
				throw new \InvalidArgumentException($property . " must be a UTCDate, like 2026-12-24T00:00:00Z", $index);
			}
			try {
				$changes[$property] = (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
			} catch (\Exception) {
				throw new \InvalidArgumentException($property . " must be a UTCDate, like 2026-12-24T00:00:00Z", $index);
			}
		}
		foreach (['subject' => 3, 'textBody' => 4, 'htmlBody' => 5] as $property => $index) {
			if (array_key_exists($property, $patch) && $patch[$property] !== null && !is_string($patch[$property])) {
				throw new \InvalidArgumentException($property . " must be text or null", $index);
			}
		}
		if (array_key_exists('subject', $patch)) {
			if (is_string($patch['subject']) && preg_match('/[\r\n\0]/', $patch['subject'])) {
				throw new \InvalidArgumentException("subject must be one line", 3);
			}
			$changes['subject'] = $patch['subject'];
		}
		if (array_key_exists('textBody', $patch)) {
			$changes['textBody'] = $patch['textBody'];
		}
		if (isset($patch['htmlBody']) && ($changes['textBody'] ?? null) === null) {
			$changes['textBody'] = StringUtil::htmlToText($patch['htmlBody']);
		}
		return $changes;
	}
}
