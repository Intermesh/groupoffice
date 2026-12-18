<?php

namespace GO\Email\Mcp;

use GO\Base\Model\Acl;
use go\modules\community\mcp\tool\ToolError;

/**
 * Move messages to another folder of the same account
 *
 * Needs the same permission as moving in the web client: "Use account". Moving to another account isn't supported.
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
		return 'Move messages to another folder of the same e-mail account, like to an archive folder. The messages get '
			. 'new UIDs in that folder: search them again with email_query.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account'],
				'mailbox' => ['type' => 'string', 'description' => 'Folder of the messages, like "INBOX"'],
				'uids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => self::MAX_UIDS, 'description' => 'UIDs of the messages in the folder'],
				'toMailbox' => ['type' => 'string', 'description' => 'Folder to move the messages to, from email_mailboxes']
			],
			'required' => ['accountId', 'mailbox', 'uids', 'toMailbox'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$account = $this->account($arguments['accountId'] ?? null, Acl::CREATE_PERMISSION);
		$mailbox = self::mailbox($arguments['mailbox'] ?? null);
		$uids = self::uids($arguments['uids'] ?? null);
		$toMailbox = $arguments['toMailbox'] ?? null;
		if (!is_string($toMailbox) || $toMailbox === '' || strlen($toMailbox) > 500 || preg_match('/[\x00-\x1F\x7F]/', $toMailbox)) {
			throw new ToolError('"toMailbox" must be a folder name from email_mailboxes');
		}
		if ($toMailbox === $mailbox) {
			throw new ToolError('"toMailbox" must be another folder than "mailbox"');
		}

		try {
			// Only existing folders that can hold messages, so a typo doesn't create a folder
			$target = null;
			foreach ($account->getAllMailboxes(false, false) as $folder) {
				if ($folder->name === $toMailbox && !$folder->noselect) {
					$target = $folder;
					break;
				}
			}
			if (!$target) {
				throw new ToolError('E-mail account ' . $account->id . ' has no folder "' . $toMailbox . '". Call email_mailboxes for its folders.');
			}

			$imap = $account->openImapConnection($mailbox);
			$success = $imap->move($uids, $toMailbox);
		} catch (ToolError $e) {
			throw $e;
		} catch (\Exception $e) {
			throw new ToolError('Could not move messages from folder "' . $mailbox . '": ' . $e->getMessage());
		}
		if (!$success) {
			throw new ToolError('Could not move messages from folder "' . $mailbox . '" to "' . $toMailbox . '"');
		}

		return ['accountId' => (string) $account->id, 'mailbox' => $mailbox, 'toMailbox' => $toMailbox, 'moved' => count($uids)];
	}
}
