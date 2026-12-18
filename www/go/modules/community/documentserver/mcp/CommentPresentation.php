<?php

namespace go\modules\community\documentserver\mcp;

use GO\Base\Model\Acl;
use go\modules\community\documentserver\agent\AgentError;
use go\modules\community\documentserver\agent\AgentService;
use go\modules\community\documentserver\agent\Operations;
use go\modules\community\mcp\tool\ToolError;

/**
 * Comment on slides of a presentation. Presentations have no tracked changes, so the assistant doesn't change slides.
 */
class CommentPresentation extends DocumentTool
{
	public function getName(): string
	{
		return 'presentation_comment';
	}

	public function getTitle(): string
	{
		return 'Comment on a presentation';
	}

	public function getDescription(): string
	{
		return 'Comment on slides of a presentation. You can\'t change slides: presentations have no tracked changes for the '
			. 'user to accept or reject, so suggest a change in a comment. When the user has the presentation open in the '
			. 'editor of GroupOffice, the comments appear there at once. When nobody has it open, they are saved in a new '
			. 'version of the file (pptx only), and only when all operations succeed. It\'s refused while only other people '
			. 'have it open. "slide" is the "index" of a slide from presentation_read.';
	}

	public function getInputSchema(): array
	{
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
						'description' => 'Comment on a slide.',
						'properties' => [
							'type' => ['const' => 'addComment'],
							'slide' => ['type' => 'integer', 'minimum' => 0],
							'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => Operations::MAX_TEXT_LENGTH]
						],
						'required' => ['type', 'slide', 'text'],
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
			return $this->agent()->edit($file, $operations, AgentService::SLIDE);
		} catch (AgentError $e) {
			throw new ToolError($e->getMessage());
		}
	}
}
