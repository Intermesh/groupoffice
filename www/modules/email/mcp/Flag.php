<?php

namespace GO\Email\Mcp;

use GO\Email\Model\Account;
use go\modules\community\mcp\tool\ToolError;

/**
 * Flag or unflag messages
 *
 * Needs the same permission as flagging in the web client: "Delegated" on the account.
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
				'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account'],
				'mailbox' => ['type' => 'string', 'description' => 'Folder name, like "INBOX"'],
				'uids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => self::MAX_UIDS, 'description' => 'UIDs of the messages in the folder'],
				'flagged' => ['type' => 'boolean', 'description' => 'True to flag, false to remove the flag']
			],
			'required' => ['accountId', 'mailbox', 'uids', 'flagged'],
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
		$account = $this->account($arguments['accountId'] ?? null, Account::ACL_DELEGATED_PERMISSION);
		$mailbox = self::mailbox($arguments['mailbox'] ?? null);
		$uids = self::uids($arguments['uids'] ?? null);
		if (!is_bool($arguments['flagged'] ?? null)) {
			throw new ToolError('"flagged" must be true or false');
		}

		try {
			$imap = $account->openImapConnection($mailbox);
			$success = $imap->set_message_flag($uids, '\Flagged', !$arguments['flagged']);
		} catch (\Exception $e) {
			throw new ToolError('Could not flag messages in folder "' . $mailbox . '": ' . $e->getMessage());
		}
		if (!$success) {
			throw new ToolError('Could not flag messages in folder "' . $mailbox . '"');
		}

		return ['accountId' => (string) $account->id, 'mailbox' => $mailbox, 'uids' => $uids, 'flagged' => $arguments['flagged']];
	}
}
