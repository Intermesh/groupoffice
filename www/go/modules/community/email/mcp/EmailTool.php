<?php

namespace go\modules\community\email\mcp;

use go\core\jmap\SetError;
use go\core\model\Acl;
use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\Mailbox;
use go\modules\community\mcp\tool\Tool;
use go\modules\community\mcp\tool\ToolError;

/**
 * Base of the e-mail tools: every call checks that the account is picked for the key and that the user may use it now
 *
 * The tools work on the index and the JMAP methods of the module, so the permissions of the account apply as they do
 * in the web client. A message is its Email ID, a folder its Mailbox ID.
 */
abstract class EmailTool extends Tool
{
	/**
	 * Messages that one call may change
	 */
	const MAX_EMAILS = 50;

	/**
	 * Characters of the text of a message that are returned
	 */
	const MAX_TEXT_LENGTH = 50000;

	/**
	 * Find an account the tool may use
	 *
	 * @param mixed $accountId From the arguments of the model
	 * @param int|null $writeLevel For tools that change mail: the permission level the user needs on the account, like
	 *   {@see EmailAccount::LEVEL_USE}. The account must then be picked with write access. Null for tools that only read.
	 * @throws ToolError
	 */
	protected function account(mixed $accountId, ?int $writeLevel = null): EmailAccount
	{
		if (!is_scalar($accountId) || !ctype_digit((string) $accountId)) {
			throw new ToolError('"accountId" must be the ID of an e-mail account from email_mailboxes');
		}

		$item = $this->key->findItem(EmailAccount::entityType()->getId(), (string) $accountId);
		if (!$item) {
			throw new ToolError('E-mail account ' . $accountId . ' isn\'t allowed for this key. Call email_mailboxes for the accounts you may use.');
		}
		if (isset($writeLevel) && !$item->mayWrite) {
			throw new ToolError('This key may only read e-mail account ' . $accountId . ', not change it');
		}

		// The user may have lost access after the account was picked
		$account = EmailAccount::findById($accountId);
		if (!$account || !$account->hasPermissionLevel($writeLevel ?? Acl::LEVEL_READ)) {
			throw new ToolError('You don\'t have access to e-mail account ' . $accountId);
		}

		return $account;
	}

	/**
	 * The accounts picked for the key that the user may still read
	 *
	 * @return EmailAccount[]
	 */
	protected function accounts(): array
	{
		$accounts = [];
		foreach ($this->key->getItems(EmailAccount::entityType()->getId()) as $item) {
			$account = EmailAccount::findById($item->entityId);
			if ($account && $account->hasPermissionLevel(Acl::LEVEL_READ)) {
				$accounts[] = $account;
			}
		}
		return $accounts;
	}

	/**
	 * Find a message the tool may use: its account must be picked for the key
	 *
	 * @param mixed $emailId From the arguments of the model
	 * @param int|null $writeLevel See {@see account()}
	 * @throws ToolError
	 */
	protected function email(mixed $emailId, ?int $writeLevel = null, string $field = 'emailId'): Email
	{
		if (!is_scalar($emailId) || !ctype_digit((string) $emailId)) {
			throw new ToolError('"' . $field . '" must be the ID of a message from email_query');
		}
		$email = Email::findById($emailId);
		// Not readable is the same as not found, so the model can't probe other accounts
		if (!$email || !$this->key->findItem(EmailAccount::entityType()->getId(), (string) $email->emailAccountId)) {
			throw new ToolError('Message ' . $emailId . ' wasn\'t found in the e-mail accounts of this key');
		}
		$this->account($email->emailAccountId, $writeLevel);
		return $email;
	}

	/**
	 * Messages of one account from the arguments of the model
	 *
	 * @param int|null $writeLevel See {@see account()}
	 * @return Email[]
	 * @throws ToolError
	 */
	protected function emails(mixed $emailIds, ?int $writeLevel = null): array
	{
		if (!is_array($emailIds) || !array_is_list($emailIds) || empty($emailIds) || count($emailIds) > self::MAX_EMAILS) {
			throw new ToolError('"emailIds" must be a list of 1 to ' . self::MAX_EMAILS . ' message IDs from email_query');
		}
		$emails = [];
		foreach (array_unique(array_map(fn($id) => is_scalar($id) ? (string) $id : '', $emailIds)) as $emailId) {
			$emails[] = $this->email($emailId, $writeLevel, 'emailIds');
		}
		if (count(array_unique(array_map(fn(Email $e) => (string) $e->emailAccountId, $emails))) > 1) {
			throw new ToolError('"emailIds" must be messages of one e-mail account');
		}
		return $emails;
	}

	/**
	 * Find a mailbox of an account
	 *
	 * @param mixed $mailboxId From the arguments of the model, null for the inbox
	 * @throws ToolError
	 */
	protected static function mailbox(EmailAccount $account, mixed $mailboxId, string $field = 'mailboxId'): Mailbox
	{
		if ($mailboxId === null || $mailboxId === '') {
			$mailbox = Mailbox::find()->where(['emailAccountId' => $account->id, 'role' => 'inbox'])->single();
			if (!$mailbox) {
				throw new ToolError('E-mail account ' . $account->id . ' has no inbox yet. Give a "' . $field . '" from email_mailboxes.');
			}
			return $mailbox;
		}
		$mailbox = is_scalar($mailboxId) && ctype_digit((string) $mailboxId) ? Mailbox::findById($mailboxId) : null;
		if (!$mailbox || (string) $mailbox->emailAccountId !== (string) $account->id) {
			throw new ToolError('"' . $field . '" must be the ID of a folder of e-mail account ' . $account->id . ' from email_mailboxes');
		}
		return $mailbox;
	}

	/**
	 * The labels of an account by IMAP keyword, in lower case like the keywords of a message
	 *
	 * @return array<string, string> The names by keyword
	 */
	protected static function labels(EmailAccount|string|int $account): array
	{
		$accountId = $account instanceof EmailAccount ? $account->id : $account;
		$labels = [];
		$rows = go()->getDbConnection()->select('flag, name')->from('em_labels')
			->where('account_id', '=', $accountId)
			->orderBy(['name' => 'ASC'])
			->all();
		foreach ($rows as $row) {
			$labels[strtolower($row['flag'])] = $row['name'];
		}
		return $labels;
	}

	/**
	 * Find a label of the account by its name or keyword
	 *
	 * Only labels of the account are accepted, so the model can't set any other keyword, like "$draft".
	 *
	 * @return string The keyword
	 * @throws ToolError
	 */
	protected static function labelKeyword(EmailAccount|string|int $account, mixed $name): string
	{
		$accountId = $account instanceof EmailAccount ? $account->id : $account;
		if (is_string($name) && $name !== '') {
			$name = mb_strtolower(trim($name));
			foreach (self::labels($accountId) as $keyword => $label) {
				if ($keyword === $name || mb_strtolower($label) === $name) {
					return $keyword;
				}
			}
		}
		throw new ToolError('"label" must be the name of a label of e-mail account ' . $accountId . ' from email_mailboxes');
	}

	/**
	 * The names of the labels in the keywords of a message
	 *
	 * @param array<string, bool> $keywords
	 * @param array<string, string> $labels Of {@see labels()}
	 * @return string[]
	 */
	protected static function labelNames(array $keywords, array $labels): array
	{
		$names = [];
		foreach (array_keys($keywords) as $keyword) {
			if (isset($labels[strtolower($keyword)])) {
				$names[] = $labels[strtolower($keyword)];
			}
		}
		return $names;
	}

	/**
	 * Addresses of Email/get as text, like "John <john@example.com>, mary@example.com"
	 */
	protected static function addressText(?array $addresses): string
	{
		$list = [];
		foreach ($addresses ?? [] as $address) {
			$name = trim((string) ($address['name'] ?? ''));
			$email = (string) ($address['email'] ?? '');
			$list[] = $name === '' ? $email : $name . ' <' . $email . '>';
		}
		return implode(', ', $list);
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
	 * Run Email/set with updates, and throw the first error
	 *
	 * @param array<string, array> $update The patches by Email ID
	 * @throws ToolError
	 */
	protected static function updateEmails(array $update): void
	{
		try {
			$result = (new EmailController())->set(['update' => $update])->getArrayCopy();
		} catch (\Exception $e) {
			throw new ToolError('The messages could not be changed: ' . $e->getMessage());
		}
		foreach ($result['notUpdated'] ?? [] as $emailId => $error) {
			throw new ToolError('Message ' . $emailId . ' could not be changed: ' . self::setErrorText($error));
		}
	}

	/**
	 * The text of a SetError of a JMAP set method
	 */
	protected static function setErrorText(mixed $error): string
	{
		if ($error instanceof SetError) {
			return (string) ($error->description ?? $error->type);
		}
		if (is_array($error)) {
			return (string) ($error['description'] ?? $error['type'] ?? 'unknown error');
		}
		return 'unknown error';
	}
}
