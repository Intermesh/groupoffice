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
 *   deletes the text. With "row" and "column", "paragraph" is a table and the text is in that cell.
 * - insertParagraphs: insert paragraphs after an element, or at the start with "after": -1. Lines in "text" become
 *   paragraphs. "style" is one of {@see STYLES}, "list" one of {@see LISTS}.
 * - deleteParagraphs: delete "count" paragraphs from "paragraph" on.
 * - formatParagraphs: give "count" paragraphs from "paragraph" on a style. The editor can't track making existing
 *   paragraphs a list: delete them and insert them as a list instead.
 * - formatText: make text in a paragraph or table cell bold, italic, underlined or struck out, or undo that.
 * - addLink: make text in a paragraph or table cell a link to a web address or an e-mail address.
 * - addComment: comment on a paragraph, or on text in it. "row" and "column" work like in replaceText.
 * - replyComment: reply to a comment, by its "id" from document_read.
 * - resolveComment: mark a comment as resolved, or with "solved": false as open again.
 * - insertImage: insert an image file of GroupOffice in a paragraph of its own after an element, or at the start with
 *   "after": -1. "width" is in millimetres; the height follows. See {@see Images} for the image itself.
 * - insertTable: insert a table after an element, or at the start with "after": -1. "rows" is a list of rows with the
 *   text of their cells; with "header" the first row is a header row.
 * - insertTableRows: insert rows in a table after a row, or before the first with "after": -1.
 * - deleteTableRows: delete "count" rows from "row" on.
 * - setTableCell: put text in an empty cell. Text in a cell that isn't empty is changed with replaceText.
 *
 * Paragraph and table numbers are the "index" of the elements that document_read returns. Rows and columns count from 0,
 * like the "rows" of a table in document_read.
 */
class Operations
{
	public const MAX_OPERATIONS = 50;

	public const MAX_TEXT_LENGTH = 20000;

	public const MAX_FIND_LENGTH = 1000;

	public const TYPES = ['replaceText', 'insertParagraphs', 'addComment', 'insertImage', 'insertTable', 'insertTableRows', 'deleteTableRows', 'setTableCell', 'deleteParagraphs',
		'formatParagraphs', 'formatText', 'addLink', 'replyComment', 'resolveComment'];

	/**
	 * Operations on comments, which don't change the content
	 */
	public const COMMENT_TYPES = ['addComment', 'replyComment', 'resolveComment'];

	/**
	 * Paragraph styles that the assistant may use. The editor refuses a style that the document doesn't have.
	 */
	public const STYLES = ['Normal', 'Title', 'Subtitle', 'Heading 1', 'Heading 2', 'Heading 3', 'Heading 4', 'Heading 5',
		'Heading 6', 'Quote'];

	public const LISTS = ['bullet', 'numbered'];

	public const TEXT_FORMATS = ['bold', 'italic', 'underline', 'strikeout'];

	public const MAX_URL_LENGTH = 2000;

	/**
	 * Size of the rows of one operation
	 */
	public const MAX_TABLE_ROWS = 100;
	public const MAX_TABLE_COLUMNS = 20;
	public const MAX_CELL_LENGTH = 2000;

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
		self::checkList($operations);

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
				] + self::cell($op, $at),
				'insertParagraphs' => [
					'type' => 'insertParagraphs',
					'after' => self::index($op, 'after', $at, -1),
					'text' => self::text($op, 'text', $at, self::MAX_TEXT_LENGTH, false, true),
				] + self::paragraphFormat($op, $at),
				'addComment' => [
					'type' => 'addComment',
					'paragraph' => self::index($op, 'paragraph', $at, 0),
					'find' => isset($op['find']) && $op['find'] !== '' ? self::text($op, 'find', $at, self::MAX_FIND_LENGTH, false, false) : null,
					'text' => self::text($op, 'text', $at, self::MAX_TEXT_LENGTH, false, true),
				] + self::cell($op, $at),
				'insertImage' => [
					'type' => 'insertImage',
					'after' => self::index($op, 'after', $at, -1),
					'fileId' => self::fileId($op, $at),
					'width' => self::width($op, $at),
					'description' => isset($op['description']) && $op['description'] !== '' ? self::text($op, 'description', $at, self::MAX_DESCRIPTION_LENGTH, false, false) : null,
				],
				'formatParagraphs' => [
					'type' => 'formatParagraphs',
					'paragraph' => self::index($op, 'paragraph', $at, 0),
					'count' => self::count($op, $at),
					'style' => self::style($op, $at),
				],
				'formatText' => [
					'type' => 'formatText',
					'paragraph' => self::index($op, 'paragraph', $at, 0),
					'find' => self::text($op, 'find', $at, self::MAX_FIND_LENGTH, false, false),
				] + self::cell($op, $at) + self::textFormat($op, $at),
				'addLink' => [
					'type' => 'addLink',
					'paragraph' => self::index($op, 'paragraph', $at, 0),
					'find' => self::text($op, 'find', $at, self::MAX_FIND_LENGTH, false, false),
					'url' => self::url($op, $at),
				] + self::cell($op, $at),
				'replyComment' => [
					'type' => 'replyComment',
					'comment' => self::commentId($op, $at),
					'text' => self::text($op, 'text', $at, self::MAX_TEXT_LENGTH, false, true),
				],
				'resolveComment' => [
					'type' => 'resolveComment',
					'comment' => self::commentId($op, $at),
					'solved' => self::flag($op, 'solved', $at, true),
				],
				'deleteParagraphs' => [
					'type' => 'deleteParagraphs',
					'paragraph' => self::index($op, 'paragraph', $at, 0),
					'count' => self::count($op, $at),
				],
				'insertTable' => [
					'type' => 'insertTable',
					'after' => self::index($op, 'after', $at, -1),
					'rows' => self::rows($op, $at),
					'header' => self::flag($op, 'header', $at),
				],
				'insertTableRows' => [
					'type' => 'insertTableRows',
					'table' => self::index($op, 'table', $at, 0),
					'after' => self::row($op, 'after', $at, -1),
					'rows' => self::rows($op, $at),
				],
				'deleteTableRows' => [
					'type' => 'deleteTableRows',
					'table' => self::index($op, 'table', $at, 0),
					'row' => self::row($op, 'row', $at, 0),
					'count' => self::count($op, $at),
				],
				'setTableCell' => [
					'type' => 'setTableCell',
					'table' => self::index($op, 'table', $at, 0),
					'row' => self::row($op, 'row', $at, 0),
					'column' => self::column($op, 'column', $at),
					'text' => self::text($op, 'text', $at, self::MAX_CELL_LENGTH, false, true),
				],
			};
		}

		return $checked;
	}

	/**
	 * @throws \InvalidArgumentException When the operations aren't a list of at most {@see MAX_OPERATIONS}
	 */
	protected static function checkList(mixed $operations): void
	{
		if (!is_array($operations) || !array_is_list($operations) || empty($operations)) {
			throw new \InvalidArgumentException('"operations" must be a list with at least one operation');
		}
		if (count($operations) > self::MAX_OPERATIONS) {
			throw new \InvalidArgumentException('At most ' . self::MAX_OPERATIONS . ' operations per call');
		}
	}

	/**
	 * Whether operations change the content, and not only add comments
	 */
	public static function changeContent(array $operations): bool
	{
		foreach ($operations as $op) {
			if (!in_array($op['type'], self::COMMENT_TYPES, true)) {
				return true;
			}
		}
		return false;
	}

	protected static function index(array $op, string $key, string $at, int $min): int
	{
		$value = $op[$key] ?? null;
		if (!is_int($value) || $value < $min || $value > 1000000) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be the index of an element from document_read' . ($min < 0 ? ', or -1 for the start' : ''));
		}
		return $value;
	}

	/**
	 * The table cell of replaceText and addComment: both "row" and "column", or neither
	 *
	 * @return array{row?: int, column?: int}
	 */
	private static function cell(array $op, string $at): array
	{
		if (!isset($op['row']) && !isset($op['column'])) {
			return [];
		}
		return ['row' => self::row($op, 'row', $at, 0), 'column' => self::column($op, 'column', $at)];
	}

	protected static function row(array $op, string $key, string $at, int $min): int
	{
		$value = $op[$key] ?? null;
		if (!is_int($value) || $value < $min || $value > 100000) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be the number of a row of the table, from 0' . ($min < 0 ? ', or -1 for the start' : ''));
		}
		return $value;
	}

	protected static function column(array $op, string $key, string $at): int
	{
		$value = $op[$key] ?? null;
		if (!is_int($value) || $value < 0 || $value >= 1000) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be the number of a cell in the row, from 0');
		}
		return $value;
	}

	protected static function count(array $op, string $at): int
	{
		$value = $op['count'] ?? 1;
		if (!is_int($value) || $value < 1 || $value > self::MAX_TABLE_ROWS) {
			throw new \InvalidArgumentException($at . '"count" must be a number of rows from 1 to ' . self::MAX_TABLE_ROWS);
		}
		return $value;
	}

	protected static function flag(array $op, string $key, string $at, bool $default = false): bool
	{
		$value = $op[$key] ?? $default;
		if (!is_bool($value)) {
			throw new \InvalidArgumentException($at . '"' . $key . '" must be true or false');
		}
		return $value;
	}

	/**
	 * Rows with the text of their cells
	 *
	 * @return string[][]
	 */
	private static function rows(array $op, string $at): array
	{
		$rows = $op['rows'] ?? null;
		if (!is_array($rows) || !array_is_list($rows) || empty($rows) || count($rows) > self::MAX_TABLE_ROWS) {
			throw new \InvalidArgumentException($at . '"rows" must be a list of 1 to ' . self::MAX_TABLE_ROWS . ' rows');
		}

		$length = 0;
		foreach ($rows as $r => $cells) {
			if (!is_array($cells) || !array_is_list($cells) || empty($cells) || count($cells) > self::MAX_TABLE_COLUMNS) {
				throw new \InvalidArgumentException($at . 'row ' . $r . ' must be a list of the text of 1 to ' . self::MAX_TABLE_COLUMNS . ' cells');
			}
			foreach ($cells as $c => $cell) {
				$rows[$r][$c] = self::text(['cell' => $cell], 'cell', $at . 'row ' . $r . ', cell ' . $c . ': ', self::MAX_CELL_LENGTH, true, true);
				$length += mb_strlen($rows[$r][$c]);
			}
		}
		if ($length > self::MAX_TEXT_LENGTH) {
			throw new \InvalidArgumentException($at . 'the cells may have at most ' . self::MAX_TEXT_LENGTH . ' characters together');
		}
		return $rows;
	}

	private static function style(array $op, string $at): string
	{
		if (!in_array($op['style'] ?? null, self::STYLES, true)) {
			throw new \InvalidArgumentException($at . '"style" must be one of ' . implode(', ', self::STYLES));
		}
		return $op['style'];
	}

	/**
	 * The style and list of new paragraphs
	 *
	 * @return array{style?: string, list?: string}
	 */
	private static function paragraphFormat(array $op, string $at): array
	{
		$format = [];
		if (isset($op['style'])) {
			$format['style'] = self::style($op, $at);
		}
		if (isset($op['list'])) {
			if (!in_array($op['list'], self::LISTS, true)) {
				throw new \InvalidArgumentException($at . '"list" must be one of ' . implode(', ', self::LISTS));
			}
			$format['list'] = $op['list'];
		}
		return $format;
	}

	/**
	 * @return array<string, bool> At least one of {@see TEXT_FORMATS}
	 */
	private static function textFormat(array $op, string $at): array
	{
		$format = [];
		foreach (self::TEXT_FORMATS as $key) {
			if (isset($op[$key])) {
				$format[$key] = self::flag($op, $key, $at);
			}
		}
		if (empty($format)) {
			throw new \InvalidArgumentException($at . 'give at least one of ' . implode(', ', self::TEXT_FORMATS));
		}
		return $format;
	}

	/**
	 * A web address or e-mail address. Never another scheme, like javascript: or file:.
	 */
	private static function url(array $op, string $at): string
	{
		$value = $op['url'] ?? null;
		$valid = is_string($value) && strlen($value) <= self::MAX_URL_LENGTH && !preg_match('/[\x00-\x20\x7F]/', $value) && (
			(preg_match('#^https?://#i', $value) && filter_var($value, FILTER_VALIDATE_URL) !== false) ||
			(preg_match('#^mailto:#i', $value) && filter_var(substr($value, 7), FILTER_VALIDATE_EMAIL) !== false)
		);
		if (!$valid) {
			throw new \InvalidArgumentException($at . '"url" must be an http, https or mailto address of at most ' . self::MAX_URL_LENGTH . ' characters');
		}
		return $value;
	}

	protected static function commentId(array $op, string $at): string
	{
		$value = $op['comment'] ?? null;
		if (!is_string($value) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/', $value)) {
			throw new \InvalidArgumentException($at . '"comment" must be the "id" of a comment from document_read');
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

	protected static function text(array $op, string $key, string $at, int $maxLength, bool $mayBeEmpty, bool $mayHaveLines): string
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
