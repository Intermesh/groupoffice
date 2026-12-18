<?php

namespace GO\Files\Mcp;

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

		try {
			$blob = $file->getBlob();
		} catch (\Exception $e) {
			throw new ToolError('Could not read file ' . $file->id . ': ' . $e->getMessage());
		}

		return self::fileToArray($file) + ['blobId' => $blob->id, 'type' => $blob->type];
	}
}
