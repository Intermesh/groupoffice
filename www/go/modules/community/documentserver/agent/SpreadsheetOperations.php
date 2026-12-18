<?php

namespace go\modules\community\documentserver\agent;

/**
 * What an AI assistant can do in a spreadsheet: read cells, and comment on cells
 *
 * Spreadsheets have no tracked changes, so the assistant doesn't change cells. See plugin/assistant/runner-cell.js.
 *
 * - addComment: comment on a cell that has no comment yet.
 *
 * It can't reply to a comment or resolve it: the Api of the spreadsheet editor changes a copy of the comment
 * (Euro-Office 9.3), in the editor and in the Document Builder.
 *
 * Without "sheet", the active sheet is meant.
 */
final class SpreadsheetOperations extends Operations
{
	public const TYPES = ['addComment'];

	/**
	 * The most cells that a read returns
	 */
	public const MAX_READ_CELLS = 5000;

	/**
	 * The longest name of a sheet
	 */
	public const MAX_SHEET_LENGTH = 31;

	private const CELL = '\$?[A-Za-z]{1,3}\$?[1-9][0-9]{0,6}';

	/**
	 * Check and normalise operations from an AI client
	 *
	 * @return array[] Only the known keys of each operation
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

			$checked[] = [
				'type' => 'addComment',
				'sheet' => self::sheet($op, $at),
				'cell' => self::cell($op, $at),
				'text' => self::text($op, 'text', $at, self::MAX_TEXT_LENGTH, false, true)
			];
		}
		return $checked;
	}

	/**
	 * The job of a read: one operation "readCells" with the sheet and range to read
	 *
	 * @param mixed $sheet The name of a sheet, or null for the active sheet
	 * @param mixed $range A range like "A1:D20", or null for the cells that have content
	 * @return array[]
	 * @throws \InvalidArgumentException With a message for the AI client
	 */
	public static function read(mixed $sheet, mixed $range): array
	{
		$op = ['sheet' => $sheet, 'range' => $range];
		if (isset($range) && (!is_string($range) || !preg_match('/^' . self::CELL . '(:' . self::CELL . ')?$/', $range))) {
			throw new \InvalidArgumentException('"range" must be a range of cells like A1:D20');
		}
		return [[
			'type' => 'readCells',
			'sheet' => self::sheet($op, ''),
			'range' => isset($range) ? strtoupper(str_replace('$', '', $range)) : null,
			'maxCells' => self::MAX_READ_CELLS
		]];
	}

	private static function sheet(array $op, string $at): ?string
	{
		if (!isset($op['sheet']) || $op['sheet'] === '') {
			return null;
		}
		return self::text($op, 'sheet', $at, self::MAX_SHEET_LENGTH, false, false);
	}

	private static function cell(array $op, string $at): string
	{
		$value = $op['cell'] ?? null;
		if (!is_string($value) || !preg_match('/^' . self::CELL . '$/', $value)) {
			throw new \InvalidArgumentException($at . '"cell" must be a cell like B3');
		}
		return strtoupper(str_replace('$', '', $value));
	}
}
