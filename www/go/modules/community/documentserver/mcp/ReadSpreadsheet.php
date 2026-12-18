<?php

namespace go\modules\community\documentserver\mcp;

use go\modules\community\documentserver\agent\AgentError;
use go\modules\community\documentserver\agent\AgentService;
use go\modules\community\documentserver\agent\SpreadsheetOperations;
use go\modules\community\mcp\tool\ToolError;

/**
 * Read the cells and comments of a spreadsheet like the editor shows it, with the changes that aren't saved yet
 */
class ReadSpreadsheet extends DocumentTool
{
	public function getName(): string
	{
		return 'spreadsheet_read';
	}

	public function getTitle(): string
	{
		return 'Read a spreadsheet in the editor';
	}

	public function getDescription(): string
	{
		return 'Read the cells of a spreadsheet (xlsx, ods and other formats of the editor) as the editor of GroupOffice '
			. 'shows it. When the user has it open in the editor, that\'s the live spreadsheet with the changes that aren\'t '
			. 'saved yet. Returns the sheets with the range of cells that have content, the "values" of the range that you '
			. 'ask for (by default the cells with content of the active sheet) as rows, the text that cells show when it '
			. 'differs from the value ("shown"), the formulas by cell, and the comments by sheet and cell. At most '
			. SpreadsheetOperations::MAX_READ_CELLS . ' cells at a time: "nextRange" is the rest of a range that has more.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'string', 'description' => 'ID of the file, from files_list'],
				'sheet' => ['type' => 'string', 'maxLength' => SpreadsheetOperations::MAX_SHEET_LENGTH, 'description' => 'The name of the sheet. Default: the active sheet.'],
				'range' => ['type' => 'string', 'description' => 'A range like A1:D20. Default: the cells with content.']
			],
			'required' => ['fileId'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$this->checkKey();
		$file = self::document($arguments['fileId'] ?? null);

		try {
			$options = SpreadsheetOperations::read($arguments['sheet'] ?? null, $arguments['range'] ?? null);
		} catch (\InvalidArgumentException $e) {
			throw new ToolError($e->getMessage());
		}

		try {
			$result = $this->agent()->read($file, AgentService::CELL, $options);
		} catch (AgentError $e) {
			throw new ToolError($e->getMessage());
		}

		// Maps by cell, also when they are empty
		foreach (['shown', 'formulas'] as $key) {
			if (isset($result[$key]) && $result[$key] === []) {
				$result[$key] = new \stdClass();
			}
		}
		return $result;
	}
}
