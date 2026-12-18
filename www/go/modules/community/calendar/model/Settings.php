<?php

namespace go\modules\community\calendar\model;

use go\core;

/**
 * System settings of the calendar module
 */
class Settings extends core\Settings
{
	/**
	 * Show the birthday calendar with the birthdays of contacts. When disabled it is not available for any user.
	 */
	public bool $enableBirthdayCalendar = true;
}
