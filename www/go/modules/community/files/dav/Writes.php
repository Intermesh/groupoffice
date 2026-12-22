<?php

namespace go\modules\community\files\dav;

use go\core\exception\Forbidden as CoreForbidden;
use go\core\fs\Blob;
use go\core\fs\File as FsFile;
use go\core\orm\exception\SaveException;
use go\core\util\DateTime;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FileExists;
use go\modules\community\files\service\FileLocked;
use go\modules\community\files\service\FileNodeFilesService;
use go\modules\community\files\service\QuotaExceeded;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\InsufficientStorage;
use Sabre\DAV\Exception\Locked;

/**
 * What the changes through WebDAV share: the errors as WebDAV knows them, names and uploads
 */
final class Writes
{
	/**
	 * The size that the client says the upload has, null when it doesn't. {@see WritePlugin} sets it for each upload.
	 */
	public static ?int $expectedSize = null;

	/**
	 * Run a change, with the exceptions of the files module as those of WebDAV
	 *
	 * @template T
	 * @param callable(): T $change
	 * @return T
	 */
	public static function run(callable $change): mixed
	{
		try {
			return $change();
		} catch (CoreForbidden $e) {
			throw new Forbidden($e->getMessage(), 0, $e);
		} catch (FileLocked) {
			throw new Locked();
		} catch (QuotaExceeded $e) {
			throw new InsufficientStorage($e->getMessage(), 0, $e);
		} catch (FileExists $e) {
			throw new Conflict($e->getMessage(), 0, $e);
		} catch (SaveException|\InvalidArgumentException $e) {
			throw new BadRequest($e->getMessage(), 0, $e);
		}
	}

	/**
	 * Run changes that must all succeed
	 *
	 * @template T
	 * @param callable(): T $changes
	 * @return T
	 */
	public static function transaction(callable $changes): mixed
	{
		$db = go()->getDbConnection();
		$db->beginTransaction();
		try {
			$result = $changes();
			$db->commit();
			return $result;
		} catch (\Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			throw $e;
		}
	}

	public static function save(FileNode $node): void
	{
		self::run(fn() => FileNodeFilesService::save($node));
	}

	/**
	 * A name from the client as the files module stores it
	 *
	 * @throws Forbidden When a file or folder can't have the name
	 */
	public static function validName(string $name): string
	{
		$name = Directory::normalizeName($name);
		if (!FileNode::isValidName($name)) {
			throw new Forbidden(go()->t("This name can't be used for a file or folder", "community", "files"));
		}
		return $name;
	}

	/**
	 * Store the content of an upload
	 *
	 * @param resource|string|null $data
	 * @throws BadRequest When the connection broke, so a part of the file doesn't replace the whole one
	 */
	public static function upload($data, string $name): Blob
	{
		$expected = self::$expectedSize;
		self::$expectedSize = null;

		$tmp = FsFile::tempFile('upload');
		try {
			$size = file_put_contents($tmp->getPath(), $data ?? '');
			if ($size === false) {
				throw new \Exception("Could not store the upload of " . $name);
			}
			if ($expected !== null && $expected !== $size) {
				throw new BadRequest("The upload isn't complete: " . $size . " of " . $expected . " bytes");
			}
			return Blob::fromUpload($tmp, $name, new DateTime());
		} finally {
			if ($tmp->exists()) {
				$tmp->delete();
			}
		}
	}
}
