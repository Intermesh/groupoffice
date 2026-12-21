<?php

namespace go\modules\community\email\sieve;

use go\core\sieve\Script;

/**
 * The active Sieve script of an account, which has the filters and the automatic reply
 *
 * When the account has no active script, {@see write()} creates one, named like the old sieve module names it.
 */
class ActiveScript
{
	/**
	 * The name of a new script
	 */
	const NAME = 'default';

	/**
	 * The name of the active script, or null when there is none
	 */
	public ?string $name = null;

	/**
	 * The blob with the content, as the version that {@see write()} checks, or null when there is no active script
	 */
	public ?string $blobId = null;

	/**
	 * The script, empty when there is none
	 */
	public Script $script;

	/**
	 * @var string[] The names of all scripts of the account
	 */
	private array $names = [];

	private function __construct(private readonly ScriptIndex $scripts)
	{
		$this->script = new Script();
	}

	/**
	 * Read the active script from the server
	 *
	 * @throws \Exception When the server can't be reached
	 */
	public static function read(ScriptIndex $scripts): self
	{
		$active = new self($scripts);
		$all = $scripts->sync();
		$active->names = array_map('strval', array_keys($all));
		foreach ($all as $name => $script) {
			if ($script->getIsActive()) {
				$active->name = (string) $name;
				$active->blobId = $script->getBlobId();
				$active->script = Script::parse(ScriptIndex::readStoredContent($script->getBlobId()));
				break;
			}
		}
		return $active;
	}

	/**
	 * Store the script on the server, as a new active script when there was none, and update the index
	 *
	 * @throws \InvalidArgumentException When a rule has a value that can't be written
	 * @throws \go\core\sieve\SieveException When the server refuses the script
	 * @throws \Exception When the server can't be reached
	 */
	public function write(): void
	{
		$text = $this->script->toString();
		$connection = $this->scripts->connection();
		if ($this->name === null) {
			$name = self::NAME;
			for ($i = 2; in_array($name, $this->names, true); $i++) {
				$name = self::NAME . '-' . $i;
			}
			$connection->putScript($name, $text);
			$connection->setActive($name);
		} else {
			$connection->putScript($this->name, $text);
		}

		$again = self::read($this->scripts);
		$this->name = $again->name;
		$this->blobId = $again->blobId;
		$this->script = $again->script;
		$this->names = $again->names;
	}

	/**
	 * The extensions of Sieve that the server supports, in lower case
	 *
	 * @return string[]
	 * @throws \Exception When the server can't be reached
	 */
	public function getServerExtensions(): array
	{
		return array_map('strtolower', $this->scripts->connection()->getExtensions());
	}
}
