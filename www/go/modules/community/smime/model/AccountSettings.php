<?php

namespace go\modules\community\smime\model;

use go\core\orm\Mapping;
use go\core\orm\Property;

/**
 * The S/MIME settings of an e-mail account, as its property "smime"
 *
 * Changing them needs write permission on the account, like its other settings.
 */
class AccountSettings extends Property
{
	protected ?int $account_id = null;

	protected bool $always_sign = false;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('smi_account_settings', 'smas');
	}

	/**
	 * Sign new messages by default. The composer turns signing on; the user can turn it off for a message.
	 */
	public function getAlwaysSign(): bool
	{
		return $this->always_sign;
	}

	public function setAlwaysSign(bool $alwaysSign): void
	{
		$this->always_sign = $alwaysSign;
	}
}
