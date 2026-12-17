<?php

namespace go\modules\community\email\write;

/**
 * A patch of a set method that can't be applied, for the error "invalidProperties"
 */
class InvalidPatch extends \Exception
{
	/**
	 * @param string[] $properties The properties that are wrong
	 */
	public function __construct(string $message, public readonly array $properties)
	{
		parent::__construct($message);
	}
}
