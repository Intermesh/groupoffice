<?php

namespace go\modules\community\email\model;

use go\core\orm\Mapping;
use go\core\orm\Property;

/**
 * A Message-ID, In-Reply-To or References ID of an indexed message, see
 * {@see \go\modules\community\email\sync\EmailIndex} for the types
 */
class MessageIdRow extends Property
{
	protected ?string $emailId;

	public int $type = 0;

	public int $position = 0;

	public string $messageId = '';

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_message_id');
	}
}
