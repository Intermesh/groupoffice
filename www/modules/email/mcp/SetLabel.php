<?php

namespace GO\Email\Mcp;

use GO\Email\Model\Account;
use go\modules\community\mcp\tool\ToolError;

/**
 * Add a label to messages or remove it
 *
 * A label is an IMAP keyword. Only the labels of the account can be set, see {@see EmailTool::label()}. Needs the same
 * permission as labelling in the web client: "Delegated" on the account.
 */
class SetLabel extends EmailTool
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
				'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account'],
				'mailbox' => ['type' => 'string', 'description' => 'Folder name, like "INBOX"'],
				'uids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => self::MAX_UIDS, 'description' => 'UIDs of the messages in the folder'],
				'label' => ['type' => 'string', 'description' => 'Name of a label of the account'],
				'add' => ['type' => 'boolean', 'description' => 'True to add the label, false to remove it']
			],
			'required' => ['accountId', 'mailbox', 'uids', 'label', 'add'],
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
		$account = $this->account($arguments['accountId'] ?? null, Account::ACL_DELEGATED_PERMISSION);
		$mailbox = self::mailbox($arguments['mailbox'] ?? null);
		$uids = self::uids($arguments['uids'] ?? null);
		$label = self::label($account, $arguments['label'] ?? null);
		if (!is_bool($arguments['add'] ?? null)) {
			throw new ToolError('"add" must be true or false');
		}

		try {
			$imap = $account->openImapConnection($mailbox);
			$success = $imap->set_message_flag($uids, $label->flag, !$arguments['add']);
		} catch (\Exception $e) {
			throw new ToolError('Could not label messages in folder "' . $mailbox . '": ' . $e->getMessage());
		}
		if (!$success) {
			throw new ToolError('Could not label messages in folder "' . $mailbox . '"');
		}

		return ['accountId' => (string) $account->id, 'mailbox' => $mailbox, 'uids' => $uids, 'label' => $label->name, 'added' => $arguments['add']];
	}
}
