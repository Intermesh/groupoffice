<?php

namespace go\modules\community\email;

use Exception;
use go\core;
use go\core\model\CronJobSchedule;
use go\core\model\Group;
use go\core\model\Module as ModuleModel;
use go\core\model\Permission;
use go\core\orm\exception\SaveException;
use go\modules\community\email\model\EmailAccount;

/**
 * E-mail accounts and identities through JMAP, with an index of the mailboxes and messages on the IMAP servers
 *
 * The module owns the tables em_accounts, em_aliases, em_links and em_labels. The old e-mail module (legacy "email")
 * still uses them and depends on this module, so they are kept when the old module is uninstalled.
 *
 * "mayManage" only allows changing the module settings and permissions, "mayChangeAccounts" allows creating e-mail
 * accounts and changing their server settings and identities. The old module uses "mayChangeAccounts" of this module
 * too. When an upgrade installs this module, it gets the permissions of the old module once, see {@see beforeInstall()}.
 */
class Module extends core\Module
{
	/**
	 * The tables that this module shares with the old e-mail module
	 */
	const SHARED_TABLES = ['em_accounts', 'em_aliases', 'em_links', 'em_labels'];

	public function getAuthor(): string
	{
		return "Intermesh BV";
	}

	public function autoInstall(): bool
	{
		return true;
	}

	public static function getCategory(): string
	{
		return go()->t("E-mail", static::getPackage(), static::getName());
	}

	/**
	 * Only add new rights at the end. The bits are the same as the ones of the old module.
	 */
	protected function rights(): array
	{
		return ['mayManage', 'mayChangeAccounts'];
	}

	/**
	 * The model of the old e-mail module, or null when it isn't installed
	 */
	private static function findLegacyModule(): ?array
	{
		return go()->getDbConnection()
			->select('id, shadowAclId')
			->from('core_module')
			->where(['name' => 'email', 'package' => null])
			->single() ?: null;
	}

	/**
	 * Copy the permissions of a module to this module while it's installed
	 *
	 * @param int $fromModuleId
	 * @param ModuleModel $to The new model of this module
	 */
	private static function copyPermissions(int $fromModuleId, ModuleModel $to): void
	{
		$rights = go()->getDbConnection()
			->select('groupId, rights')
			->from('core_permission')
			->where(['moduleId' => $fromModuleId])
			->all();

		$to->permissions = [];
		foreach ($rights as $r) {
			$to->permissions[$r['groupId']] = self::createPermission($to, (int) $r['rights']);
		}
	}

	/**
	 * A permission with the same rights bits. The old module stored "mayManage" in bit 1 and "mayChangeAccounts" in
	 * bit 2 too.
	 */
	private static function createPermission(ModuleModel $module, int $bits): Permission
	{
		$names = [];
		foreach (static::get()->getRights() as $name => $bit) {
			$names[$name] = (bool) ($bits & $bit);
		}
		return (new Permission($module))->setRights($names);
	}

	protected function beforeInstall(ModuleModel $model): bool
	{
		$legacy = self::findLegacyModule();
		if ($legacy) {
			// installed by an upgrade: the same users get the same rights
			self::copyPermissions((int) $legacy['id'], $model);
		} else {
			// a new installation, where the old module will give the internal group access too
			$model->permissions[Group::ID_INTERNAL] = self::createPermission($model, 0);
		}

		return parent::beforeInstall($model);
	}

	protected function afterInstall(ModuleModel $model): bool
	{
		self::createSyncCronJob($model->id);
		return parent::afterInstall($model);
	}

	/**
	 * Schedule {@see cron\Sync} every minute, unless it's scheduled already
	 *
	 * @throws Exception
	 */
	public static function createSyncCronJob(int $moduleId): void
	{
		if (CronJobSchedule::find()->where(['moduleId' => $moduleId, 'name' => 'Sync'])->single()) {
			return;
		}

		$cron = new CronJobSchedule();
		$cron->moduleId = (string) $moduleId;
		$cron->name = "Sync";
		$cron->expression = "* * * * *";
		$cron->description = "Sync e-mail accounts";
		if (!$cron->save()) {
			throw new SaveException($cron);
		}
	}

	/**
	 * Takes over the entity type of the e-mail accounts of the old module
	 *
	 * The old module registered the accounts as entity "Account". Its ID is kept, so the ACLs, links and the JMAP
	 * change log of the accounts stay valid. Only the module, name and client name change. This must happen before
	 * the entities of this module are registered, otherwise a new "EmailAccount" entity type would be created.
	 *
	 * @throws Exception
	 */
	public function registerEntities(): bool
	{
		self::adoptLegacyAccountEntityType($this->getModel(['id'])->id);

		return parent::registerEntities();
	}

	/**
	 * Move the entity type "Account" of the old e-mail module to this module as "EmailAccount"
	 *
	 * @param int $moduleId The ID of this module
	 * @throws Exception
	 */
	public static function adoptLegacyAccountEntityType(int $moduleId): void
	{
		$db = go()->getDbConnection();

		if ($db->selectSingleValue('id')->from('core_entity')->where(['clientName' => EmailAccount::getClientName()])->single()) {
			return;
		}

		$legacyAccountTypeId = $db->selectSingleValue('e.id')
			->from('core_entity', 'e')
			->join('core_module', 'm', 'm.id = e.moduleId')
			->where(['e.clientName' => 'Account', 'm.name' => 'email', 'm.package' => null])
			->single();

		if (!$legacyAccountTypeId) {
			return;
		}

		$db->update('core_entity', [
			'moduleId' => $moduleId,
			'name' => 'EmailAccount',
			'clientName' => EmailAccount::getClientName()
		], ['id' => $legacyAccountTypeId])->execute();

		go()->getCache()->delete('entity-types');
	}

	/**
	 * Drops the shared tables
	 *
	 * Not in install/uninstall.sql, because {@see install()} runs that file when the installation fails. On an
	 * existing installation, where the tables were created by the old module, that would delete all accounts. This
	 * module can only be uninstalled after the old module, which depends on it.
	 */
	protected function beforeUninstall(): bool
	{
		$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);
		try {
			foreach (self::SHARED_TABLES as $table) {
				go()->getDbConnection()->exec("DROP TABLE IF EXISTS `" . $table . "`");
			}
		} finally {
			if ($oldFKchecks) {
				go()->getDbConnection()->foreignKeyChecks(true);
			}
		}
		return parent::beforeUninstall();
	}
}
