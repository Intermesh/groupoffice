<?php

namespace GO\Email\Mcp;

use GO\Base\Model\Acl;
use GO\Email\Model\Account;
use GO\Email\Model\Label;
use GO\Email\Model\Message;
use GO\Savemailas\SavemailasModule;
use go\modules\community\mcp\tool\Tool;
use go\modules\community\mcp\tool\ToolError;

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
	 * Characters of the text of a message that are returned
	 */
	const MAX_TEXT_LENGTH = 50000;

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
	 * The text of a message for the model, cut at {@see MAX_TEXT_LENGTH} so one message can't fill the model's context
	 *
	 * @return array{text: string, textTruncated: bool}
	 */
	protected static function messageText(string $text): array
	{
		$truncated = mb_strlen($text) > self::MAX_TEXT_LENGTH;
		return [
			'text' => $truncated ? mb_substr($text, 0, self::MAX_TEXT_LENGTH) : $text,
			'textTruncated' => $truncated
		];
	}

	/**
	 * The attachments of a message without the inline images
	 *
	 * @return array{number: string, name: string, type: string, size: int}[]
	 */
	protected static function attachmentList(Message $message): array
	{
		$attachments = [];
		foreach ($message->getAttachments() as $attachment) {
			if ($attachment->disposition === 'inline' && !empty($attachment->content_id)) {
				continue;
			}
			$attachments[] = ['number' => (string) $attachment->number, 'name' => $attachment->name, 'type' => $attachment->mime, 'size' => (int) $attachment->size];
		}
		return $attachments;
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

	/**
	 * Whether the savemailas module, which links messages, can be used
	 *
	 * Checks the module before any of its other classes are loaded, because they're encoded in releases.
	 */
	protected static function savemailasAvailable(): bool
	{
		return class_exists(SavemailasModule::class) && \GO::modules()->savemailas;
	}

	/**
	 * Whether "Link" is picked for the key with write access
	 */
	public static function keyMayLink(\go\modules\community\mcp\model\McpKey $key): bool
	{
		$link = $key->findEntity('Link');
		return $link && $link->mayWrite;
	}

	/**
	 * An item to link to: of an entity type picked for the key, and readable by the user
	 *
	 * Only call this when {@see savemailasAvailable()} is true.
	 *
	 * @param string $field Name of the argument, for the errors, like "toEntity" or "links"
	 * @return \go\core\orm\Entity|\GO\Base\Db\ActiveRecord
	 * @throws ToolError
	 */
	protected function linkItem(mixed $entityName, mixed $id, string $field = 'toEntity'): object
	{
		[$entityField, $idField] = $field === 'toEntity' ? ['"toEntity"', '"toId"'] : ['"toEntity" in "' . $field . '"', '"toId" in "' . $field . '"'];
		if (!is_string($entityName) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,99}$/', $entityName)) {
			throw new ToolError($entityField . ' must be an entity name, like "Contact"');
		}
		if (!is_scalar($id) || !ctype_digit((string) $id)) {
			throw new ToolError($idField . ' must be the ID of the item');
		}
		if (!$this->key->findEntity($entityName)) {
			throw new ToolError('Entity ' . $entityName . ' isn\'t allowed for this key. Call list_entities for the entities you may use.');
		}

		$item = SavemailasModule::getLinkModel($entityName, $id);
		if (!$item) {
			throw new ToolError($entityName . ' ' . $id . ' wasn\'t found, or you may not read it');
		}
		return $item;
	}
}
