<?php

namespace go\modules\community\files\dav;

use go\core\util\DateTime;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileVersion;

/**
 * The files that Microsoft Office, LibreOffice and macOS make next to a document, and how Office saves with them
 *
 * On a network drive, Office saves "report.docx" in steps: it writes the new content to a temporary file, renames
 * "report.docx" to another temporary name, renames the temporary file to "report.docx" and deletes the old one. As it is,
 * the document would be a new file after every save, without its versions, links and share links. So the first rename is
 * remembered for a while, and at the second the two files change places: the document stays the same file and gets the
 * new content, and the temporary one has the old content under the name that Office deletes.
 */
final class TemporaryFile
{
	/** How long a document may be away, in seconds. Saving takes a few seconds, more for a big file. */
	private const SWAP_TTL = 600;

	/** How long ago a program can have made a file to save another one, in seconds */
	private const NEW_FILE_AGE = 3600;

	/**
	 * Whether a file with this name can be deleted without the trash: only names that no user gives a file
	 */
	public static function isTemporary(string $name): bool
	{
		return $name === '.DS_Store'
			// the lock file of Office, and the metadata of macOS
			|| str_starts_with($name, '~$') || str_starts_with($name, '._')
			// Word, and Excel and PowerPoint
			|| preg_match('/^~WR[A-Z]\d{4}\.tmp$/i', $name) || preg_match('/^([0-9A-F]{8}|ppt[0-9A-F]{1,4})\.tmp$/i', $name)
			// LibreOffice
			|| (str_starts_with($name, '.~lock.') && str_ends_with($name, '#')) || preg_match('/^lu\d+[0-9a-z]+\.tmp$/', $name);
	}

	/**
	 * Whether the file was made a moment ago and has no versions, so nobody used it yet
	 */
	public static function isJustMade(FileNode $file): bool
	{
		return $file->created !== null && $file->created > new DateTime('-' . self::NEW_FILE_AGE . ' seconds')
			&& !FileVersion::find()->where('nodeId', '=', $file->id)->single();
	}

	/**
	 * Whether a file can be deleted without the trash. Besides the names of {@see isTemporary()} that's an empty file that
	 * was just made: Finder makes one to see if it can write, and deletes it before the real copy.
	 */
	public static function skipsTrash(FileNode $file): bool
	{
		return !$file->isDirectory()
			&& (self::isTemporary($file->name) || ($file->getSize() === 0 && self::isJustMade($file)));
	}

	/**
	 * Whether a program gives a document this name while it saves. Excel also uses eight characters without extension,
	 * which can be a file of a user, like a date.
	 */
	private static function isBackupName(string $name): bool
	{
		return self::isTemporary($name) || preg_match('/^[0-9A-F]{8}$/', $name)
			// a safe save of macOS
			|| preg_match('/\.sb-[0-9a-f]{8}-\w+$/', $name);
	}

	private static function key(string $folderId, string $name): string
	{
		return 'files-dav-swap-' . sha1(go()->getUserId() . '/' . $folderId . '/' . $name);
	}

	/**
	 * Remember a document that gets a temporary name
	 */
	public static function renamed(FileNode $file, string $oldName): void
	{
		if ($file->parentId !== null && self::isBackupName($file->name) && !self::isBackupName($oldName)) {
			go()->getCache()->set(self::key($file->parentId, $oldName), $file->id, true, self::SWAP_TTL);
		}
	}

	/**
	 * The document that had the name just before and now has a temporary name, null when there's none
	 */
	private static function findOriginal(string $folderId, string $name): ?FileNode
	{
		$id = go()->getCache()->get(self::key($folderId, $name));
		$original = $id ? self::load((string) $id) : null;
		return $original && $original->parentId === $folderId && !$original->isDirectory() && self::isBackupName($original->name)
			? $original : null;
	}

	/** Not the one that the request loaded already, which must not have half of a change */
	private static function load(string $id): ?FileNode
	{
		return FileNode::find()->where('node.id', '=', $id)->single() ?: null;
	}

	/**
	 * Finish the save of a document: the file moves to the name that the document had
	 *
	 * @return bool False when it's no such save, so the file just moves
	 */
	public static function swap(FileNode $file, FileNode $folder, string $name): bool
	{
		$original = self::findOriginal($folder->id, $name);
		$file = $original && $original->id !== $file->id ? self::load($file->id) : null;
		if (!$file || !$original->getMyRights()['mayModifyContent']
			|| !$file->getMyRights()[$file->parentId === $folder->id ? 'mayRename' : 'mayDelete']) {
			// Sabre moves the file, or refuses it
			return false;
		}

		try {
			Writes::transaction(function () use ($file, $original, $folder, $name) {
				$oldBlobId = $original->blobId;
				$backupName = $original->name;
				$original->replaceContent($file->blobId);
				$original->name = $name;
				Writes::save($original);

				$file->blobId = $oldBlobId;
				$file->parentId = $folder->id;
				$file->name = $backupName;
				Writes::save($file);
			});
		} catch (\go\modules\community\files\service\QuotaExceeded|\Sabre\DAV\Exception\InsufficientStorage) {
			// both contents don't fit for a moment: saving is more important than the versions
			return false;
		}
		go()->getCache()->delete(self::key($folder->id, $name));
		return true;
	}
}
