<?php

namespace go\core\controller;

use go\core\Controller;
use go\core\exception\NotFound;
use go\core\fs\Blob as BlobModel;
use go\core\fs\File;
use go\core\jmap\Capabilities;
use go\core\jmap\exception\InvalidArguments;
use go\core\util\ArrayObject;
use ZipArchive;

/**
 * Blob methods that aren't in the JMAP core, like a zip file of several blobs
 */
class Blob extends Controller
{
	/**
	 * A zip file of blobs, like the attachments of an e-mail, as a new blob
	 *
	 * Files with the same name get a number, like "name (1).txt".
	 *
	 * @apiPermission Checked in Blob::findReadable(): every blob must be readable by the user.
	 * @apiReadOnly
	 * @param array{blobIds: string[], name?: string} $params The name of the zip file, without ".zip"
	 * @return ArrayObject With blobId, name and size of the zip file
	 * @throws InvalidArguments
	 * @throws NotFound When a blob doesn't exist or the user may not read it
	 */
	public function zip(array $params): ArrayObject
	{
		$blobIds = $params['blobIds'] ?? null;
		if (!is_array($blobIds) || !$blobIds || !array_is_list($blobIds) || array_filter($blobIds, fn($id) => !is_string($id))) {
			throw new InvalidArguments("blobIds must be a list of blob IDs");
		}
		if (count($blobIds) > Capabilities::get()->maxObjectsInGet) {
			throw new InvalidArguments("Too many blobs, the maximum is " . Capabilities::get()->maxObjectsInGet);
		}

		$blobs = [];
		foreach ($blobIds as $blobId) {
			$blob = BlobModel::findReadable($blobId);
			if (!$blob) {
				throw new NotFound("Blob " . $blobId . " not found");
			}
			$blobs[] = $blob;
		}

		$name = isset($params['name']) && is_string($params['name']) ? File::stripInvalidChars($params['name']) : '';
		$name = ($name !== '' ? $name : go()->t("Files")) . '.zip';

		$file = File::tempFile('zip');
		$zip = new ZipArchive();
		if ($zip->open($file->getPath(), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
			throw new \Exception("The zip file could not be created");
		}
		$names = [];
		foreach ($blobs as $blob) {
			$zip->addFile($blob->path(), self::uniqueName($blob->name ?: 'file', $names));
		}
		if (!$zip->close()) {
			throw new \Exception("The zip file could not be written");
		}

		$zipBlob = BlobModel::fromTmp($file);
		$zipBlob->name = $name;
		$zipBlob->type = 'application/zip';
		if (!$zipBlob->save()) {
			throw new \Exception("The zip file could not be saved");
		}

		return new ArrayObject(['blobId' => $zipBlob->id, 'name' => $zipBlob->name, 'size' => $zipBlob->size]);
	}

	/**
	 * A name that isn't in the zip file yet, like "name (1).txt" for a second "name.txt"
	 *
	 * @param string[] $names The names in the zip file, in lower case. The name is added.
	 */
	private static function uniqueName(string $name, array &$names): string
	{
		$name = File::stripInvalidChars($name);
		if ($name === '') {
			$name = 'file';
		}
		$dot = strrpos($name, '.');
		$base = $dot > 0 ? substr($name, 0, $dot) : $name;
		$extension = $dot > 0 ? substr($name, $dot) : '';
		$unique = $name;
		for ($i = 1; in_array(mb_strtolower($unique), $names, true); $i++) {
			$unique = $base . ' (' . $i . ')' . $extension;
		}
		$names[] = mb_strtolower($unique);
		return $unique;
	}
}
