<?php

namespace go\modules\community\email\mcp;

use go\modules\community\email\model\EmailAccount;
use go\modules\community\mcp\tool\ToolError;

/**
 * Add a label of the account to messages or remove it, as a keyword
 */
class Label extends EmailTool
{
	public function getName(): string
	{
		return 'email_label';
	}

	public function getTitle(): string
	{
		return 'Label e-mail';
	}

	public function getDescription(): string
	{
		return 'Add a label to messages or remove it. Use a label of the account from email_mailboxes. Find labelled '
			. 'messages with email_query and "label".';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'emailIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => self::MAX_EMAILS, 'description' => 'IDs of messages of one account, from email_query'],
				'label' => ['type' => 'string', 'description' => 'Name of a label of the account'],
				'add' => ['type' => 'boolean', 'description' => 'True to add the label, false to remove it']
			],
			'required' => ['emailIds', 'label', 'add'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * A label is easily removed again
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		if (!is_bool($arguments['add'] ?? null)) {
			throw new ToolError('"add" must be true or false');
		}
		$emails = $this->emails($arguments['emailIds'] ?? null, EmailAccount::LEVEL_DELEGATED);
		$keyword = self::labelKeyword($emails[0]->emailAccountId, $arguments['label'] ?? null);

		$update = [];
		foreach ($emails as $email) {
			$update[$email->id] = ['keywords/' . $keyword => $arguments['add'] ? true : null];
		}
		self::updateEmails($update);

		return [
			'emailIds' => array_map('strval', array_keys($update)),
			'label' => self::labels($emails[0]->emailAccountId)[$keyword],
			'added' => $arguments['add']
		];
	}
}
