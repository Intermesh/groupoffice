<?php

namespace go\core\orm;

/**
 * For a property model with setters that change other entities, like the lists that a user syncs
 *
 * JMAP "set" calls the setters before it checks permissions, because the check needs the new values. A setter that
 * writes to the database would also write when the update is refused. With this trait the setter only keeps what
 * must be done with {@see defer()}, and it's done when the model is saved.
 *
 * @example
 * ```
 * public function setSyncNoteBookIds(array $ids): void
 * {
 *   $this->defer('syncNoteBookIds', fn() => $this->saveSyncNoteBookIds($ids));
 * }
 * ```
 */
trait DeferredSettersTrait
{
	/**
	 * @var array<string, callable>
	 */
	private array $deferredSetters = [];

	/**
	 * Run a function when the model is saved
	 *
	 * @param string $key The name of the property that was set. Setting it again replaces the function.
	 * @param callable $fn
	 */
	protected function defer(string $key, callable $fn): void
	{
		$this->deferredSetters[$key] = $fn;
	}

	/**
	 * The model also counts as modified when a setter has work to do on save
	 */
	public function isModified(array|string $properties = []): bool|array
	{
		if (!empty($this->deferredSetters) && empty($properties)) {
			return true;
		}

		return parent::isModified($properties);
	}

	protected function internalSave(): bool
	{
		if (!parent::internalSave()) {
			return false;
		}

		$deferred = $this->deferredSetters;
		$this->deferredSetters = [];
		foreach ($deferred as $fn) {
			$fn();
		}

		return true;
	}
}
