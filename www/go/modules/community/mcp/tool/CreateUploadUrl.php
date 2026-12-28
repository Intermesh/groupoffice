<?php

namespace go\modules\community\mcp\tool;

use go\modules\community\mcp\model\UploadToken;
use go\modules\community\mcp\OAuth;

/**
 * A URL to upload one local file with curl, so it doesn't pass through the model as base64
 *
 * For AI assistants that can run commands, like Claude Code. The URL works once, for a few minutes.
 */
class CreateUploadUrl extends Tool
{
	public function getName(): string
	{
		return 'create_upload_url';
	}

	public function getTitle(): string
	{
		return 'Get a URL to upload a file';
	}

	public function getDescription(): string
	{
		return 'Get a URL to upload a local file, like a PDF, without sending its content through this tool. Run the '
			. 'returned curl command with the path of the file; it returns the blobId as JSON. Use it like a blobId of '
			. 'create_blob, also for images inside a text. The URL works once, for ' . (UploadToken::LIFETIME / 60) . ' minutes. At most 5 MB. Only when '
			. 'you can run commands; otherwise use create_blob.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'name' => ['type' => 'string', 'description' => 'File name with extension, like "invoice.pdf"'],
				'type' => ['type' => 'string', 'description' => 'Media type, like "application/pdf"'],
			],
			'required' => ['name', 'type'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * It only adds a file that nothing uses yet
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$name = CreateBlob::checkName($arguments['name'] ?? null);
		$type = CreateBlob::checkType($arguments['type'] ?? null);

		$upload = UploadToken::create($this->key, $name, $type);
		$url = OAuth::pageUrl('upload/' . $upload['token']);

		return [
			'url' => $url,
			'expiresAt' => $upload['expiresAt']->format('c'),
			'command' => "curl -sS -H 'Content-Type: application/octet-stream' --data-binary @<path> '" . $url . "'"
		];
	}
}
