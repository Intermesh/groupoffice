<?php

namespace GO\Files\Mcp;

use go\core\util\StringUtil;
use go\modules\community\mcp\tool\ToolError;

/**
 * Read the text of a file from the content index of the filesearch module, the "Content preview" in the web client
 *
 * The index has text that get_blob can't extract, like the OCR text of scanned PDFs and images, and the text of old
 * Word and Excel files. Only listed when the filesearch module is available, see
 * {@see FilesToolProvider::hasContentIndex()}.
 *
 * The index is read with a query on its table, so no class of the filesearch module is loaded: it's encoded in
 * releases. The index has the permissions of the file, which are checked with {@see FilesTool::file()}.
 */
class FileContent extends FilesTool
{
	const DEFAULT_LENGTH = 100000;

	const MAX_LENGTH = 500000;

	public function getName(): string
	{
		return 'files_content';
	}

	public function getTitle(): string
	{
		return 'Read the indexed text of a file';
	}

	public function getDescription(): string
	{
		return 'Read the text of a file from the content index, the "Content preview" in GroupOffice. The index also has '
			. 'the text of scanned PDFs and images (OCR) and of old Word and Excel files (doc, xls), which get_blob can\'t '
			. 'read. Files are indexed every night, so a new file may not be indexed yet: then read it with files_download '
			. 'and get_blob. "outdated" is true when the file was changed after it was indexed. Use offset and length to '
			. 'read long texts in parts.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'string', 'description' => 'ID of the file, from files_list or files_search'],
				'offset' => ['type' => 'integer', 'minimum' => 0, 'default' => 0, 'description' => 'Character to start at'],
				'length' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LENGTH, 'default' => self::DEFAULT_LENGTH, 'description' => 'Number of characters to return']
			],
			'required' => ['fileId'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$this->checkKey();
		$file = self::file($arguments['fileId'] ?? null);

		$offset = $arguments['offset'] ?? 0;
		$length = $arguments['length'] ?? self::DEFAULT_LENGTH;
		if (!is_int($offset) || $offset < 0) {
			throw new ToolError('"offset" must be 0 or more');
		}
		if (!is_int($length) || $length < 1 || $length > self::MAX_LENGTH) {
			throw new ToolError('"length" must be between 1 and ' . self::MAX_LENGTH);
		}

		try {
			$index = go()->getDbConnection()
				->select(['text', 'mtime'])
				->from('fs_filesearch')
				->where(['id' => $file->id])
				->single();
		} catch (\Exception $e) {
			throw new ToolError('Could not read the content index: ' . $e->getMessage());
		}

		$result = self::fileToArray($file);
		if (!$index) {
			return $result + [
				'indexed' => false,
				'message' => 'This file isn\'t indexed yet. Read it with files_download and get_blob.'
			];
		}

		// The index is HTML
		$text = StringUtil::htmlToText((string) $index['text']);
		$total = mb_strlen($text);
		$start = min($offset, $total);
		$part = mb_substr($text, $start, $length);

		return $result + [
			'indexed' => true,
			'outdated' => (int) $index['mtime'] !== (int) $file->mtime,
			'offset' => $start,
			'length' => mb_strlen($part),
			'total' => $total,
			'hasMore' => $start + mb_strlen($part) < $total,
			'text' => $part
		];
	}
}
