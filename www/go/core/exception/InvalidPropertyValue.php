<?php

namespace go\core\exception;

use InvalidArgumentException;
use Throwable;

/**
 * A client set a property to a value of the wrong type, like a text for an ID
 *
 * A set call reports it as an "invalidProperties" error of that entity instead of failing as a whole.
 */
class InvalidPropertyValue extends InvalidArgumentException
{
	/**
	 * @param string $property Name of the property
	 * @param string $modelClass The class of the model
	 * @param Throwable|null $previous The type error
	 */
	public function __construct(public readonly string $property, string $modelClass, ?Throwable $previous = null)
	{
		parent::__construct("Invalid value for property " . $property . " of " . $modelClass, 0, $previous);
	}
}
