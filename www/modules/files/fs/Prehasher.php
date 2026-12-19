<?php

namespace GO\Files\Fs;

use Exception;
use go\core\db\Query;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\util\DateTime;

/**
 * Puts every file and version of the files module in the blob store before the new files module replaces this one
 *
 * The new files module stores files as blobs. Hashing all files during that upgrade would take hours on a large
 * installation, so this class does it beforehand, in small batches from the PrehashJob cron job or at once from the CLI.
 * The results are in fs_file_blob and fs_version_blob, which reference the blobs, so garbage collection keeps them.
 *
 * A blob is a hard link to the file when the blob store is on the same file system, so it takes no extra disk space.
 * Writes into a file with more than one link first give it a copy of its own (see File::breakHardLink()), so a blob
 * keeps the content it was hashed from. A file that changed gets a new blob, and its old blob goes stale.
 */
final class Prehasher
{
	/**
	 * Rows per query
	 */
	const BATCH_SIZE = 200;

	/** Number of files and versions hashed in this run */
	public int $hashed = 0;

	/** Number of files and versions that were missing on disk in this run */
	public int $missing = 0;

	/** Bytes hashed in this run */
	public int $bytes = 0;

	private string $storagePath;

	/** Folder ID => path relative to the file storage path, or null when the folder doesn't exist */
	private array $folderPaths = [];

	public function __construct()
	{
		$this->storagePath = rtrim(go()->getDataFolder()->getPath(), '/') . '/';
	}

	/**
	 * Hash files and versions that have no blob yet, or that changed since they were hashed
	 *
	 * @param int|null $seconds Stop after this many seconds. Null to run until everything is hashed.
	 * @return bool True when everything is hashed, false when the time was up first
	 * @throws Exception
	 */
	public function run(?int $seconds = null): bool
	{
		$until = $seconds === null ? null : microtime(true) + $seconds;

		return $this->hashFiles($until) && $this->hashVersions($until);
	}

	/** Number of files and versions that changed on disk since they were hashed, found by {@see verify()} */
	public int $changed = 0;

	/**
	 * Forget the blob of files and versions that changed on disk since they were hashed, so {@see run()} hashes them again
	 *
	 * A file that was written outside GroupOffice, like by rsync --inplace, keeps its mtime and size in the database but
	 * gets another ctime, or another inode when it was replaced. The blob may then have changed too, when it's a hard link.
	 *
	 * @param int|null $seconds Stop after this many seconds. Null to check everything.
	 * @return bool True when everything is checked, false when the time was up first
	 * @throws Exception
	 */
	public function verify(?int $seconds = null): bool
	{
		$until = $seconds === null ? null : microtime(true) + $seconds;

		return $this->verifyFiles($until) && $this->verifyVersions($until);
	}

	/**
	 * Whether the file on disk is still the one that was hashed
	 */
	private function isUnchanged(string $path, array $row): bool
	{
		clearstatcache(true, $path);
		$stat = @stat($path);
		return $stat !== false && is_file($path) && (int) $stat['ino'] === (int) $row['inode'] && (int) $stat['ctime'] === (int) $row['ctime'];
	}

	/**
	 * @throws Exception
	 */
	private function verifyFiles(?float $until): bool
	{
		$lastId = 0;
		do {
			$rows = (new Query())
				->select('f.id, f.folder_id, f.name, fb.inode, fb.ctime')
				->from('fs_file_blob', 'fb')
				->join('fs_files', 'f', 'f.id = fb.fileId and fb.mtime = f.mtime and fb.size = f.size')
				->where('fb.fileId', '>', $lastId)
				->andWhere('fb.blobId is not null')
				->orderBy(['fb.fileId' => 'ASC'])
				->limit(self::BATCH_SIZE)
				->fetchMode(\PDO::FETCH_ASSOC)
				->all();

			foreach ($rows as $row) {
				if ($this->isTimeUp($until)) {
					return false;
				}
				$lastId = $row['id'];

				$folderPath = $this->folderPath((int) $row['folder_id']);
				if (isset($folderPath) && $this->isUnchanged($this->storagePath . $folderPath . $row['name'], $row)) {
					continue;
				}
				$this->changed++;
				go()->getDbConnection()->delete('fs_file_blob', ['fileId' => $row['id']])->execute();
			}
		} while (count($rows) === self::BATCH_SIZE);

		return true;
	}

	/**
	 * @throws Exception
	 */
	private function verifyVersions(?float $until): bool
	{
		$lastId = 0;
		do {
			$rows = (new Query())
				->select('v.id, v.path, vb.inode, vb.ctime')
				->from('fs_version_blob', 'vb')
				->join('fs_versions', 'v', 'v.id = vb.versionId')
				->where('vb.versionId', '>', $lastId)
				->andWhere('vb.blobId is not null')
				->orderBy(['vb.versionId' => 'ASC'])
				->limit(self::BATCH_SIZE)
				->fetchMode(\PDO::FETCH_ASSOC)
				->all();

			foreach ($rows as $row) {
				if ($this->isTimeUp($until)) {
					return false;
				}
				$lastId = $row['id'];

				$path = $this->storagePath . ltrim($row['path'], '/');
				if ($this->isInStorage($path) && $this->isUnchanged($path, $row)) {
					continue;
				}
				$this->changed++;
				go()->getDbConnection()->delete('fs_version_blob', ['versionId' => $row['id']])->execute();
			}
		} while (count($rows) === self::BATCH_SIZE);

		return true;
	}

	/**
	 * Count the files and versions, and how far pre-hashing is
	 *
	 * @return array{files: int, filesHashed: int, filesMissing: int, versions: int, versionsHashed: int,
	 *   versionsMissing: int, notLinkedBytes: int, sameFileSystem: bool}
	 */
	public function status(): array
	{
		$files = (int) (new Query())->selectSingleValue('count(*)')->from('fs_files')->single();
		$filesDone = (new Query())
			->select('sum(fb.blobId is not null) as hashed, sum(fb.blobId is null) as missing')
			->from('fs_file_blob', 'fb')
			->join('fs_files', 'f', 'f.id = fb.fileId')
			->where('fb.mtime = f.mtime and fb.size = f.size')
			->fetchMode(\PDO::FETCH_ASSOC)
			->single();

		$versions = (int) (new Query())->selectSingleValue('count(*)')->from('fs_versions')->single();
		$versionsDone = (new Query())
			->select('sum(blobId is not null) as hashed, sum(blobId is null) as missing')
			->from('fs_version_blob')
			->fetchMode(\PDO::FETCH_ASSOC)
			->single();

		// Each blob once, also when more files have the same content
		$notLinked = (new Query())
			->select('blobId')->from('fs_file_blob')->where('linked = 0 and blobId is not null')
			->union((new Query())->select('blobId')->from('fs_version_blob')->where('linked = 0 and blobId is not null'));
		$notLinkedBytes = (int) (new Query())
			->selectSingleValue('sum(b.size)')
			->from('core_blob', 'b')
			->join($notLinked, 'n', 'n.blobId = b.id')
			->single();

		return [
			'files' => $files,
			'filesHashed' => (int) $filesDone['hashed'],
			'filesMissing' => (int) $filesDone['missing'],
			'versions' => $versions,
			'versionsHashed' => (int) $versionsDone['hashed'],
			'versionsMissing' => (int) $versionsDone['missing'],
			'notLinkedBytes' => $notLinkedBytes,
			'sameFileSystem' => $this->isBlobStoreOnSameFileSystem()
		];
	}

	/**
	 * Check if the blob store is on the same file system as the files, so blobs can be hard links
	 *
	 * @return bool
	 */
	public function isBlobStoreOnSameFileSystem(): bool
	{
		$blobDir = $this->blobDir();
		return stat($this->storagePath)['dev'] === stat($blobDir)['dev'];
	}

	private function blobDir(): string
	{
		$dir = $this->storagePath . 'data';
		if (!is_dir($dir)) {
			mkdir($dir, 0775, true);
		}
		return $dir;
	}

	private function isTimeUp(?float $until): bool
	{
		return $until !== null && microtime(true) >= $until;
	}

	/**
	 * @throws Exception
	 */
	private function hashFiles(?float $until): bool
	{
		$lastId = 0;
		do {
			$rows = (new Query())
				->select('f.id, f.folder_id, f.name, f.mtime, f.size')
				->from('fs_files', 'f')
				->join('fs_file_blob', 'fb', 'fb.fileId = f.id', 'LEFT')
				->where('f.id', '>', $lastId)
				->andWhere('(fb.fileId is null or fb.mtime != f.mtime or fb.size != f.size)')
				->orderBy(['f.id' => 'ASC'])
				->limit(self::BATCH_SIZE)
				->fetchMode(\PDO::FETCH_ASSOC)
				->all();

			foreach ($rows as $row) {
				if ($this->isTimeUp($until)) {
					return false;
				}
				$lastId = $row['id'];

				$folderPath = $this->folderPath((int) $row['folder_id']);
				if (isset($folderPath)) {
					$result = $this->hash($this->storagePath . $folderPath . $row['name'], $row['name']);
				} else {
					$this->missing++;
					$result = null;
				}

				go()->getDbConnection()->replace('fs_file_blob', [
					'fileId' => $row['id'],
					'mtime' => $row['mtime'],
					'size' => $row['size'],
					'hashedAt' => new DateTime()
				] + ($result ?? ['blobId' => null, 'inode' => null, 'ctime' => null, 'linked' => false]))->execute();
			}
		} while (count($rows) === self::BATCH_SIZE);

		return true;
	}

	/**
	 * Versions don't change, so each is hashed once
	 *
	 * @throws Exception
	 */
	private function hashVersions(?float $until): bool
	{
		$lastId = 0;
		do {
			$rows = (new Query())
				->select('v.id, v.path')
				->from('fs_versions', 'v')
				->join('fs_version_blob', 'vb', 'vb.versionId = v.id', 'LEFT')
				->where('v.id', '>', $lastId)
				->andWhere('vb.versionId is null')
				->orderBy(['v.id' => 'ASC'])
				->limit(self::BATCH_SIZE)
				->fetchMode(\PDO::FETCH_ASSOC)
				->all();

			foreach ($rows as $row) {
				if ($this->isTimeUp($until)) {
					return false;
				}
				$lastId = $row['id'];

				$path = $this->storagePath . ltrim($row['path'], '/');
				// A version is named "<date>_<time>_<file name>"
				$name = preg_replace('/^\d{8}_\d{5,6}_/', '', basename($row['path']));
				if ($this->isInStorage($path)) {
					$result = $this->hash($path, $name);
				} else {
					$this->missing++;
					$result = null;
				}

				go()->getDbConnection()->replace('fs_version_blob', [
					'versionId' => $row['id'],
					'hashedAt' => new DateTime()
				] + ($result ?? ['blobId' => null, 'inode' => null, 'ctime' => null, 'linked' => false]))->execute();
			}
		} while (count($rows) === self::BATCH_SIZE);

		return true;
	}

	/**
	 * Paths come from the database. Never read outside the file storage.
	 */
	private function isInStorage(string $path): bool
	{
		return !str_contains($path, '/../') && !str_contains($path, "\0");
	}

	/**
	 * Path of a folder relative to the file storage path, ending with a slash
	 *
	 * @return string|null Null when the folder or one of its parents doesn't exist
	 */
	private function folderPath(int $folderId): ?string
	{
		if (array_key_exists($folderId, $this->folderPaths)) {
			return $this->folderPaths[$folderId];
		}

		$folder = (new Query())
			->select('parent_id, name')
			->from('fs_folders')
			->where('id', '=', $folderId)
			->fetchMode(\PDO::FETCH_ASSOC)
			->single();

		$path = null;
		if ($folder && \go\core\fs\FileSystemObject::isValidName($folder['name'])) {
			$parentPath = empty($folder['parent_id']) ? '' : $this->folderPath((int) $folder['parent_id']);
			if (isset($parentPath)) {
				$path = $parentPath . $folder['name'] . '/';
			}
		}

		// Keep the cache small: a run goes through the files ordered by ID, not by folder
		if (count($this->folderPaths) > 10000) {
			$this->folderPaths = [];
		}

		return $this->folderPaths[$folderId] = $path;
	}

	/**
	 * Put a file in the blob store
	 *
	 * The file is first linked (or copied when the blob store is on another file system) to a temporary file in the blob
	 * store, which is then hashed. The hash is of the content that was linked, also when the file is replaced meanwhile.
	 *
	 * @param string $path The file on disk
	 * @param string $name Name of the file, for a new blob
	 * @return array|null The row values, or null when the file doesn't exist
	 * @throws Exception
	 */
	private function hash(string $path, string $name): ?array
	{
		clearstatcache(true, $path);
		if (!is_file($path) || !\go\core\fs\FileSystemObject::isValidName($name)) {
			$this->missing++;
			return null;
		}

		$tmp = $this->blobDir() . '/.prehash-' . bin2hex(random_bytes(8));
		$linked = @link($path, $tmp);
		if ($linked) {
			$stat = stat($tmp);
		} else {
			$stat = stat($path);
			if (!copy($path, $tmp)) {
				throw new Exception("Could not copy '" . $path . "' to the blob store");
			}
		}

		try {
			$blob = Blob::fromTmp(new File($tmp));
			if ($blob->isNew()) {
				$blob->name = $name;
				$blob->type = (new File($path))->getContentType();
				$blob->modifiedAt = new DateTime('@' . $stat['mtime']);
			}
			if (!$blob->save()) {
				throw new Exception("Could not save blob of '" . $path . "': " . $blob->getValidationErrorsAsString());
			}
		} finally {
			if (file_exists($tmp)) {
				unlink($tmp);
			}
		}

		if ($linked) {
			// Linking and renaming change the ctime of the file. Use the values after that, unless the file was replaced.
			clearstatcache(true, $path);
			$after = @stat($path);
			if ($after !== false && $after['ino'] === $stat['ino']) {
				$stat = $after;
			}
		}

		$this->hashed++;
		$this->bytes += $stat['size'];

		clearstatcache(true, $blob->path());
		return [
			'blobId' => $blob->id,
			'inode' => $stat['ino'],
			'ctime' => $stat['ctime'],
			'linked' => $linked && @fileinode($blob->path()) === $stat['ino']
		];
	}
}
