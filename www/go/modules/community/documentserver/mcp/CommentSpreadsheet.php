<?php

namespace go\modules\community\documentserver\mcp;

use GO\Base\Model\Acl;
use go\modules\community\documentserver\agent\AgentError;
use go\modules\community\documentserver\agent\AgentService;
use go\modules\community\documentserver\agent\Operations;
use go\modules\community\documentserver\agent\SpreadsheetOperations;
use go\modules\community\mcp\tool\ToolError;

/**
 * Comment on cells of a spreadsheet. Spreadsheets have no tracked changes, so the assistant doesn't change cells.
 */
class CommentSpreadsheet extends DocumentTool
{
	public function getName(): string
	{
		return 'spreadsheet_comment';
	}

	public function getTitle(): string
	{
		return 'Comment on a spreadsheet';
	}

	public function getDescription(): string
	{
		return 'Comment on cells of a spreadsheet. You can\'t change cells: spreadsheets have no tracked changes for the user '
			. 'to accept or reject, so suggest a change in a comment. A cell has at most one comment, so comment on a cell '
			. 'that has none, and you can\'t reply to comments. When the user has the spreadsheet open in the editor of '
			. 'GroupOffice, the comments appear there at once. When nobody has it open, they are saved in a new version of '
			. 'the file (xlsx only), and only when all operations succeed. It\'s refused while only other people have it open. '
			. 'Without "sheet", the active sheet is meant. Operations run in order and stop at the first error.';
	}

	public function getInputSchema(): array
	{
		$cell = [
			'sheet' => ['type' => 'string', 'maxLength' => SpreadsheetOperations::MAX_SHEET_LENGTH, 'description' => 'The name of the sheet'],
			'cell' => ['type' => 'string', 'description' => 'A cell like B3']
		];
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'string', 'description' => 'ID of the file, from files_list'],
				'operations' => [
					'type' => 'array',
					'minItems' => 1,
					'maxItems' => Operations::MAX_OPERATIONS,
					'items' => [
						'type' => 'object',
						'description' => 'Comment on a cell that has no comment yet.',
						'properties' => ['type' => ['const' => 'addComment']] + $cell + [
							'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_TEXT_LENGTH]
						],
						'required' => ['type', 'cell', 'text'],
						'additionalProperties' => false
					]
				]
			],
			'required' => ['fileId', 'operations'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * Comments that the user can delete
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$this->checkKey(true);
		$file = self::document($arguments['fileId'] ?? null, Acl::WRITE_PERMISSION);

		$operations = $arguments['operations'] ?? null;
		if (!is_array($operations)) {
			throw new ToolError('"operations" must be a list of operations');
		}

		try {
			return $this->agent()->edit($file, $operations, AgentService::CELL);
		} catch (AgentError $e) {
			throw new ToolError($e->getMessage());
		}
	}
}
