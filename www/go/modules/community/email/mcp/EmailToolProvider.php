<?php

namespace go\modules\community\email\mcp;

use go\core\event\EventEmitterTrait;
use go\core\model\Acl;
use go\core\orm\EntityType;
use go\core\util\ArrayObject;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\mcp\ActiveItemProvider;
use go\modules\community\mcp\KeyToolProvider;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\ToolProvider;

/**
 * E-mail tools for AI assistants
 *
 * The user picks single e-mail accounts for a key. Assistants can search and read mail, and write drafts, flag, label
 * and move messages in accounts picked with write access. They can't send: a person always sends the draft. The tools
 * work on the index and the JMAP methods of the module, whatever mail client the user chose.
 *
 * Other modules add tools with {@see EVENT_TOOLS} and {@see EVENT_KEY_TOOLS}, like savemailas, which links messages.
 *
 * Only used when the MCP module is available, see {@see \go\modules\community\email\Module::defineListeners()}.
 */
class EmailToolProvider implements ToolProvider, KeyToolProvider, ActiveItemProvider
{
	use EventEmitterTrait;

	/**
	 * Tools for the picked accounts: function(McpKey $key, McpKeyEntity[] $items, ArrayObject $tools)
	 */
	const EVENT_TOOLS = 'tools';

	/**
	 * Tools for every key, also without picked accounts: function(McpKey $key, ArrayObject $tools)
	 */
	const EVENT_KEY_TOOLS = 'keytools';

	/**
	 * Entity name of an e-mail message in the active item of the web client, see {@see \go\core\util\ActiveItem}
	 */
	const ACTIVE_ITEM_ENTITY = 'Email';

	public function getEntityType(): EntityType
	{
		return EmailAccount::entityType();
	}

	public function getPickableItems(): array
	{
		$items = [];
		foreach (EmailAccount::find()->filter(['permissionLevel' => Acl::LEVEL_READ]) as $account) {
			$items[] = ['entityId' => (string) $account->id, 'name' => self::accountName($account)];
		}
		return $items;
	}

	public function mayPick(string $entityId, bool $mayWrite): bool
	{
		if (!ctype_digit($entityId)) {
			return false;
		}
		$account = EmailAccount::findById($entityId);
		return $account && $account->hasPermissionLevel($mayWrite ? EmailAccount::LEVEL_USE : Acl::LEVEL_READ);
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
				$tools[] = new Label($key);
				$tools[] = new Move($key);
				break;
			}
		}

		$more = new ArrayObject();
		static::fireEvent(self::EVENT_TOOLS, $key, $items, $more);
		return array_merge($tools, $more->getArrayCopy());
	}

	public function getKeyTools(McpKey $key): array
	{
		$tools = new ArrayObject();
		static::fireEvent(self::EVENT_KEY_TOOLS, $key, $tools);
		return $tools->getArrayCopy();
	}

	/**
	 * An e-mail message the user has open, as the arguments of email_get
	 *
	 * The id is the Email ID, or {accountId, mailbox, uid} from the old e-mail module's client. Its account must be
	 * picked for the key and readable by the user.
	 */
	public function resolveActiveItem(McpKey $key, string $entity, string|array $id): ?array
	{
		if ($entity !== self::ACTIVE_ITEM_ENTITY) {
			return null;
		}
		if (is_array($id)) {
			$id = self::legacyEmailId($id);
		}
		if (!isset($id) || !ctype_digit($id)) {
			return null;
		}
		$email = Email::findById($id);
		if (!$email || !$key->findItem(EmailAccount::entityType()->getId(), (string) $email->emailAccountId)) {
			return null;
		}
		$account = EmailAccount::findById($email->emailAccountId);
		if (!$account || !$account->hasPermissionLevel(Acl::LEVEL_READ)) {
			return null;
		}
		return ['emailId' => $id];
	}

	/**
	 * The Email ID of a message the old e-mail module's client has open, from the index
	 *
	 * @param array $id {accountId, mailbox, uid}
	 * @return string|null Null when it isn't in the index (yet)
	 */
	private static function legacyEmailId(array $id): ?string
	{
		$accountId = $id['accountId'] ?? null;
		$mailbox = $id['mailbox'] ?? null;
		$uid = $id['uid'] ?? null;
		if (!is_scalar($accountId) || !ctype_digit((string) $accountId) || !is_string($mailbox) || !is_scalar($uid) || !ctype_digit((string) $uid)) {
			return null;
		}
		$emailId = go()->getDbConnection()->selectSingleValue('map.emailId')
			->from('email_map', 'map')
			->join('email_mailbox', 'mailbox', 'mailbox.id = map.mailboxId')
			->where(['mailbox.emailAccountId' => $accountId, 'mailbox.imapName' => $mailbox, 'map.uid' => $uid])
			->single();
		return $emailId ? (string) $emailId : null;
	}

	/**
	 * The address of an account, for the picker: its default identity, or else the user name
	 */
	public static function accountName(EmailAccount $account): string
	{
		$email = go()->getDbConnection()->selectSingleValue('email')->from('em_aliases')
			->where(['account_id' => $account->id])
			->orderBy(['default' => 'DESC', 'id' => 'ASC'])
			->single();
		return $email ?: (string) $account->getUsername();
	}
}
