<?php

namespace go\modules\community\email\mcp;

use go\modules\community\email\model\EmailAccount;
use go\modules\community\mcp\tool\ToolError;

/**
 * Move messages to another folder of their account
 */
class Move extends EmailTool
{
	public function getName(): string
	{
		return 'email_move';
	}

	public function getTitle(): string
	{
		return 'Move e-mail';
	}

	public function getDescription(): string
	{
		return 'Move messages to another folder of the same e-mail account, like to an archive folder. The messages '
			. 'keep their emailId.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'emailIds' => ['type' => 'array', 'items' => ['type' => 'string'], 'maxItems' => self::MAX_EMAILS, 'description' => 'IDs of messages of one account, from email_query'],
				'toMailboxId' => ['type' => 'string', 'description' => 'ID of the folder to move the messages to, from email_mailboxes']
			],
			'required' => ['emailIds', 'toMailboxId'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$emails = $this->emails($arguments['emailIds'] ?? null, EmailAccount::LEVEL_USE);
		$account = $this->account($emails[0]->emailAccountId, EmailAccount::LEVEL_USE);
		$toMailboxId = $arguments['toMailboxId'] ?? null;
		if ($toMailboxId === null || $toMailboxId === '') {
			// without it mailbox() would take the inbox
			throw new ToolError('"toMailboxId" must be the ID of a folder from email_mailboxes');
		}
		$to = self::mailbox($account, $toMailboxId, 'toMailboxId');

		$update = [];
		foreach ($emails as $email) {
			// out of every other mailbox, as moving does in the web client
			$update[$email->id] = ['mailboxIds' => [$to->id => true]];
		}
		self::updateEmails($update);

		return ['emailIds' => array_map('strval', array_keys($update)), 'mailboxId' => (string) $to->id, 'mailbox' => $to->name];
	}
}
