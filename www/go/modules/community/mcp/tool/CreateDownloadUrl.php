<?php

namespace go\modules\community\mcp\tool;

use go\core\fs\Blob;
use go\modules\community\mcp\model\DownloadToken;
use go\modules\community\mcp\OAuth;

/**
 * A URL to download the original file of a blob with curl, like an attachment of an e-mail
 *
 * get_blob returns the text of a document, not its bytes. An AI assistant that can run commands, like Codex or Claude
 * Code, saves the file itself with this URL, so it doesn't pass through the model as base64. The URL works once, for
 * a few minutes.
 *
 * Access is the same as get_blob: core has no permission per blob. The ID is the SHA-1 hash of the content, so a key
 * only knows it from an item it may read. Read-only keys may use it too.
 */
class CreateDownloadUrl extends Tool
{
	/**
	 * Maximum size of a file, like an attachment of email_attachment
	 */
	const MAX_SIZE = 52428800;

	public function getName(): string
	{
		return 'create_download_url';
	}

	public function getTitle(): string
	{
		return 'Get a URL to download a file';
	}

	public function getDescription(): string
	{
		return 'Get a URL to download the original file of a blobId, like an e-mail attachment from email_attachment or a '
			. 'file from files_download, to save it locally byte for byte. Run the returned curl command with the path to '
			. 'save it to, and compare the SHA-256 checksum. The URL works once, for ' . (DownloadToken::LIFETIME / 60)
			. ' minutes. At most 50 MB. Only when you can run commands with network access; to read the text use get_blob.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'blobId' => ['type' => 'string', 'description' => 'The blobId of the file'],
				'name' => ['type' => 'string', 'description' => 'File name of the download, like the name that email_attachment returns. Default: the name of the blob.'],
			],
			'required' => ['blobId'],
			'additionalProperties' => false
		];
	}

	/**
	 * It only stores a token to read a file that the key can already read with get_blob
	 */
	public function isReadOnly(): bool
	{
		return true;
	}

	public function call(array $arguments): array
	{
		$blobId = $arguments['blobId'] ?? null;
		$blob = Blob::findReadable($blobId);
		if (!$blob || !is_file($blob->path())) {
			throw new ToolError('File not found');
		}
		if ($blob->size > self::MAX_SIZE) {
			throw new ToolError('The file is larger than 50 MB');
		}

		// Blobs with the same content keep the name of the first upload, so the caller may give the name it knows
		$name = CreateBlob::checkName($arguments['name'] ?? $blob->name);
		try {
			$type = CreateBlob::checkType($blob->type);
		} catch (ToolError $e) {
			$type = 'application/octet-stream';
		}

		$download = DownloadToken::create($this->key, $blob->id, $name, $type);
		$url = OAuth::pageUrl('download/' . $download['token']);

		return [
			'url' => $url,
			'expiresAt' => $download['expiresAt']->format('c'),
			'name' => $name,
			'type' => $type,
			'size' => (int) $blob->size,
			'sha256' => hash_file('sha256', $blob->path()),
			'command' => "curl -sSf -o <path> '" . $url . "'"
		];
	}
}
