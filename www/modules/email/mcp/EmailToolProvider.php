<?php

namespace GO\Email\Mcp;

use GO\Base\Db\FindParams;
use GO\Base\Model\Acl;
use GO\Email\Model\Account;
use go\core\orm\EntityType;
use go\modules\community\mcp\ActiveItemProvider;
use go\modules\community\mcp\KeyToolProvider;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\ToolProvider;

/**
 * E-mail tools for AI assistants, until e-mail has a JMAP API
 *
 * The user picks single e-mail accounts for a key. Assistants can search and read mail, and write drafts, flag and
 * label messages in accounts picked with write access. They can't send: a person always sends the draft. E-mail that
 * is linked to items can be read without a picked account, see {@see LinkedEmailTool}.
 *
 * Only used when the MCP module is installed, see {@see \GO\Email\EmailModule::onMcpToolProviders()}.
 */
class EmailToolProvider implements ToolProvider, KeyToolProvider, ActiveItemProvider
{
	/**
	 * Entity name of an e-mail message in the active item of the web client, see {@see \go\core\util\ActiveItem}
	 */
	const ACTIVE_ITEM_ENTITY = 'Email';

	public function getEntityType(): EntityType
	{
		return Account::entityType();
	}

	public function getPickableItems(): array
	{
		$items = [];
		$accounts = Account::model()->find(FindParams::newInstance()->permissionLevel(Acl::READ_PERMISSION));
		foreach ($accounts as $account) {
			$items[] = ['entityId' => (string) $account->id, 'name' => self::accountName($account)];
		}
		return $items;
	}

	public function mayPick(string $entityId, bool $mayWrite): bool
	{
		if (!ctype_digit($entityId)) {
			return false;
		}
		$account = Account::model()->findByPk($entityId, false, true);
		return $account && $account->checkPermissionLevel($mayWrite ? Acl::CREATE_PERMISSION : Acl::READ_PERMISSION);
	}

	public function getTools(McpKey $key, array $items): array
	{
		$tools = [
			new Mailboxes($key),
			new Query($key),
			new Get($key),
			new Attachment($key)
		];
		foreach ($items as $item) {
			if ($item->mayWrite) {
				$tools[] = new Draft($key);
				$tools[] = new Templates($key);
				$tools[] = new Flag($key);
				$tools[] = new SetLabel($key);
				$tools[] = new Move($key);
				break;
			}
		}
		// Linking doesn't change the mailbox, so a read-only account will do. The key must be allowed to write links.
		if (Link::isAvailable($key)) {
			$tools[] = new Link($key);
		}
		return $tools;
	}

	/**
	 * Reading linked e-mail doesn't need a picked account: who may read the item may read its e-mails
	 */
	public function getKeyTools(McpKey $key): array
	{
		if (!LinkedEmailTool::isAvailable($key)) {
			return [];
		}
		return [
			new LinkedGet($key),
			new LinkedAttachment($key)
		];
	}

	/**
	 * An e-mail message the user has open, as the arguments of email_get
	 *
	 * The id is {accountId, mailbox, uid}. The account must be picked for the key and readable by the user.
	 */
	public function resolveActiveItem(McpKey $key, string $entity, string|array $id): ?array
	{
		if ($entity !== self::ACTIVE_ITEM_ENTITY || !is_array($id)) {
			return null;
		}
		$accountId = $id['accountId'] ?? null;
		$mailbox = $id['mailbox'] ?? null;
		$uid = $id['uid'] ?? null;
		if (!is_scalar($accountId) || !ctype_digit((string) $accountId)
			|| !is_string($mailbox) || $mailbox === '' || strlen($mailbox) > 500 || preg_match('/[\x00-\x1F\x7F]/', $mailbox)
			|| !is_scalar($uid) || !ctype_digit((string) $uid) || (int) $uid < 1) {
			return null;
		}

		if (!$key->findItem(Account::entityType()->getId(), (string) $accountId)) {
			return null;
		}
		$account = Account::model()->findByPk($accountId, false, true);
		if (!$account || !$account->checkPermissionLevel(Acl::READ_PERMISSION)) {
			return null;
		}

		return ['accountId' => (string) $accountId, 'mailbox' => $mailbox, 'uid' => (int) $uid];
	}

	/**
	 * The e-mail address of an account, for the picker and the model
	 */
	public static function accountName(Account $account): string
	{
		$alias = $account->getDefaultAlias();
		return $alias ? $alias->email : $account->username;
	}
}
