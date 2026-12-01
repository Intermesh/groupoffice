<?php

namespace GO\Email\Mcp;

use GO\Base\Model\Acl;
use GO\Email\Model\Account;
use GO\Email\Model\Label;
use go\modules\business\mcp\tool\Tool;
use go\modules\business\mcp\tool\ToolError;

/**
 * Base of the e-mail tools: every call checks that the account is picked for the key and that the user may use it now
 */
abstract class EmailTool extends Tool
{
	/**
	 * Messages that one call may change
	 */
	const MAX_UIDS = 50;

	/**
	 * Find an account the tool may use
	 *
	 * @param mixed $accountId From the arguments of the model
	 * @param int|null $writeLevel For tools that change mail: the permission level the user needs on the account, like
	 *   Acl::CREATE_PERMISSION. The account must then be picked with write access. Null for tools that only read.
	 * @throws ToolError
	 */
	protected function account(mixed $accountId, ?int $writeLevel = null): Account
	{
		if (!is_scalar($accountId) || !ctype_digit((string) $accountId)) {
			throw new ToolError('"accountId" must be the ID of an e-mail account from email_mailboxes');
		}

		$item = $this->key->findItem(Account::entityType()->getId(), (string) $accountId);
		if (!$item) {
			throw new ToolError('E-mail account ' . $accountId . ' isn\'t allowed for this key. Call email_mailboxes for the accounts you may use.');
		}
		if (isset($writeLevel) && !$item->mayWrite) {
			throw new ToolError('This key may only read e-mail account ' . $accountId . ', not change it');
		}

		// The user may have lost access after the account was picked
		$account = Account::model()->findByPk($accountId, false, true);
		if (!$account || !$account->checkPermissionLevel($writeLevel ?? Acl::READ_PERMISSION)) {
			throw new ToolError('You don\'t have access to e-mail account ' . $accountId);
		}

		return $account;
	}

	/**
	 * The accounts picked for the key that the user may still read
	 *
	 * @return Account[]
	 */
	protected function accounts(): array
	{
		$accounts = [];
		foreach ($this->key->getItems(Account::entityType()->getId()) as $item) {
			$account = Account::model()->findByPk($item->entityId, false, true);
			if ($account && $account->checkPermissionLevel(Acl::READ_PERMISSION)) {
				$accounts[] = $account;
			}
		}
		return $accounts;
	}

	/**
	 * A mailbox name from the arguments of the model
	 *
	 * Control characters are refused: a line break would start another IMAP command.
	 *
	 * @throws ToolError
	 */
	protected static function mailbox(mixed $mailbox): string
	{
		if ($mailbox === null || $mailbox === '') {
			return 'INBOX';
		}
		if (!is_string($mailbox) || strlen($mailbox) > 500 || preg_match('/[\x00-\x1F\x7F]/', $mailbox)) {
			throw new ToolError('"mailbox" must be a folder name from email_mailboxes');
		}
		return $mailbox;
	}

	/**
	 * Message UIDs from the arguments of the model
	 *
	 * @return int[]
	 * @throws ToolError
	 */
	protected static function uids(mixed $uids): array
	{
		if (!is_array($uids) || empty($uids) || count($uids) > self::MAX_UIDS) {
			throw new ToolError('"uids" must be a list of 1 to ' . self::MAX_UIDS . ' message UIDs from email_query');
		}
		$result = [];
		foreach ($uids as $uid) {
			if (!(is_int($uid) && $uid > 0) && !(is_string($uid) && ctype_digit($uid) && $uid !== '0')) {
				throw new ToolError('"uids" must be a list of message UIDs from email_query');
			}
			$result[] = (int) $uid;
		}
		return array_values(array_unique($result));
	}

	/**
	 * The labels of an account by IMAP keyword. Keywords are lower case, like the labels of a message.
	 *
	 * @return Label[]
	 */
	protected static function labels(Account $account): array
	{
		$labels = [];
		foreach (Label::model()->getAccountLabels($account->id) as $flag => $label) {
			$labels[strtolower($flag)] = $label;
		}
		return $labels;
	}

	/**
	 * Find a label of the account by its name or keyword
	 *
	 * Only labels of the account are accepted, so the model can't put anything else in an IMAP command, like
	 * "\Deleted".
	 *
	 * @throws ToolError
	 */
	protected static function label(Account $account, mixed $name): Label
	{
		if (is_string($name) && $name !== '') {
			$name = mb_strtolower(trim($name));
			foreach (self::labels($account) as $flag => $label) {
				if ($flag === $name || mb_strtolower($label->name) === $name) {
					return $label;
				}
			}
		}
		throw new ToolError('"label" must be the name of a label of e-mail account ' . $account->id . ' from email_mailboxes');
	}

	/**
	 * The names of the labels of a message
	 *
	 * @param string[] $keywords The IMAP keywords of the message
	 * @param Label[] $labels Of {@see labels()}
	 * @return string[]
	 */
	protected static function labelNames(array $keywords, array $labels): array
	{
		$names = [];
		foreach ($keywords as $keyword) {
			if (isset($labels[strtolower($keyword)])) {
				$names[] = $labels[strtolower($keyword)]->name;
			}
		}
		return $names;
	}

	/**
	 * Schema of a reference to a message
	 */
	protected static function messageRefSchema(): array
	{
		return [
			'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account'],
			'mailbox' => ['type' => 'string', 'description' => 'Folder name, like "INBOX"'],
			'uid' => ['type' => 'integer', 'description' => 'UID of the message in the folder']
		];
	}
}
