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

	public function autoInstall(): bool
	{
		return true;
	}

	/**
	 * Only add new rights at the end. The bits are the same as the ones of the old module.
	 */
	protected function rights(): array
	{
		return ['mayManage', 'mayAccessMainPanel'];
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
