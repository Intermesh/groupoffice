<?php

namespace go\modules\community\email\mcp;

use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\Identity;
use go\modules\community\email\model\Mailbox;

/**
 * The picked accounts with their folders, labels and identities
 */
class Mailboxes extends EmailTool
{
	public function getName(): string
	{
		return 'email_mailboxes';
	}

	public function getTitle(): string
	{
		return 'List e-mail accounts and folders';
	}

	public function getDescription(): string
	{
		return 'List the e-mail accounts you may use, with their folders (mailboxId, name, parent, role like "inbox" or '
			. '"sent", and the number of messages and unread messages), labels and the identities to send from with '
			. 'their signatures. Call this first for the accountId and mailboxId of email_query, the labels of email_query '
			. 'and email_label, and the identityId of email_draft. "syncError" tells why the folders of an account may be '
			. 'out of date.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'accountId' => ['type' => 'string', 'description' => 'Only this account. Default: all accounts.']
			],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$accounts = isset($arguments['accountId']) ? [$this->account($arguments['accountId'])] : $this->accounts();

		$list = [];
		foreach ($accounts as $account) {
			$list[] = $this->describe($account);
		}
		return ['accounts' => $list];
	}

	private function describe(EmailAccount $account): array
	{
		$identities = [];
		foreach (Identity::find()->filter(['emailAccountId' => $account->id]) as $identity) {
			$identities[] = [
				'identityId' => (string) $identity->id,
				'name' => $identity->getName(),
				'email' => $identity->getEmail(),
				'isDefault' => $identity->getIsDefault(),
				'signature' => $identity->getTextSignature()
			];
		}

		$mailboxes = [];
		foreach (Mailbox::find()->where(['emailAccountId' => $account->id]) as $mailbox) {
			$mailboxes[] = [
				'mailboxId' => (string) $mailbox->id,
				'name' => $mailbox->name,
				'parentId' => $mailbox->parentId,
				'role' => $mailbox->getRole(),
				'totalEmails' => $mailbox->getTotalEmails(),
				'unreadEmails' => $mailbox->getUnreadEmails()
			];
		}

		$labels = [];
		foreach (self::labels($account) as $keyword => $name) {
			$labels[] = ['name' => $name, 'keyword' => $keyword];
		}

		$item = $this->key->findItem(EmailAccount::entityType()->getId(), (string) $account->id);
		$default = array_values(array_filter($identities, fn($i) => $i['isDefault']))[0] ?? $identities[0] ?? null;
		return [
			'accountId' => (string) $account->id,
			'name' => $default['email'] ?? (string) $account->getUsername(),
			'mayWrite' => (bool) $item?->mayWrite,
			'syncError' => $account->getSyncError(),
			'identities' => $identities,
			'mailboxes' => $mailboxes,
			'labels' => $labels
		];
	}
}
