<?php

namespace go\modules\community\mcp\tool;

use go\core\fs\Blob;
use go\core\fs\TextExtractor;
use go\core\fs\TextExtractorException;

/**
 * Read a file by its blobId, like an attachment of a comment or a note
 *
 * Text is returned in parts, so large log files can be read with offset and length, or searched. Gzip files are
 * decompressed. Images are returned as image content, so the model can see screenshots. Of office documents and PDF
 * files the text is extracted with {@see TextExtractor} and returned in parts like other text. "entry" reads one file
 * in a zip as it is stored, like the XML of a Word document, for example to check the tags of a document template.
 *
 * The type is detected from the content and not taken from the blob: a client like create_blob gives the stored type,
 * and blobs with the same content keep the name and type of the first upload.
 *
 * Access is the same as api/download.php: core has no permission per blob. The ID is the SHA-1 hash of the content,
 * so a key only knows it from an item it may read.
 */
class GetBlob extends Tool
{
	/**
	 * Default number of characters of text to return
	 */
	const DEFAULT_LENGTH = 100000;

	/**
	 * Maximum number of characters of text to return in one call
	 */
	const MAX_LENGTH = 500000;

	/**
	 * Maximum size of an image
	 */
	const MAX_IMAGE_SIZE = 5242880;

	/**
	 * Maximum decompressed size of a gzip file, and maximum size of the XML in a document or of the text of a PDF,
	 * that is read. The rest is ignored.
	 */
	const MAX_UNCOMPRESSED = 20971520;

	/**
	 * Maximum number of lines that match "search"
	 */
	const MAX_MATCHES = 200;

	/**
	 * Maximum length of a line that matches "search". Of a longer line each match is returned with the text around it.
	 */
	const MAX_LINE_LENGTH = 1000;

	/**
	 * Number of characters before and after a match in a long line
	 */
	const MATCH_CONTEXT = 150;

	/**
	 * Maximum number of file names in the error when an entry is not found
	 */
	const MAX_ENTRY_NAMES = 200;

	/**
	 * Image types that AI clients can show
	 */
	const IMAGE_TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

	/**
	 * Bytes checked to tell text from binary data
	 */
	private const SNIFF_SIZE = 8192;

	public function getName(): string
	{
		return 'get_blob';
	}

	public function getTitle(): string
	{
		return 'Read a file';
	}

	public function getDescription(): string
	{
		return 'Read a file by its blobId, like an attachment of a comment or a note. Text files are returned in parts: '
			. 'use offset and length to page, a negative offset to read the end, or search to get the matching lines '
			. 'with their line numbers. Gzip files (.gz) are decompressed. Of Word, Excel, PowerPoint, OpenDocument (docx, '
			. 'xlsx, pptx, odt, ods, odp) and PDF files the text is returned: spreadsheets as tab separated rows per sheet, '
			. 'slides and PDF pages with a line like "--- Page 2 ---". Use entry to read a file in a zip or document as it '
			. 'is stored, like "word/document.xml", for example to check the tags in a document template. Images (PNG, '
			. 'JPEG, GIF, WebP) up to 5 MB are returned as an image. Other binary files can\'t be read.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'blobId' => ['type' => 'string', 'description' => 'The blobId of the file'],
				'offset' => ['type' => 'integer', 'default' => 0, 'description' => 'Text and documents: character to start at. Negative counts from the end, for example -20000 for the last 20000 characters.'],
				'length' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LENGTH, 'default' => self::DEFAULT_LENGTH, 'description' => 'Text and documents: number of characters to return'],
				'search' => ['type' => 'string', 'description' => 'Text and documents: return the lines that contain this text (case insensitive) instead of a part of the file. At most ' . self::MAX_MATCHES . ' matches. Of a line longer than ' . self::MAX_LINE_LENGTH . ' characters, like the XML of a document, each match is returned with its offset and the text around it.'],
				'entry' => ['type' => 'string', 'description' => 'Zip files and documents (docx, xlsx, pptx, odt, ods, odp): read this file in the zip as it is stored instead of the text, like "word/document.xml" or "content.xml". offset, length and search work on it.'],
			],
			'required' => ['blobId'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$blobId = $arguments['blobId'] ?? null;
		$blob = Blob::findReadable($blobId);
		if (!$blob || !is_file($blob->path())) {
			throw new ToolError('File not found');
		}

		$offset = $arguments['offset'] ?? 0;
		$length = $arguments['length'] ?? self::DEFAULT_LENGTH;
		if (!is_int($offset)) {
			throw new ToolError('"offset" must be an integer');
		}
		if (!is_int($length) || $length < 1 || $length > self::MAX_LENGTH) {
			throw new ToolError('"length" must be between 1 and ' . self::MAX_LENGTH);
		}
		$search = $arguments['search'] ?? null;
		if (isset($search) && (!is_string($search) || $search === '')) {
			throw new ToolError('"search" must be a text');
		}
		$entry = $arguments['entry'] ?? null;
		if (isset($entry) && (!is_string($entry) || $entry === '')) {
			throw new ToolError('"entry" must be a text');
		}

		$info = ['blobId' => $blob->id, 'name' => $blob->name, 'type' => $blob->type, 'size' => $blob->size];

		if (isset($entry)) {
			$data = $this->readEntry($blob, $entry, $info);
			return $info + (isset($search) ? $this->search($blob->path(), $data, $search) : $this->readText($blob->path(), $data, $offset, $length));
		}

		// Detected from the content, because the stored type may be wrong. See the class comment.
		$imageType = mime_content_type($blob->path());
		if (in_array($imageType, self::IMAGE_TYPES, true)) {
			if ($blob->size > self::MAX_IMAGE_SIZE) {
				throw new ToolError('The image is larger than 5 MB');
			}
			return $info + ['image' => base64_encode(file_get_contents($blob->path())), 'mimeType' => $imageType];
		}

		// The text when it is not read from the file itself
		$data = null;

		$format = TextExtractor::detectFormat($blob->path());
		if (in_array($format, TextExtractor::FORMATS, true)) {
			$data = $this->extract($blob, $format, $info);
		} else {
			$head = $this->readHead($blob->path(), self::SNIFF_SIZE);
			if (str_starts_with($head, "\x1f\x8b")) {
				$info['decompressed'] = true;
				$data = $this->readHead('compress.zlib://' . $blob->path(), self::MAX_UNCOMPRESSED + 1);
				if (strlen($data) > self::MAX_UNCOMPRESSED) {
					$data = substr($data, 0, self::MAX_UNCOMPRESSED);
					$info['truncated'] = 'Only the first ' . self::MAX_UNCOMPRESSED . ' bytes of the decompressed file are read';
				}
				$head = substr($data, 0, self::SNIFF_SIZE);
			}
			if (str_contains($head, "\0")) {
				$error = 'The file "' . $blob->name . '" is binary (' . $blob->type . ') and can\'t be read as text';
				if ($format === 'zip') {
					$error .= '. It is a zip file: use entry to read a file in it. The files in it are: '
						. implode(', ', TextExtractor::listEntries($blob->path(), self::MAX_ENTRY_NAMES));
				}
				throw new ToolError($error);
			}
		}

		if (isset($search)) {
			return $info + $this->search($blob->path(), $data, $search);
		}
		return $info + $this->readText($blob->path(), $data, $offset, $length);
	}

	/**
	 * Read a file in a zip as it is stored
	 *
	 * @param array $info Gets "entry" and "truncated" when only a part was read
	 */
	private function readEntry(Blob $blob, string $entry, array &$info): string
	{
		$extractor = new TextExtractor(self::MAX_UNCOMPRESSED);
		try {
			$data = $extractor->readEntry($blob->path(), $entry);
		} catch (TextExtractorException $e) {
			throw new ToolError('"entry" can only be used with zip files and documents like docx, xlsx, pptx, odt, ods and odp. "' . $blob->name . '" is not a zip file.');
		}
		if ($data === null) {
			throw new ToolError('"' . $blob->name . '" has no file "' . $entry . '". The files in it are: '
				. implode(', ', TextExtractor::listEntries($blob->path(), self::MAX_ENTRY_NAMES)));
		}
		if (str_contains(substr($data, 0, self::SNIFF_SIZE), "\0")) {
			throw new ToolError('The file "' . $entry . '" in "' . $blob->name . '" is binary and can\'t be read as text');
		}

		$info['entry'] = $entry;
		if ($extractor->truncated) {
			$info['truncated'] = 'Only the first ' . self::MAX_UNCOMPRESSED . ' bytes of the file in the zip are read';
		}
		return $data;
	}

	/**
	 * Extract the text of an office document or PDF file
	 *
	 * @param string $format One of {@see TextExtractor::FORMATS}
	 * @param array $info Gets "extracted" with the format and "truncated" when only a part was read
	 */
	private function extract(Blob $blob, string $format, array &$info): string
	{
		$extractor = new TextExtractor(self::MAX_UNCOMPRESSED);
		try {
			$text = $extractor->extract($blob->path());
		} catch (TextExtractorException $e) {
			throw new ToolError('The text of "' . $blob->name . '" could not be read: ' . $e->getMessage());
		}
		if ($format === 'pdf' && $text === '') {
			throw new ToolError('The PDF "' . $blob->name . '" has no text. It is probably a scan, which can\'t be read.');
		}

		$info['extracted'] = $format;
		if ($extractor->truncated) {
			$info['truncated'] = 'The document is larger than the limit. Only the first part is read.';
		}
		return $text;
	}

	/**
	 * An image is returned as image content. Text and matching lines stay in the structured content, because clients
	 * like Claude Code show only the structured content when a tool returns it.
	 */
	public function toResult(array $result): array
	{
		if (!isset($result['image'])) {
			return parent::toResult($result);
		}

		$info = array_diff_key($result, ['image' => 1]);
		return [
			'content' => [
				['type' => 'text', 'text' => self::encode($info)],
				['type' => 'image', 'data' => $result['image'], 'mimeType' => $result['mimeType']]
			],
			'structuredContent' => $info
		];
	}

	/**
	 * Read a part of the text
	 *
	 * Offset and length are counted in bytes. The returned text has invalid UTF-8, like a character that was cut in
	 * half, replaced.
	 *
	 * @param string|null $data The text, or null to read it from the file
	 */
	private function readText(string $path, ?string $data, int $offset, int $length): array
	{
		$total = $data === null ? filesize($path) : strlen($data);
		$start = $offset < 0 ? max(0, $total + $offset) : min($offset, $total);
		$text = $data === null ? $this->readHead($path, $length, $start) : substr($data, $start, $length);

		return [
			'offset' => $start,
			'length' => strlen($text),
			'total' => $total,
			'hasMore' => $start + strlen($text) < $total,
			'text' => mb_scrub($text, 'UTF-8')
		];
	}

	/**
	 * Find the lines that contain a text
	 *
	 * @param string|null $data The text, or null to read it from the file
	 */
	private function search(string $path, ?string $data, string $search): array
	{
		if ($data === null) {
			$handle = @fopen($path, 'rb');
		} else {
			$handle = fopen('php://temp', 'w+b');
			if ($handle !== false) {
				fwrite($handle, $data);
				rewind($handle);
			}
		}
		if ($handle === false) {
			throw new ToolError('The file could not be read');
		}

		$matches = [];
		$lineNo = 0;
		$position = 0;
		$more = false;
		try {
			while (($line = fgets($handle)) !== false) {
				$lineNo++;
				$lineStart = $position;
				$position += strlen($line);
				if (stripos($line, $search) === false) {
					continue;
				}
				$line = rtrim($line, "\r\n");
				if (strlen($line) <= self::MAX_LINE_LENGTH) {
					if (count($matches) == self::MAX_MATCHES) {
						$more = true;
						break;
					}
					$matches[] = ['line' => $lineNo, 'text' => mb_scrub($line, 'UTF-8')];
					continue;
				}

				// A long line, like the XML of a document that has no line breaks. The offset can be used to read more.
				$pos = 0;
				while (($pos = stripos($line, $search, $pos)) !== false) {
					if (count($matches) == self::MAX_MATCHES) {
						$more = true;
						break 2;
					}
					$start = max(0, $pos - self::MATCH_CONTEXT);
					$matches[] = [
						'line' => $lineNo,
						'offset' => $lineStart + $pos,
						'text' => mb_scrub(substr($line, $start, $pos - $start + strlen($search) + self::MATCH_CONTEXT), 'UTF-8')
					];
					$pos += strlen($search);
				}
			}
		} finally {
			fclose($handle);
		}

		return ['search' => $search, 'matchCount' => count($matches), 'hasMore' => $more, 'matches' => $matches];
	}

	/**
	 * Read at most $length bytes from a file or stream
	 */
	private function readHead(string $path, int $length, int $offset = 0): string
	{
		$handle = @fopen($path, 'rb');
		if ($handle === false) {
			throw new ToolError('The file could not be read');
		}
		try {
			if ($offset > 0) {
				fseek($handle, $offset);
			}
			$data = '';
			while (strlen($data) < $length && !feof($handle)) {
				$chunk = fread($handle, min(65536, $length - strlen($data)));
				if ($chunk === false || $chunk === '') {
					break;
				}
				$data .= $chunk;
			}
			return $data;
		} finally {
			fclose($handle);
		}
	}
}
