<?php

namespace go\modules\community\documentserver\mcp;

use go\modules\community\documentserver\agent\AgentError;
use go\modules\community\documentserver\agent\AgentService;
use go\modules\community\mcp\tool\ToolError;

/**
 * Read the slides, notes and comments of a presentation like the editor shows it, with the changes that aren't saved
 * yet
 */
class ReadPresentation extends DocumentTool
{
	public function getName(): string
	{
		return 'presentation_read';
	}

	public function getTitle(): string
	{
		return 'Read a presentation in the editor';
	}

	public function getDescription(): string
	{
		return 'Read a presentation (pptx, odp and other formats of the editor) as the editor of GroupOffice shows it. When '
			. 'the user has it open in the editor, that\'s the live presentation with the changes that aren\'t saved yet. '
			. 'Returns the slides with their "index" for presentation_comment, the text of their shapes and tables, their '
			. 'speaker notes, and the comments.';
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
			return $this->agent()->read($file, AgentService::SLIDE);
		} catch (AgentError $e) {
			throw new ToolError($e->getMessage());
		}
	}
}
