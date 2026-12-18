<?php

namespace go\modules\community\email\template;

use go\core\db\Query;
use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\core\model\Module as ModuleModel;

/**
 * The e-mail templates of this module: core e-mail templates with permissions of their own
 * ({@see \go\modules\community\email\Module::emailTemplatesHaveAcl()})
 */
final class Templates
{
	/**
	 * A template of this module that the current user may read
	 *
	 * @param string|int|null $id
	 * @return EmailTemplate|null
	 */
	public static function findReadable(string|int|null $id): ?EmailTemplate
	{
		if ($id === null || $id === '' || !ctype_digit((string) $id)) {
			return null;
		}
		$template = EmailTemplate::find()
			->where(['id' => (int) $id, 'moduleId' => self::moduleId()])
			->filter(['permissionLevel' => Acl::LEVEL_READ])
			->single();
		// the permission level also needs access to the module
		return $template && $template->hasPermissionLevel(Acl::LEVEL_READ) ? $template : null;
	}

	/**
	 * The template of new e-mail from an account: the one of the account, or else the default of the user
	 *
	 * @param int|null $accountId
	 * @return EmailTemplate|null Null when there's none or the user may not read it
	 */
	public static function default(?int $accountId): ?EmailTemplate
	{
		if ($accountId) {
			$row = (new Query())
				->select('templateId')
				->from('email_account_template')
				->where('accountId', '=', $accountId)
				->single();
			if ($row !== false && $row !== null) {
				return self::findReadable($row['templateId']);
			}
		}

		$userId = go()->getUserId();
		if (!$userId) {
			return null;
		}
		$templateId = (new Query())
			->selectSingleValue('defaultTemplateId')
			->from('email_user_settings')
			->where('userId', '=', $userId)
			->single();
		return self::findReadable($templateId ?: null);
	}

	/**
	 * The ID of this module
	 */
	public static function moduleId(): int
	{
		return (int) ModuleModel::findByName('community', 'email')->id;
	}
}
