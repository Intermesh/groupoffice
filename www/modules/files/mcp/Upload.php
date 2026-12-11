<?php

namespace GO\Files\Mcp;

use GO\Base\Model\Acl;
use GO\Files\Model\File;
use go\core\fs\Blob;
use go\modules\business\mcp\tool\ToolError;

/**
 * Save a blob, like one of create_blob or get_blob, as a file in a folder
 *
 * An existing file is never overwritten: a number is added to the name.
 */
class Upload extends FilesTool
{
	public function getName(): string
	{
		return 'files_upload';
	}

	public function getTitle(): string
	{
		return 'Upload a file';
	}

	public function getDescription(): string
	{
		return 'Save a file in a folder from files_list. Upload the content with create_blob first and give its blobId. '
			. 'A blobId of an attachment works too. When the folder has a file with the same name, a number is added to '
			. 'the name.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'folderId' => ['type' => 'string', 'description' => 'ID of the folder'],
				'blobId' => ['type' => 'string', 'description' => 'The blobId of the content, from create_blob'],
				'name' => ['type' => 'string', 'description' => 'File name with extension. Default: the name of the blob.']
			],
			'required' => ['folderId', 'blobId'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * It only adds a file
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$this->checkKey(true);
		$folder = self::folder($arguments['folderId'] ?? null, Acl::CREATE_PERMISSION);

		$blobId = $arguments['blobId'] ?? null;
		$blob = Blob::isValidId($blobId) ? Blob::findById($blobId) : null;
		if (!$blob || !is_file($blob->path())) {
			throw new ToolError('Blob "' . (is_string($blobId) ? $blobId : '') . '" wasn\'t found. Upload the content with create_blob.');
		}
		$name = self::name($arguments['name'] ?? $blob->name);

		if (!File::checkQuota((int) $blob->size)) {
			throw new ToolError('There is not enough disk space for this file');
		}

		// The blob stays: the file gets a copy, because adding a file moves it. The moved file object gets the new path,
		// so only the temporary path is cleaned up.
		$tmp = \GO\Base\Fs\File::tempFile('', 'upload');
		$tmpPath = $tmp->path();
		try {
			if (!copy($blob->path(), $tmpPath)) {
				throw new ToolError('Could not read blob ' . $blob->id);
			}
			$file = $folder->addFilesystemFile($tmp, true, $name);
		} catch (ToolError $e) {
			throw $e;
		} catch (\Exception $e) {
			throw new ToolError('Could not save file "' . $name . '": ' . $e->getMessage());
		} finally {
			if (is_file($tmpPath)) {
				unlink($tmpPath);
			}
		}

		return ['folderId' => (string) $folder->id] + self::fileToArray($file);
	}
}
