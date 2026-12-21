<?php

namespace go\modules\community\files\mcp;

use go\modules\community\mcp\tool\ToolError;

/**
 * Download a file: it's stored as a blob, which get_blob reads
 */
class Download extends FilesTool
{
	public function getName(): string
	{
		return 'files_download';
	}

	public function getTitle(): string
	{
		return 'Download a file';
	}

	public function getDescription(): string
	{
		return 'Get the blobId of a file from files_list. Read its content with get_blob.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'string', 'description' => 'ID of the file, from files_list']
			],
			'required' => ['fileId'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$this->checkKey();
		$file = self::file($arguments['fileId'] ?? null);

		if (!$file->blobId) {
			throw new ToolError('Could not read file ' . $file->id);
		}

		// The user may read the blob with get_blob through the file, see Blob::findReadable()
		return self::fileToArray($file) + ['blobId' => $file->blobId, 'type' => $file->mediaType ?? 'application/octet-stream'];
	}
}
