<?php

namespace go\modules\community\documentserver\agent;

/**
 * The changes an AI assistant can make in a text document
 *
 * Operations are data: they are checked here and again by the editor plugin, and never run as code. Every change is
 * made as a tracked change with the assistant as author, so the user can accept or reject it.
 *
 * - replaceText: replace text in a paragraph. "find" must occur exactly once in the paragraph, so a change that
 *   someone made in the meantime makes the operation fail instead of changing the wrong text. An empty "replace"
 *   deletes the text.
 * - insertParagraphs: insert paragraphs after an element, or at the start with "after": -1. Lines in "text" become
 *   paragraphs.
 * - addComment: comment on a paragraph, or on text in it.
 * - insertImage: insert an image file of GroupOffice in a paragraph of its own after an element, or at the start with
 *   "after": -1. "width" is in millimetres; the height follows. See {@see Images} for the image itself.
 *
 * Paragraph numbers are the "index" of the elements that document_read returns.
 */
final class Operations
{
	public const MAX_OPERATIONS = 50;

	public const MAX_TEXT_LENGTH = 20000;

	public const MAX_FIND_LENGTH = 1000;

	public const TYPES = ['replaceText', 'insertParagraphs', 'addComment', 'insertImage'];

	/**
	 * Width of an image in millimetres
	 */
	public const MIN_IMAGE_WIDTH = 5;
	public const MAX_IMAGE_WIDTH = 500;

	public const MAX_DESCRIPTION_LENGTH = 500;

	/**
	 * Check and normalise operations from an AI client
	 *
	 * @param mixed $operations
	 * @return array[] Only the known keys of each operation. The image of insertImage is added by {@see Images}.
	 * @throws \InvalidArgumentException With a message for the AI client
	 */
	public static function check(mixed $operations): array
	{
		if (!is_array($operations) || !array_is_list($operations) || empty($operations)) {
			throw new \InvalidArgumentException('"operations" must be a list with at least one operation');
		}
		if (count($operations) > self::MAX_OPERATIONS) {
			throw new \InvalidArgumentException('At most ' . self::MAX_OPERATIONS . ' operations per call');
		}

		$checked = [];
		foreach ($operations as $i => $op) {
			$at = 'Operation ' . $i . ': ';
			if (!is_array($op) || !is_string($op['type'] ?? null) || !in_array($op['type'], self::TYPES, true)) {
				throw new \InvalidArgumentException($at . '"type" must be one of ' . implode(', ', self::TYPES));
			}

			$checked[] = match ($op['type']) {
				'replaceText' => [
					'type' => 'replaceText',
					'paragraph' => self::index($op, 'paragraph', $at, 0),
					'find' => self::text($op, 'find', $at, self::MAX_FIND_LENGTH, false, false),
					'replace' => self::text($op, 'replace', $at, self::MAX_TEXT_LENGTH, true, false),
				],
				'insertParagraphs' => [
					'type' => 'insertParagraphs',
					'after' => self::index($op, 'after', $at, -1),
					'text' => self::text($op, 'text', $at, self::MAX_TEXT_LENGTH, false, true),
				],
				'addComment' => [
					'type' => 'addComment',
					'paragraph' => self::index($op, 'paragraph', $at, 0),
					'find' => isset($op['find']) && $op['find'] !== '' ? self::text($op, 'find', $at, self::MAX_FIND_LENGTH, false, false) : null,
					'text' => self::text($op, 'text', $at, self::MAX_TEXT_LENGTH, false, true),
				],
				'insertImage' => [
					'type' => 'insertImage',
					'after' => self::index($op, 'after', $at, -1),
					'fileId' => self::fileId($op, $at),
					'width' => self::width($op, $at),
					'description' => isset($op['description']) && $op['description'] !== '' ? self::text($op, 'description', $at, self::MAX_DESCRIPTION_LENGTH, false, false) : null,
				],
			};
		}

		return $checked;
	}

	/**
	 * Whether operations change the content, and not only add comments
	 */
	public static function changeContent(array $operations): bool
	{
		foreach ($operations as $op) {
			if ($op['type'] !== 'addComment') {
				return true;
			}
		}
		return false;
	}

	private static function index(array $op, string $key, string $at, int $min): int
	{
		$value = $op[$key] ?? null;
		if (!is_int($value) || $value < $min || $value > 1000000) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be the index of an element from document_read' . ($min < 0 ? ', or -1 for the start' : ''));
		}
		return $value;
	}

	private static function fileId(array $op, string $at): int
	{
		$value = $op['fileId'] ?? null;
		if ((!is_int($value) && !is_string($value)) || !ctype_digit((string) $value) || (int) $value < 1) {
			throw new \InvalidArgumentException($at . '"fileId" must be the ID of an image file from files_list');
		}
		return (int) $value;
	}

	private static function width(array $op, string $at): ?int
	{
		$value = $op['width'] ?? null;
		if ($value === null) {
			return null;
		}
		if (!is_int($value) || $value < self::MIN_IMAGE_WIDTH || $value > self::MAX_IMAGE_WIDTH) {
			throw new \InvalidArgumentException($at . '"width" must be a width in millimetres from ' . self::MIN_IMAGE_WIDTH . ' to ' . self::MAX_IMAGE_WIDTH);
		}
		return $value;
	}

	private static function text(array $op, string $key, string $at, int $maxLength, bool $mayBeEmpty, bool $mayHaveLines): string
	{
		$value = $op[$key] ?? null;
		if (!is_string($value) || (!$mayBeEmpty && $value === '')) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be ' . ($mayBeEmpty ? 'a string' : 'a non-empty string'));
		}
		if (!mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $maxLength) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be valid text of at most ' . $maxLength . ' characters');
		}

		$value = str_replace(["\r\n", "\r"], "\n", $value);
		if (!$mayHaveLines && str_contains($value, "\n")) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be text within one paragraph, without line breaks');
		}
		// Control characters other than line breaks and tabs
		if (preg_match('/[\x00-\x08\x0B-\x1F\x7F]/', $value)) {
			throw new \InvalidArgumentException($at . '"' . $key . '" contains control characters');
		}
		return $value;
	}
}
