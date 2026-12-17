<?php

namespace go\modules\community\email\model;

use go\core\orm\Mapping;
use go\core\orm\Property;

/**
 * An address in a header of an indexed message, see {@see \go\modules\community\email\sync\EmailIndex} for the types
 */
class EmailAddressRow extends Property
{
	protected ?string $emailId;

	public int $type = 0;

	public int $position = 0;

	public ?string $name = null;

	public string $email = '';

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_address');
	}
}
