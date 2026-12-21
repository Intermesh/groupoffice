<?php

namespace go\modules\community\email\mcp;

use go\modules\community\email\model\EmailAccount;
use go\modules\community\mcp\tool\ToolError;

/**
 * Flag messages or remove the flag, the keyword $flagged
 */
class Flag extends EmailTool
{
	public function getName(): string
	{
		return 'email_flag';
	}

	public function getTitle(): string
	{
		return 'Flag e-mail';
	}

	public function getDescription(): string
	{
		return 'Flag messages, like to follow them up, or remove the flag. Find flagged messages with email_query and '
			. '"flagged".';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'emailIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => self::MAX_EMAILS, 'description' => 'IDs of messages of one account, from email_query'],
				'flagged' => ['type' => 'boolean', 'description' => 'True to flag, false to remove the flag']
			],
			'required' => ['emailIds', 'flagged'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * A flag is easily removed again
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		if (!is_bool($arguments['flagged'] ?? null)) {
			throw new ToolError('"flagged" must be true or false');
		}
		$emails = $this->emails($arguments['emailIds'] ?? null, EmailAccount::LEVEL_DELEGATED);

		$update = [];
		foreach ($emails as $email) {
			$update[$email->id] = ['keywords/$flagged' => $arguments['flagged'] ? true : null];
		}
		self::updateEmails($update);

		return ['emailIds' => array_map('strval', array_keys($update)), 'flagged' => $arguments['flagged']];
	}
}
