<?php

namespace go\modules\community\email\model;

use go\core\orm\Mapping;
use go\core\orm\Property;

/**
 * The e-mail template of new messages from an account, see {@see EmailAccount::$template}
 *
 * Without it the account uses the default template of the user. A null templateId means no template.
 */
class AccountTemplate extends Property
{
	protected ?string $accountId;

	public ?string $templateId = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_account_template');
	}
}
