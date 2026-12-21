<?php

namespace go\modules\community\email\write;

use go\core\jmap\SetError;

/**
 * The draft of an {@see OutgoingMessage} can't be read, with the error for the client
 */
final class UnsendableMessage extends \Exception
{
	public function __construct(public readonly SetError $error, ?\Throwable $previous = null)
	{
		parent::__construct($error->description ?? $error->type, 0, $previous);
	}
}
