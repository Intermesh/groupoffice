<?php

namespace go\modules\community\files\migration;

use Exception;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\orm\exception\SaveException;
use go\modules\community\files\model\FileTemplate;

/**
 * Makes templates of those of the old modules: the files of fs_templates, which the old files module copied, and the
 * documents of go_templates, which the old documenttemplates module filled in. Everyone keeps the access that they had.
 *
 * The e-mail templates of go_templates stay where they are. So do the old rows, until the old modules are removed.
 */
class TemplateMigrator
{
	/** go_templates.type of a document */
	private const TYPE_DOCUMENT = 1;

	/**
	 * Migrate the templates of the old modules, or add blank documents on an installation without the old files module
	 *
	 * @return int The number of templates that were migrated
	 * @throws Exception
	 */
	public static function run(): int
	{
		$database = go()->getDatabase();
		$count = 0;
		if ($database->hasTable('fs_templates')) {
			$count += self::migrate('fs_templates', null);
		} else {
			// a new installation
			self::addBlankDocuments();
		}
		if ($database->hasTable('go_templates')) {
			$count += self::migrate('go_templates', self::TYPE_DOCUMENT);
		}
		return $count;
	}

	/**
	 * An empty Word and an empty OpenDocument file, for all internal users
	 */
	public static function addBlankDocuments(): void
	{
		$folder = dirname(__DIR__) . '/install/templates/';
		foreach ([
			'empty.docx' => go()->t("Microsoft Word document", "community", "files"),
			'empty.odt' => go()->t("OpenDocument text", "community", "files"),
		] as $file => $name) {
			self::save($name, null, file_get_contents($folder . $file), pathinfo($file, PATHINFO_EXTENSION), null,
				[Group::ID_INTERNAL => Acl::LEVEL_READ]);
		}
	}

	private static function migrate(string $table, ?int $type): int
	{
		$db = go()->getDbConnection();
		$ids = $db->selectSingleValue('id')->from($table)->orderBy(['id' => 'ASC']);
		if ($type !== null) {
			$ids->where('type', '=', $type);
		}
		$count = 0;
		// one at a time, as they can be large
		foreach ($ids->all() as $id) {
			$row = $db->select('*')->from($table)->where('id', '=', $id)->single();
			if ((string) $row['content'] === '' || (string) $row['extension'] === '') {
				continue;
			}
			$levels = $db->select('groupId, level')->from('core_acl_group')->where('aclId', '=', $row['acl_id'])->all();
			$ownerId = $db->selectSingleValue('id')->from('core_user')->where('id', '=', $row['user_id'])->single();
			self::save(
				(string) $row['name'] !== '' ? $row['name'] : go()->t("Template"),
				$row['filename'] ?? null,
				$row['content'],
				strtolower($row['extension']),
				$ownerId ? (string) $ownerId : null,
				array_column($levels, 'level', 'groupId')
			);
			$count++;
		}
		return $count;
	}

	/**
	 * @param array<int, int> $acl The permission level by group ID
	 */
	private static function save(string $name, ?string $fileName, string $content, string $extension, ?string $ownerId, array $acl): void
	{
		$blob = Blob::fromString($content);
		$blob->name = File::stripInvalidChars($name) . '.' . $extension;
		$blob->type = File::contentTypeOfExtension($extension) ?? 'application/octet-stream';
		if (!$blob->save()) {
			throw new SaveException($blob);
		}
		$template = new FileTemplate();
		$template->name = $name;
		$template->fileName = $fileName;
		$template->blobId = $blob->id;
		$template->setExtension($extension);
		if ($ownerId !== null) {
			$template->createdBy = $ownerId;
		}
		$template->setAcl($acl);
		if (!$template->save()) {
			throw new SaveException($template);
		}
	}
}
