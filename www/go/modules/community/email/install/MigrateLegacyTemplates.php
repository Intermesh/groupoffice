<?php

namespace go\modules\community\email\install;

use go\core\db\Query;
use go\core\fs\Blob;
use go\core\mail\MimeDecode;
use go\core\model\EmailTemplate;
use go\core\model\EmailTemplateAttachment;
use go\core\model\Group;
use go\core\model\Module as ModuleModel;
use go\core\model\User;
use go\core\orm\exception\SaveException;

/**
 * Copies the e-mail templates of the old e-mail module, from go_templates, to the e-mail templates of this module
 *
 * A template keeps its name, subject, body with the old template tags ({@see \go\core\template\LegacyTemplateParser}),
 * images, attachments and permissions. The old templates stay, for the old module, and template groups aren't copied.
 * The default templates of users and accounts are copied too. It can run again: a template that was copied, as
 * email_legacy_template records, isn't copied again, and a default that's already set isn't changed.
 */
final class MigrateLegacyTemplates
{
	/**
	 * The type of the e-mail templates in go_templates. Document templates have another type.
	 */
	private const TYPE_EMAIL = 0;

	/**
	 * Copy the templates that weren't copied yet, and the defaults
	 *
	 * @return int The number of templates that were copied
	 * @throws SaveException
	 */
	public static function run(): int
	{
		$module = ModuleModel::findByName('community', 'email');
		if (!$module || !go()->getDatabase()->hasTable('go_templates')) {
			return 0;
		}

		$rows = (new Query())
			->select('t.id, t.user_id, t.name, t.acl_id, t.content')
			->from('go_templates', 't')
			->where('t.type', '=', self::TYPE_EMAIL)
			->andWhere('t.id', 'NOT IN', (new Query())->select('legacyTemplateId')->from('email_legacy_template'))
			->orderBy(['t.id' => 'ASC']);

		$count = 0;
		foreach ($rows->execute() as $row) {
			$template = self::copy($row, (int) $module->id);
			go()->getDbConnection()->insert('email_legacy_template', [
				'legacyTemplateId' => $row['id'],
				'templateId' => $template?->id
			])->execute();
			$count++;
		}

		self::copyDefaults();

		return $count;
	}

	/**
	 * @param array{id: int, user_id: int, name: ?string, acl_id: int, content: string} $row
	 * @return EmailTemplate|null Null when the message can't be read
	 * @throws SaveException
	 */
	private static function copy(array $row, int $moduleId): ?EmailTemplate
	{
		if (trim((string) $row['content']) === '') {
			return null;
		}
		try {
			$message = (new MimeDecode((string) $row['content']))->decode();
		} catch (\Throwable $e) {
			\go\core\ErrorHandler::log("E-mail template " . $row['id'] . " could not be read: " . $e->getMessage());
			return null;
		}

		$template = new EmailTemplate();
		$template->moduleId = (string) $moduleId;
		$template->language = go()->getSettings()->language;
		$template->name = mb_substr(trim((string) $row['name']) !== '' ? (string) $row['name'] : (string) $row['id'], 0, 190);
		$template->subject = mb_substr($message->getSubject(), 0, 255);

		$body = $message->getBody();
		foreach ($message->getAttachments() as $attachment) {
			$blob = Blob::fromString($attachment->getString());
			$blob->name = $attachment->getFilename() ?? 'attachment';
			$blob->type = $attachment->getContentType();
			if (!$blob->save()) {
				throw new SaveException($blob);
			}

			if ($attachment->getInline() && $attachment->getId() !== null && str_contains($body, 'cid:' . $attachment->getId())) {
				// an image in the body, which the template keeps as a blob, see EmailTemplate::parseImages()
				$body = str_replace('cid:' . $attachment->getId(), Blob::url($blob->id), $body);
			} else {
				$template->attachments[] = (new EmailTemplateAttachment($template))->setValues([
					'blobId' => $blob->id,
					'name' => $blob->name,
					'attachment' => true
				]);
			}
		}
		$template->body = $body;

		$ownerId = self::ownerId((int) $row['user_id']);
		$template->setAcl(self::aclGroups((int) $row['acl_id'], $ownerId));

		if (!$template->save()) {
			throw new SaveException($template);
		}

		// The owner of the old template owns the copy, which the template can't set itself
		go()->getDbConnection()->update('core_acl', ['ownedBy' => $ownerId], ['id' => $template->findAclId()])->execute();

		return $template;
	}

	/**
	 * The owner of the old template, or the admin when the user is gone
	 */
	private static function ownerId(int $userId): int
	{
		return $userId && User::exists($userId) ? $userId : User::ID_SUPER_ADMIN;
	}

	/**
	 * The groups of the old template's ACL, and its owner with manage permission
	 *
	 * @return array<int, int> Level by group ID
	 */
	private static function aclGroups(int $aclId, int $ownerId): array
	{
		$groups = [];
		if ($aclId) {
			$rows = (new Query())
				->select('groupId, level')
				->from('core_acl_group')
				->where('aclId', '=', $aclId)
				->execute();
			foreach ($rows as $row) {
				$groups[(int) $row['groupId']] = (int) $row['level'];
			}
		}

		$ownerGroupId = $ownerId !== User::ID_SUPER_ADMIN ? Group::findPersonalGroupID($ownerId) : null;
		if ($ownerGroupId) {
			$groups[$ownerGroupId] = \go\core\model\Acl::LEVEL_MANAGE;
		}
		return $groups;
	}

	/**
	 * The default templates of users and accounts, for the templates that were copied. A default that's already set
	 * stays.
	 */
	private static function copyDefaults(): void
	{
		$db = go()->getDatabase();

		if ($db->hasTable('email_default_email_templates')) {
			// users without settings get them; users with settings get the default when they have none
			go()->getDbConnection()->exec(
				"INSERT INTO email_user_settings (userId, defaultTemplateId)
				SELECT d.user_id, l.templateId FROM email_default_email_templates d
				INNER JOIN email_legacy_template l ON l.legacyTemplateId = d.template_id AND l.templateId IS NOT NULL
				INNER JOIN core_user u ON u.id = d.user_id
				ON DUPLICATE KEY UPDATE defaultTemplateId = COALESCE(email_user_settings.defaultTemplateId, VALUES(defaultTemplateId))"
			);
		}

		if ($db->hasTable('email_default_email_account_templates')) {
			// "0" was the choice for no template, which is a record without one
			go()->getDbConnection()->exec(
				"INSERT IGNORE INTO email_account_template (accountId, templateId)
				SELECT d.account_id, l.templateId FROM email_default_email_account_templates d
				INNER JOIN em_accounts a ON a.id = d.account_id
				LEFT JOIN email_legacy_template l ON l.legacyTemplateId = d.template_id
				WHERE d.template_id = 0 OR l.templateId IS NOT NULL"
			);
		}
	}
}
