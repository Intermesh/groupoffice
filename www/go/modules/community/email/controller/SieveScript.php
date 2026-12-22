<?php

namespace go\modules\community\email\controller;

use go\core\ErrorHandler;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\StateMismatch;
use go\core\jmap\SetError;
use go\core\sieve\SieveException;
use go\core\util\ArrayObject;
use go\modules\community\email\model;
use go\modules\community\email\sieve\ActiveScript;
use go\modules\community\email\sieve\ScriptIndex;
use go\modules\community\email\sieve\VacationIndex;

/**
 * The JMAP methods of Sieve scripts (RFC 9661), the filters of an e-mail account on its ManageSieve server
 *
 * The account is given with the property and filter emailAccountId, as GroupOffice has one JMAP account per user. All
 * methods need manage permission on the e-mail account, like the filters of the old sieve module.
 *
 * SieveScript/query with the filter emailAccountId reads the scripts from the server first, so the index and the
 * states match it. SieveScript/get and SieveScript/changes read the index.
 *
 * @extends EntityController<model\SieveScript>
 */
class SieveScript extends EntityController
{
	use ManagedAccountTrait;

	protected function entityClass(): string
	{
		return model\SieveScript::class;
	}

	/**
	 * Handles SieveScript/query
	 *
	 * The filter emailAccountId is required: the scripts of that account are read from the server first.
	 *
	 * @apiPermission Checked in SieveScript::account(): manage permission on the e-mail account; the ACL of SieveScript needs it too.
	 * @apiReadOnly
	 * @throws InvalidArguments When the filter has no emailAccountId of an account the user may manage
	 * @throws \Exception When the server can't be reached
	 * @see https://www.rfc-editor.org/rfc/rfc9661.html#section-2.3
	 */
	public function query(array $params): ArrayObject
	{
		$accountId = $params['filter']['emailAccountId'] ?? null;
		$account = self::account($accountId);
		$index = new ScriptIndex($account);
		try {
			$index->sync();
		} finally {
			$index->close();
		}
		// the sync may have changed the state, which is cached
		model\SieveScript::entityType()->clearCache();
		return $this->defaultQuery($params);
	}

	/**
	 * Handles SieveScript/get, from the index
	 *
	 * @apiPermission Manage permission on the e-mail account, checked by the ACL of SieveScript.
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc9661.html#section-2.1
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles SieveScript/changes, from the index
	 *
	 * @apiPermission Manage permission on the e-mail account, checked by the ACL of SieveScript.
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc9661.html#section-2.2
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * Handles SieveScript/set
	 *
	 * Scripts are stored, renamed and deleted on the ManageSieve server, which checks them, and then the index is
	 * updated from the server.
	 *
	 * - create: emailAccountId, name (or null for a name of the server's choice) and blobId, the content.
	 * - update: name and blobId. isActive can only be changed with the arguments below.
	 * - destroy: the active script can't be deleted ("sieveIsActive").
	 * - onSuccessActivateScript: the ID of the script to activate, also "#creationId", after the changes succeeded.
	 * - onSuccessDeactivateScript: true to deactivate the active script. As the scripts of several accounts can be
	 *   active, the argument emailAccountId (a GroupOffice extension) names the account, unless the user manages only
	 *   one account with an active script.
	 *
	 * A script that the server refuses gets SetError "invalidSieve" with the errors of the server.
	 *
	 * @apiPermission Checked in SieveScript::findAccount() and getEntity(): manage permission on the e-mail account of each script.
	 * @throws InvalidArguments|StateMismatch
	 * @see https://www.rfc-editor.org/rfc/rfc9661.html#section-2.4
	 */
	public function set(array $params): ArrayObject
	{
		$activate = $params['onSuccessActivateScript'] ?? null;
		$deactivate = !empty($params['onSuccessDeactivateScript']);
		if (isset($activate) && $deactivate) {
			throw new InvalidArguments("onSuccessActivateScript and onSuccessDeactivateScript can't be used together");
		}
		if (isset($activate) && !is_string($activate)) {
			throw new InvalidArguments("onSuccessActivateScript must be the ID of a script");
		}
		if (isset($activate) || $deactivate) {
			// only (de)activating is allowed too
			$params += ['create' => [], 'update' => [], 'destroy' => []];
		}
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

		/** @var array<int, ScriptIndex> $indexes By account ID, of the accounts that changed */
		$indexes = [];
		$index = function (model\EmailAccount $account) use (&$indexes): ScriptIndex {
			return $indexes[(int) $account->id] ??= new ScriptIndex($account);
		};
		/** @var array<string, array{int, string}> $createdNames Account ID and name by creation ID */
		$createdNames = [];
		$failed = false;

		try {
			foreach ($p['create'] as $clientId => $properties) {
				$properties = (array) $properties;
				$error = self::unknownProperties($properties, ['emailAccountId', 'name', 'blobId']);
				$account = $error ? null : self::findAccount($properties['emailAccountId'] ?? null, $error);
				if (!$error) {
					$name = $properties['name'] ?? null;
					$error = self::checkName($name) ?? (isset($properties['blobId']) && is_string($properties['blobId']) ? null : new SetError('invalidProperties', "blobId is required", ['blobId']));
				}
				if (!$error) {
					$error = $this->run(function () use ($index, $account, $properties, &$name) {
						$connection = $index($account)->connection();
						$name ??= self::freeName(array_keys($connection->listScripts()));
						$content = ScriptIndex::readContent($properties['blobId']);
						if ($content === null) {
							return new SetError('invalidProperties', "The blob wasn't found", ['blobId']);
						}
						if (array_key_exists($name, $connection->listScripts())) {
							return new SetError('alreadyExists', "There is a script with this name already", ['name']);
						}
						$connection->putScript($name, $content);
						return null;
					});
				}
				if ($error) {
					$result['notCreated'][$clientId] = $error;
					$failed = true;
					continue;
				}
				$createdNames[$clientId] = [(int) $account->id, $name];
			}

			foreach ($p['update'] as $id => $properties) {
				$id = (string) $id;
				$properties = (array) $properties;
				$script = $this->getEntity($id);
				$error = $script ? self::unknownProperties($properties, ['name', 'blobId']) : new SetError('notFound', go()->t("Item not found"));
				$account = $error ? null : self::findAccount($script->getEmailAccountId(), $error);
				if (!$error && array_key_exists('name', $properties)) {
					$error = self::checkName($properties['name']) ?? (isset($properties['name']) ? null : new SetError('invalidProperties', "name can't be null", ['name']));
				}
				if (!$error && array_key_exists('blobId', $properties) && !is_string($properties['blobId'])) {
					$error = new SetError('invalidProperties', "blobId must be a blob ID", ['blobId']);
				}
				if (!$error) {
					$error = $this->run(function () use ($index, $account, $script, $properties) {
						$connection = $index($account)->connection();
						$name = $script->getName();
						if (isset($properties['blobId']) && $properties['blobId'] !== $script->getBlobId()) {
							$content = ScriptIndex::readContent($properties['blobId']);
							if ($content === null) {
								return new SetError('invalidProperties', "The blob wasn't found", ['blobId']);
							}
							$connection->putScript($name, $content);
						}
						if (isset($properties['name']) && $properties['name'] !== $name) {
							$connection->renameScript($name, $properties['name']);
							// the index row takes the new name, so the script keeps its ID
							$script->applyServerState((int) $script->getEmailAccountId(), $properties['name'], $script->getBlobId(), $script->getIsActive());
							if (!$script->save()) {
								throw new \Exception("Could not rename Sieve script " . $name . ": " . $script->getValidationErrorsAsString());
							}
						}
						return null;
					});
				}
				if ($error) {
					$result['notUpdated'][$id] = $error;
					$failed = true;
					continue;
				}
				$result['updated'][$id] = null;
			}

			foreach ($p['destroy'] as $id) {
				$id = (string) $id;
				$script = $this->getEntity($id);
				$error = $script ? null : new SetError('notFound', go()->t("Item not found"));
				$account = $error ? null : self::findAccount($script->getEmailAccountId(), $error);
				if (!$error && $script->getIsActive()) {
					$error = new SetError('sieveIsActive', "The active script can't be deleted");
				}
				if (!$error) {
					$error = $this->run(fn() => $index($account)->connection()->deleteScript($script->getName()));
				}
				if ($error) {
					$result['notDestroyed'][$id] = $error;
					$failed = true;
					continue;
				}
				$result['destroyed'][] = $id;
			}

			// sync first, so a "#creationId" has an ID
			$scripts = [];
			foreach ($indexes as $accountId => $accountIndex) {
				$scripts[$accountId] = $accountIndex->sync();
			}
			foreach ($createdNames as $clientId => [$accountId, $name]) {
				$script = $scripts[$accountId][$name] ?? null;
				if ($script) {
					$result['created'][$clientId] = ['id' => (string) $script->id, 'name' => $name, 'isActive' => $script->getIsActive()];
				}
			}

			// RFC 9661: only when all changes succeeded
			if (!$failed && (isset($activate) || $deactivate)) {
				$this->activate($activate, $params['emailAccountId'] ?? null, $createdNames, $index);
			}
		} finally {
			foreach ($indexes as $accountIndex) {
				$accountIndex->close();
			}
		}

		$result['oldState'] = $oldState;
		// the changes are in the state, which is cached
		model\SieveScript::entityType()->clearCache();
		$result['newState'] = $this->getState();

		return $result;
	}

	/**
	 * The filter rules of the active script of an account, for the filter editor
	 *
	 * Returns:
	 * - scriptName: the name of the active script, or null when there is none yet;
	 * - blobId: the version of the script, which setRules checks, or null;
	 * - rules: the rules, see {@see \go\core\sieve\Script}. A rule that the editor can't show has "raw" with its Sieve;
	 * - extensions: the Sieve extensions of the server, like "fileinto" and "vacation".
	 *
	 * @apiParam string emailAccountId Required. The e-mail account
	 * @apiPermission Checked in SieveScript::account(): manage permission on the e-mail account.
	 * @apiReadOnly
	 * @throws InvalidArguments
	 * @throws \Exception When the server can't be reached
	 */
	public function getRules(array $params): ArrayObject
	{
		$account = self::account($params['emailAccountId'] ?? null);
		$index = new ScriptIndex($account);
		try {
			$active = ActiveScript::read($index);
			$extensions = $active->getServerExtensions();
		} finally {
			$index->close();
		}
		return new ArrayObject([
			'accountId' => $params['accountId'] ?? null,
			'emailAccountId' => (string) $account->id,
			'scriptName' => $active->name,
			'blobId' => $active->blobId,
			'rules' => $active->script->rules,
			'extensions' => $extensions,
		]);
	}

	/**
	 * Replace the filter rules of the active script of an account, which is created when there is none
	 *
	 * The comments at the start of the script stay.
	 *
	 * Returns "error": null, or a SetError "invalidProperties" for a value that can't be written or "invalidSieve" with
	 * the errors of the server; and the new blobId and rules.
	 *
	 * @apiParam string emailAccountId Required. The e-mail account
	 * @apiParam object[] rules Required. All rules of the script, as SieveScript/getRules returns them
	 * @apiParam string|null ifInBlobId The blobId that SieveScript/getRules returned. When the script changed since, nothing is stored and the error is "stateMismatch".
	 * @apiPermission Checked in SieveScript::account(): manage permission on the e-mail account.
	 * @throws InvalidArguments
	 * @throws StateMismatch When the script changed since ifInBlobId
	 * @throws \Exception When the server can't be reached
	 */
	public function setRules(array $params): ArrayObject
	{
		$account = self::account($params['emailAccountId'] ?? null);
		$rules = $params['rules'] ?? null;
		if (!is_array($rules) || !array_is_list($rules)) {
			throw new InvalidArguments("rules must be a list");
		}
		foreach ($rules as $rule) {
			if (!is_array($rule) || (isset($rule['raw']) && !is_string($rule['raw'])) || (isset($rule['name']) && !is_string($rule['name']))) {
				throw new InvalidArguments("Every rule must be an object, see SieveScript/getRules");
			}
		}

		$index = new ScriptIndex($account);
		try {
			$active = ActiveScript::read($index);
			if (array_key_exists('ifInBlobId', $params) && $params['ifInBlobId'] !== $active->blobId) {
				throw new StateMismatch("The filters were changed since they were read");
			}
			$active->script->rules = $rules;
			$error = null;
			try {
				$active->write();
				// the rule of the automatic reply may have changed
				(new VacationIndex($account, $index))->syncFrom($active->script);
			} catch (\InvalidArgumentException $e) {
				$error = new SetError('invalidProperties', $e->getMessage(), ['rules']);
			} catch (SieveException $e) {
				$error = $e->hasCode('QUOTA') ? new SetError('overQuota', $e->getMessage()) : new SetError('invalidSieve', $e->getMessage(), ['rules']);
			}
		} finally {
			$index->close();
		}
		// the changes are in the states, which are cached
		model\SieveScript::entityType()->clearCache();
		model\VacationResponse::entityType()->clearCache();
		return new ArrayObject([
			'accountId' => $params['accountId'] ?? null,
			'error' => $error,
			'scriptName' => $active->name,
			'blobId' => $active->blobId,
			'rules' => $error ? $rules : $active->script->rules,
		]);
	}

	/**
	 * Handles SieveScript/validate: whether the server accepts a script, without storing it
	 *
	 * Returns "error": null or a SetError "invalidSieve" with the errors of the server.
	 *
	 * @apiParam string emailAccountId Required. The e-mail account
	 * @apiParam string blobId Required. The blob with the script
	 * @apiPermission Checked in SieveScript::account(): manage permission on the e-mail account.
	 * @apiReadOnly
	 * @throws InvalidArguments
	 * @throws \Exception When the server can't be reached
	 * @see https://www.rfc-editor.org/rfc/rfc9661.html#section-2.5
	 */
	public function validate(array $params): ArrayObject
	{
		$account = self::account($params['emailAccountId'] ?? null);
		if (!isset($params['blobId']) || !is_string($params['blobId'])) {
			throw new InvalidArguments("blobId is required");
		}
		try {
			$content = ScriptIndex::readContent($params['blobId']);
		} catch (\InvalidArgumentException $e) {
			throw new InvalidArguments($e->getMessage());
		}
		if ($content === null) {
			throw new InvalidArguments("The blob wasn't found");
		}

		$connection = $account->connectSieve();
		try {
			$connection->checkScript($content);
			$error = null;
		} catch (SieveException $e) {
			$error = self::sieveError($e);
		} finally {
			$connection->disconnect();
		}
		return new ArrayObject(['accountId' => $params['accountId'] ?? null, 'error' => $error]);
	}

	/**
	 * Activate or deactivate a script after the changes, and update the index
	 *
	 * @param string|null $activate The script to activate, or null to deactivate
	 * @param mixed $accountId The account to deactivate the script of
	 * @param array<string, array{int, string}> $createdNames
	 * @param \Closure(model\EmailAccount): ScriptIndex $index The index of an account, with the connection of the changes
	 * @throws \Exception
	 */
	private function activate(?string $activate, mixed $accountId, array $createdNames, \Closure $index): void
	{
		if (isset($activate)) {
			if (str_starts_with($activate, '#')) {
				$created = $createdNames[substr($activate, 1)] ?? null;
				$accountId = $created[0] ?? null;
				$name = $created[1] ?? null;
			} else {
				$script = $this->getEntity($activate);
				$accountId = $script ? (int) $script->getEmailAccountId() : null;
				$name = $script?->getName();
			}
			if (!isset($accountId, $name)) {
				throw new InvalidArguments("onSuccessActivateScript isn't a script");
			}
			$account = self::account($accountId);
		} else {
			if (!isset($accountId)) {
				// the only account with an active script that the user may manage
				$accountIds = array_unique(array_map(fn(model\SieveScript $script) => $script->getEmailAccountId(),
					model\SieveScript::find()->filter(['isActive' => true, 'permissionLevel' => model\SieveScript::LEVEL])->all()));
				if (count($accountIds) > 1) {
					throw new InvalidArguments("Give the emailAccountId of the script to deactivate");
				}
				if (!$accountIds) {
					return;
				}
				$accountId = reset($accountIds);
			}
			$account = self::account($accountId);
			$name = null;
		}

		$accountIndex = $index($account);
		$accountIndex->connection()->setActive($name);
		$accountIndex->sync();
	}

	/**
	 * Run commands on the server; a refusal becomes a SetError
	 *
	 * @param \Closure(): ?SetError $commands
	 */
	private function run(\Closure $commands): ?SetError
	{
		try {
			$error = $commands();
			return $error instanceof SetError ? $error : null;
		} catch (SieveException $e) {
			return self::sieveError($e);
		} catch (\InvalidArgumentException $e) {
			return new SetError('invalidProperties', $e->getMessage());
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Changing Sieve scripts failed");
			return new SetError('serverFail', "The filters of the mail server couldn't be reached");
		}
	}

	/**
	 * The SetError of a refusal of the server
	 */
	private static function sieveError(SieveException $e): SetError
	{
		return match (true) {
			$e->hasCode('ALREADYEXISTS') => new SetError('alreadyExists', $e->getMessage(), ['name']),
			$e->hasCode('NONEXISTENT') => new SetError('notFound', $e->getMessage()),
			$e->hasCode('ACTIVE') => new SetError('sieveIsActive', $e->getMessage()),
			$e->hasCode('QUOTA') => new SetError('overQuota', $e->getMessage()),
			$e->responseCode === null => new SetError('invalidSieve', $e->getMessage(), ['blobId']),
			default => new SetError('forbidden', $e->getMessage()),
		};
	}

	/**
	 * Check a name of a script: null lets the server choose
	 */
	private static function checkName(mixed $name): ?SetError
	{
		if ($name === null) {
			return null;
		}
		if (!is_string($name) || $name === '' || mb_strlen($name) > ScriptIndex::MAX_NAME_LENGTH || !mb_check_encoding($name, 'UTF-8')
			|| preg_match('/[\x00-\x1F\x7F\x{80}-\x{9F}\x{2028}\x{2029}]/u', $name)) {
			return new SetError('invalidProperties', "name must be a single line of at most " . ScriptIndex::MAX_NAME_LENGTH . " characters", ['name']);
		}
		return null;
	}

	/**
	 * A SetError for properties that can't be set, like isActive and id
	 *
	 * @param string[] $allowed
	 */
	private static function unknownProperties(array $properties, array $allowed): ?SetError
	{
		$unknown = array_values(array_diff(array_keys($properties), $allowed));
		return $unknown ? new SetError('invalidProperties', "These properties can't be set: " . implode(', ', $unknown), $unknown) : null;
	}

	/**
	 * A name for a script that the client gave no name
	 *
	 * @param string[] $taken
	 */
	private static function freeName(array $taken): string
	{
		$name = 'script';
		for ($i = 2; in_array($name, $taken, true); $i++) {
			$name = 'script-' . $i;
		}
		return $name;
	}
}
