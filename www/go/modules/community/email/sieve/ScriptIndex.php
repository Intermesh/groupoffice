<?php

namespace go\modules\community\email\sieve;

use go\core\fs\Blob;
use go\core\orm\EntityType;
use go\core\sieve\Connection;
use go\core\sieve\Script;
use go\core\util\Lock;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\SieveScript;

/**
 * The Sieve scripts of an account: changes them on the ManageSieve server and keeps the index of
 * {@see SieveScript} up to date
 *
 * The server is the source: {@see sync()} makes the index match it, also after changes by other programs, like the old
 * sieve module or Roundcube. The content of a script is stored as a blob, which the index row refers to.
 */
class ScriptIndex
{
	/**
	 * The largest script that is stored or read, in bytes. Dovecot allows 1 MB by default.
	 */
	const MAX_SIZE = 1048576;

	/**
	 * The longest name that is accepted, as the index can't store longer names
	 */
	const MAX_NAME_LENGTH = 512;

	private ?Connection $connection = null;

	public function __construct(private readonly EmailAccount $account)
	{
	}

	/**
	 * The ManageSieve connection, logged in
	 *
	 * @throws \Exception When the server can't be reached or refuses the login
	 */
	public function connection(): Connection
	{
		return $this->connection ??= $this->account->connectSieve();
	}

	/**
	 * Log out, when there is a connection
	 */
	public function close(): void
	{
		$this->connection?->disconnect();
		$this->connection = null;
	}

	/**
	 * Make the index match the scripts on the server
	 *
	 * Rows are only saved when something changed, so the state of SieveScript stays the same when nothing did. Scripts
	 * with a name that is too long or a content that is too large are left out.
	 *
	 * @return array<string, SieveScript> The scripts by name
	 * @throws \Exception When the server can't be reached or refuses a command
	 */
	public function sync(): array
	{
		$server = $this->connection()->listScripts();

		$lock = new Lock('email-sieve-' . $this->account->id);
		$lock->lock();
		try {
			/** @var array<string, SieveScript> $indexed */
			$indexed = [];
			foreach (SieveScript::find()->where(['emailAccountId' => $this->account->id]) as $script) {
				$indexed[$script->getName()] = $script;
			}

			$scripts = [];
			foreach ($server as $name => $isActive) {
				$name = (string) $name;
				if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
					continue;
				}
				$content = $this->connection()->getScript($name);
				if (strlen($content) > self::MAX_SIZE) {
					continue;
				}
				$blobId = self::storeContent($content, $name);

				$script = $indexed[$name] ?? new SieveScript();
				unset($indexed[$name]);
				$script->applyServerState((int) $this->account->id, $name, $blobId, $isActive);
				if ($script->isNew() || $script->isModified()) {
					if (!$script->save()) {
						throw new \Exception("Could not save Sieve script " . $name . ": " . $script->getValidationErrorsAsString());
					}
				}
				$scripts[$name] = $script;
			}

			// scripts that are gone from the server
			if ($indexed) {
				SieveScript::delete(['id' => array_map(fn(SieveScript $script) => $script->id, array_values($indexed))]);
			}
		} finally {
			$lock->unlock();
		}
		// write the changes now, so the states of this request include them
		EntityType::push();

		return $scripts;
	}

	/**
	 * Point the rules that file into a mailbox at its new name, after it was renamed or moved, in every script of the
	 * account on the server
	 *
	 * Only for an account with scripts in the index, so the server is known to have ManageSieve: others, like Gmail,
	 * would wait for the connection on every rename.
	 *
	 * @param string $delimiter The hierarchy delimiter, so the mailboxes in it get the new name too
	 * @return string[] The names of the scripts that changed
	 * @throws \Exception When the server can't be reached or refuses a script
	 */
	public function renameMailbox(string $oldName, string $newName, string $delimiter): array
	{
		if (!SieveScript::find()->where(['emailAccountId' => $this->account->id])->single()) {
			return [];
		}

		$changed = [];
		$connection = $this->connection();
		foreach (array_keys($connection->listScripts()) as $name) {
			$name = (string) $name;
			$content = $connection->getScript($name);
			if (strlen($content) > self::MAX_SIZE) {
				continue;
			}
			$script = Script::parse($content);
			if ($script->renameMailbox($oldName, $newName, $delimiter)) {
				$connection->putScript($name, $script->toString());
				$changed[] = $name;
			}
		}
		if ($changed) {
			$this->sync();
		}
		return $changed;
	}

	/**
	 * Store the content of a script as a blob
	 *
	 * @return string The blob ID
	 * @throws \Exception
	 */
	public static function storeContent(string $content, string $name): string
	{
		$blob = Blob::fromString($content);
		if ($blob->isNew()) {
			$blob->name = mb_substr($name, 0, 200) . '.sieve';
			$blob->type = 'application/sieve';
			if (!$blob->save()) {
				throw new \Exception("Could not store Sieve script " . $name . ": " . $blob->getValidationErrorsAsString());
			}
		} else {
			// the same content of another user, like a default script: the index of this user may refer to it
			$blob->grantCurrentUser();
		}
		return $blob->id;
	}

	/**
	 * Read the content of a script that {@see sync()} stored
	 *
	 * @throws \Exception When the blob is gone
	 */
	public static function readStoredContent(string $blobId): string
	{
		$blob = Blob::findById($blobId);
		if (!$blob) {
			throw new \Exception("The content of a Sieve script is missing: " . $blobId);
		}
		return $blob->getFile()->getContents();
	}

	/**
	 * Read the content of a script from a blob of the client
	 *
	 * @return string|null Null when the user may not read the blob, or it doesn't exist
	 * @throws \InvalidArgumentException When it's too large
	 */
	public static function readContent(string $blobId): ?string
	{
		$blob = Blob::findReadable($blobId);
		if (!$blob) {
			return null;
		}
		if ($blob->size > self::MAX_SIZE) {
			throw new \InvalidArgumentException("A Sieve script can be at most " . (self::MAX_SIZE / 1048576) . " MB");
		}
		return $blob->getFile()->getContents();
	}
}
