<?php

namespace go\modules\community\files;

use go\core;
use go\core\model\Group;
use go\core\model\Module as ModuleModel;
use go\core\model\Permission;

/**
 * Files and folders through JMAP FileNode, stored in the blob store
 *
 * It replaces the old files module (legacy "files") in one release. Until then it offers the files service
 * ({@see service\FilesService}) that other modules use instead of the models of the old module, implemented on those
 * models. The old module depends on this module.
 *
 * The modules have the same name. Lookups by name only, like GO::modules()->files, return the old module.
 */
class Module extends core\Module
{
	public function getAuthor(): string
	{
		return "Intermesh BV";
	}

	/**
	 * The user rights and the JMAP FileNode capability. GroupOffice has one account, so the account capability is in
	 * the session capabilities.
	 */
	public function getCapabilities(ModuleModel $module): array
	{
		return parent::getCapabilities($module) + [
			'urn:ietf:params:jmap:filenode' => [
				'maxFileNodeDepth' => null,
				'maxSizeFileNodeName' => model\FileNode::MAX_NAME_BYTES,
				'forbiddenNameChars' => model\FileNode::FORBIDDEN_NAME_CHARS,
				'supportedNodeTypes' => [model\FileNode::TYPE_DIRECTORY, model\FileNode::TYPE_FILE],
				'fileNodeQuerySortOptions' => ['id', 'name', 'type', 'size', 'created', 'modified'],
				'mayCreateTopLevelFileNode' => go()->getAuthState() && go()->getAuthState()->isAdmin(),
				'webTrashUrl' => null,
				'caseInsensitiveNames' => false,
				'webUrlTemplate' => null,
				'webWriteUrlTemplate' => http\NodeContent::urlTemplate(),
			],
		];
	}

	/**
	 * The content of a file: GET downloads it, PUT replaces it (Direct HTTP Write). The request goes to
	 * api/download.php?blob=community/files/node/{id}.
	 *
	 * @apiPermission Checked in NodeContent::handle(): reading needs read permission on the file, writing mayModifyContent
	 */
	public function downloadNode(string $id): void
	{
		http\NodeContent::handle($id);
	}

	public function defineListeners()
	{
		core\model\Quota::on(core\model\Quota::EVENT_REFRESH, static::class, 'onQuotaRefresh');
		core\model\User::on(core\model\User::EVENT_SAVE, static::class, 'onUserSave');
		core\model\User::on(core\model\User::EVENT_BEFORE_DELETE, static::class, 'onUserBeforeDelete');
		model\FileNode::on(model\FileNode::EVENT_SAVE, static::class, 'onFileSave');
		go()->getInstaller()->on(core\Installer::EVENT_UPGRADE, static::class, 'onUpgrade');

		// Files tools for AI assistants, only when the MCP server module is available
		if (\go\modules\community\mcp\Module::get()->isAvailable()) {
			\go\modules\community\mcp\Server::on(\go\modules\community\mcp\Server::EVENT_TOOL_PROVIDERS, static::class, 'onMcpToolProviders');
		}
	}

	/**
	 * Add the files tools to the MCP server
	 */
	public static function onMcpToolProviders(core\util\ArrayObject $providers): void
	{
		$providers[] = new mcp\FilesToolProvider();
	}

	/**
	 * The upgrade migrates the files of the old module. It runs at the end, when the tables of all modules are up to date
	 * and the listeners of the migration, like those of the document server, are known. A migration that stops goes on
	 * at the next upgrade, or with the Migration/run command.
	 */
	public static function onUpgrade(): void
	{
		if (migration\Migrator::isDone()) {
			return;
		}
		$lock = new core\util\Lock('files-migration', false);
		if (!$lock->lock()) {
			echo "The migration of the files is already running\n";
			return;
		}
		echo "Migrating the files of the old files module\n";
		$migrator = new migration\Migrator();
		$migrator->run();
		echo implode("\n", $migrator->log) . "\n";
	}

	/**
	 * A new user gets a home folder, see {@see service\FilesService::userCreated()}
	 */
	public static function onUserSave(core\model\User $user): void
	{
		if ($user->isNew()) {
			service\FilesService::system()->userCreated((int) $user->id);
		}
	}

	/**
	 * The file of a template changes the template, see {@see model\FileTemplate::fileSaved()}
	 */
	public static function onFileSave(model\FileNode $file): void
	{
		model\FileTemplate::fileSaved($file);
	}

	/**
	 * The home folders of users that are deleted, see {@see service\FilesService::userDeleted()}
	 */
	public static function onUserBeforeDelete(core\orm\Query $query): void
	{
		$ids = clone $query;
		foreach ($ids->selectSingleValue($query->getTableAlias() . '.id')->all() as $userId) {
			service\FilesService::system()->userDeleted((int) $userId);
		}
	}

	/**
	 * The quota of the files of a user, as JMAP Quota, when the user has a disk quota. It goes through the files service,
	 * so it counts the files of the module that's in use.
	 */
	public static function onQuotaRefresh(int $userId): void
	{
		$diskQuota = go()->getDbConnection()->selectSingleValue('disk_quota')->from('core_user')
			->where('id', '=', $userId)->single();
		if (empty($diskQuota)) {
			core\model\Quota::remove($userId, 'community/files');
			return;
		}
		core\model\Quota::put($userId, 'community/files', [
			'name' => go()->t("Files", "community", "files"),
			'types' => ['FileNode'],
			'used' => service\FilesService::system()->usage($userId),
			// in MB, as in the old module
			'hardLimit' => (int) $diskQuota * 1024 * 1024,
		]);
	}

	protected function afterInstall(ModuleModel $model): bool
	{
		cron\DeleteExpiredShareLinks::install("0 * * * *");
		cron\SendNotifications::install("*/15 * * * *");
		migration\Migrator::skipWhenEmpty();
		migration\TemplateMigrator::run();
		return parent::afterInstall($model);
	}

	/**
	 * A share link: a file is downloaded, a folder is shown with what's in it. In a shared folder, $nodeId is a file or
	 * folder in it. The URL is api/page.php/community/files/shared/{token}[/{nodeId}].
	 *
	 * @apiPermission Checked in http\SharedPage::handle(): no login, a link that hasn't expired
	 */
	public function pageShared(string $token, ?string $nodeId = null): void
	{
		http\SharedPage::handle($token, $nodeId);
	}

	public function autoInstall(): bool
	{
		return true;
	}

	/**
	 * Only add new rights at the end. The first two bits are the same as the ones of the old module.
	 */
	protected function rights(): array
	{
		return ['mayManage', 'mayAccessMainPanel', 'mayManageTemplates'];
	}

	/**
	 * The ID of the old files module, or null when it isn't installed
	 */
	private static function findLegacyModuleId(): ?int
	{
		$id = go()->getDbConnection()
			->selectSingleValue('id')
			->from('core_module')
			->where(['name' => 'files', 'package' => null])
			->single();

		return $id ? (int) $id : null;
	}

	/**
	 * When an upgrade installs this module, the same groups get the same rights as in the old module. That happens once:
	 * the rights of the modules are separate afterwards.
	 */
	protected function beforeInstall(ModuleModel $model): bool
	{
		$legacyId = self::findLegacyModuleId();
		if ($legacyId) {
			$rights = go()->getDbConnection()
				->select('groupId, rights')
				->from('core_permission')
				->where(['moduleId' => $legacyId])
				->all();
			foreach ($rights as $r) {
				$model->permissions[$r['groupId']] = self::createPermission($model, (int) $r['rights']);
			}
		} else {
			// a new installation, where the old module gives the internal group access too
			$model->permissions[Group::ID_INTERNAL] = self::createPermission($model, 0);
		}

		return parent::beforeInstall($model);
	}

	private static function createPermission(ModuleModel $module, int $bits): Permission
	{
		$names = [];
		foreach (static::get()->getRights() as $name => $bit) {
			$names[$name] = (bool) ($bits & $bit);
		}
		return (new Permission($module))->setRights($names);
	}
}
