<?php

namespace go\modules\community\smime;

/**
 * A signed or encrypted message can't be read, see {@see SmimeReader}
 */
final class SmimeReadException extends \Exception
{
	/**
	 * @param string $type One of the error types of {@see SmimeReader}, like {@see SmimeReader::PASSWORD_REQUIRED}
	 * @param string $description For the user
	 */
	/**
	 * The e-mail account whose certificate needs its password, for a message in a blob, see {@see SmimeReader::openBlob()}
	 */
	public ?int $emailAccountId = null;

	public function __construct(public readonly string $type, string $description, ?\Throwable $previous = null)
	{
		parent::__construct($description, 0, $previous);
	}
}
