<?php

namespace go\modules\community\mcp\tool;

use go\core\fs\Blob;

/**
 * Upload a file, like a document the model wrote, to attach it to an item
 *
 * The blob is removed automatically when nothing uses it.
 */
class CreateBlob extends Tool
{
	/**
	 * Maximum size of a file
	 */
	const MAX_SIZE = 5242880;

	public function getName(): string
	{
		return 'create_blob';
	}

	public function getTitle(): string
	{
		return 'Upload a file';
	}

	public function getDescription(): string
	{
		return 'Upload a file, like a document you wrote, and get its blobId. Attach it to an item with jmap_write, for '
			. 'example Project3/set update with "attachments": [{"blobId": "..."}]. To show an image inside the text '
			. 'of a note or comment, use "/api/download.php?blob=<blobId>" as the image URL in the HTML or Markdown; it is '
			. 'then stored with the item automatically. Give the content as text, or as base64 for binary files. At most 5 MB.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'name' => ['type' => 'string', 'description' => 'File name with extension, like "functional-design.md"'],
				'type' => ['type' => 'string', 'description' => 'Media type, like "text/markdown". Default "text/plain".'],
				'content' => ['type' => 'string', 'description' => 'The content as text'],
				'contentBase64' => ['type' => 'string', 'description' => 'The content in base64, for binary files'],
			],
			'required' => ['name'],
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
		$name = self::checkName($arguments['name'] ?? null);

		if (isset($arguments['contentBase64'])) {
			$data = is_string($arguments['contentBase64']) ? base64_decode($arguments['contentBase64'], true) : false;
			if ($data === false) {
				throw new ToolError('"contentBase64" is not valid base64');
			}
		} else if (isset($arguments['content']) && is_string($arguments['content'])) {
			$data = $arguments['content'];
		} else {
			throw new ToolError('Give "content" or "contentBase64"');
		}

		return self::save($data, $name, self::checkType($arguments['type'] ?? 'text/plain'));
	}

	/**
	 * Check a file name, which may not have a path
	 *
	 * @throws ToolError
	 */
	public static function checkName(mixed $name): string
	{
		if (!is_string($name) || trim($name) === '' || str_contains($name, '/') || str_contains($name, "\0")) {
			throw new ToolError('"name" must be a file name');
		}
		return mb_substr(trim($name), 0, 190);
	}

	/**
	 * Check a media type, like "text/plain"
	 *
	 * @throws ToolError
	 */
	public static function checkType(mixed $type): string
	{
		if (!is_string($type) || !preg_match('~^[a-z0-9.+-]+/[a-z0-9.+-]+$~i', $type)) {
			throw new ToolError('"type" must be a media type, like "text/plain"');
		}
		return $type;
	}

	/**
	 * Save the content as a blob
	 *
	 * @return array{blobId: string, name: string, type: string, size: int}
	 * @throws ToolError
	 */
	public static function save(string $data, string $name, string $type): array
	{
		if (strlen($data) > self::MAX_SIZE) {
			throw new ToolError('The file is larger than 5 MB');
		}

		$blob = Blob::fromString($data);
		// A blob with the same content may exist already, like someone else's attachment. Its name and type stay.
		if ($blob->isNew()) {
			$blob->name = $name;
			$blob->type = $type;
			if (!$blob->save()) {
				throw new ToolError('The file could not be saved');
			}
		}

		return ['blobId' => $blob->id, 'name' => $blob->name, 'type' => $blob->type, 'size' => $blob->size];
	}
}
