<?php

namespace go\modules\community\email\model;

use go\core\db\Query;
use go\core\orm\Mapping;
use go\core\orm\Property;
use go\core\validate\ErrorCode;

/**
 * The e-mail settings of a user, as the user property mailSettings
 */
class UserSettings extends Property
{
	/**
	 * Values of {@see $mailClient}
	 */
	const CLIENT_LEGACY = 'legacy';
	const CLIENT_EMAIL = 'email';
	const CLIENT_DESKTOP = 'desktop';

	public int $userId;

	/**
	 * The program that writes the e-mail that other modules start, like a click on an address or sending a file: the
	 * old e-mail module (legacy), this module (email) or the desktop mail program (desktop). The client falls back to
	 * another one when the chosen module isn't available to the user.
	 */
	public string $mailClient = self::CLIENT_LEGACY;

	/**
	 * The template of new e-mail, unless the account has one ({@see \go\modules\community\email\template\Templates})
	 */
	public ?string $defaultTemplateId = null;

	/**
	 * The list of messages shows a thread as one row, and the detail shows its messages under each other (JMAP Mail's
	 * collapseThreads). False lists every message on its own.
	 */
	public bool $collapseThreads = true;

	/**
	 * Values of {@see $listView}
	 */
	const VIEW_COMPACT = 'compact';
	const VIEW_TABLE = 'table';

	/**
	 * How the list of messages looks: compact rows of a few lines grouped by day (compact), or a table with columns
	 * (table). On a phone it's always compact.
	 */
	public string $listView = self::VIEW_COMPACT;

	/**
	 * Show a notification, also on the desktop, when new mail arrives in an inbox. The sound plays without it, unless
	 * the user muted the sound of new mail.
	 */
	public bool $notifyNewMail = false;

	/**
	 * After sending, offer to add the recipients who aren't in an address book, like the old module. False is the old
	 * module's "Don't show this window next time".
	 */
	public bool $askUnknownRecipients = true;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_user_settings', 'eus');
	}

	protected function internalValidate()
	{
		if (!in_array($this->mailClient, [self::CLIENT_LEGACY, self::CLIENT_EMAIL, self::CLIENT_DESKTOP], true)) {
			$this->setValidationError('mailClient', ErrorCode::INVALID_INPUT, "mailClient must be legacy, email or desktop");
		}

		if (!in_array($this->listView, [self::VIEW_COMPACT, self::VIEW_TABLE], true)) {
			$this->setValidationError('listView', ErrorCode::INVALID_INPUT, "listView must be compact or table");
		}

		if (isset($this->defaultTemplateId) && $this->isModified('defaultTemplateId')
			&& !\go\modules\community\email\template\Templates::findReadable($this->defaultTemplateId)) {
			$this->setValidationError('defaultTemplateId', ErrorCode::NOT_FOUND, "The template was not found");
		}

		parent::internalValidate();
	}

	/**
	 * Copy the choice for the desktop mail program from the old e-mail module, once, when this module is installed or
	 * updated. Users who already have settings keep them.
	 */
	public static function copyLegacyChoice(): void
	{
		go()->getDbConnection()->insertIgnore('email_user_settings',
			(new Query())
				->select("s.user_id, '" . self::CLIENT_DESKTOP . "'")
				->from('go_settings', 's')
				->join('core_user', 'u', 'u.id = s.user_id')
				->where(['s.name' => 'use_desktop_composer', 's.value' => '1']),
			['userId', 'mailClient'])->execute();
	}

	/**
	 * Copy the choice for notifications of new mail from the old e-mail module, for the users who chose it there
	 */
	public static function copyLegacyNotify(): void
	{
		$db = go()->getDbConnection();
		$legacy = (new Query())->select('s.user_id, 1')->from('go_settings', 's')
			->join('core_user', 'u', 'u.id = s.user_id')
			->where(['s.name' => 'notify_new_email', 's.value' => '1']);
		$db->insertIgnore('email_user_settings', $legacy, ['userId', 'notifyNewMail'])->execute();
		// the users who had settings already
		$db->exec("UPDATE email_user_settings e JOIN go_settings s ON s.user_id = e.userId AND s.name = 'notify_new_email' AND s.value = '1' SET e.notifyNewMail = 1");
	}

	/**
	 * Copy "Don't show this window next time" of the unknown recipients of the old e-mail module, when this module is
	 * installed or updated
	 */
	public static function copyLegacySkipUnknown(): void
	{
		$db = go()->getDbConnection();
		$legacy = (new Query())->select('s.user_id, 0')->from('go_settings', 's')
			->join('core_user', 'u', 'u.id = s.user_id')
			->where(['s.name' => 'email_skip_unknown_recipients', 's.value' => '1']);
		$db->insertIgnore('email_user_settings', $legacy, ['userId', 'askUnknownRecipients'])->execute();
		// the users who had settings already
		$db->exec("UPDATE email_user_settings e JOIN go_settings s ON s.user_id = e.userId AND s.name = 'email_skip_unknown_recipients' AND s.value = '1' SET e.askUnknownRecipients = 0");
	}
}
