<?php

namespace go\modules\community\documentserver\mcp;

use go\modules\community\documentserver\agent\AgentError;
use go\modules\community\mcp\tool\ToolError;

/**
 * Read a text document like the editor shows it, with the changes that aren't saved yet
 */
class ReadDocument extends DocumentTool
{
	public function getName(): string
	{
		return 'document_read';
	}

	public function getTitle(): string
	{
		return 'Read a document in the editor';
	}

	public function getDescription(): string
	{
		return 'Read a text document (docx, odt and other formats of the editor) as the editor of GroupOffice shows it. '
			. 'When the user has it open in the editor, that\'s the live document with the changes that aren\'t saved yet. '
			. 'Returns the text as Markdown, the elements with their "index" for document_edit ("images" is the number of '
			. 'images in a paragraph, "style" its paragraph style when it isn\'t Normal, "listLevel" its level in a list, "rows" '
			. 'the text of the cells of a table), the comments with their "id", replies and whether they are resolved, and the tracked changes. Text of tracked deletions that aren\'t accepted yet is still in the text: check "revisions".';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'fileId' => ['type' => 'string', 'description' => 'ID of the file, from files_list']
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
			return $this->agent()->read($file);
		} catch (AgentError $e) {
			throw new ToolError($e->getMessage());
		}
	}
}
