<?php

namespace GO\Email\Mcp;

use GO\Email\Model\ImapMessage;
use GO\Savemailas\Model\LinkedEmail;
use GO\Savemailas\SavemailasModule;
use go\modules\business\mcp\model\McpKey;
use go\modules\business\mcp\tool\ToolError;

/**
 * Link messages to an item, like a contact or project, as in the web client
 *
 * A copy of the message is stored in GroupOffice and linked to the item, so everyone who may read the item can read the
 * message. Needs the savemailas module.
 *
 * Only offered when "Link" is picked for the key with write access, like Link/set for other items. The account must be
 * picked for the key and readable, and the item must be of an entity type picked for the key and readable, like in the
 * web client.
 */
class Link extends EmailTool
{
	/**
	 * Every message is downloaded and stored, so fewer than the other tools
	 */
	const MAX_LINK_UIDS = 10;

	/**
	 * Whether the tool can be offered for a key
	 *
	 * Checks the savemailas module before any of its classes are loaded, because they're encoded in releases.
	 */
	public static function isAvailable(McpKey $key): bool
	{
		return self::keyMayLink($key) && class_exists(SavemailasModule::class) && \GO::modules()->savemailas;
	}

	/**
	 * Whether "Link" is picked for the key with write access
	 */
	public static function keyMayLink(McpKey $key): bool
	{
		$link = $key->findEntity('Link');
		return $link && $link->mayWrite;
	}

	public function getName(): string
	{
		return 'email_link';
	}

	public function getTitle(): string
	{
		return 'Link e-mail';
	}

	public function getDescription(): string
	{
		return 'Link e-mail messages to an item, like a contact, project or ticket, as "Link" in the web client does. '
			. 'A copy of the message is stored with the item, so everyone who may read the item can read the message. '
			. 'Find the item first with jmap_read. Linking the same message to the same item again does nothing. '
			. 'Read the links of the item with Link/get, where the message is a "LinkedEmail".';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account'],
				'mailbox' => ['type' => 'string', 'description' => 'Folder name, like "INBOX"'],
				'uids' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 1, 'maxItems' => self::MAX_LINK_UIDS, 'description' => 'UIDs of the messages in the folder'],
				'toEntity' => ['type' => 'string', 'description' => 'Entity name of the item, like "Contact" or "Project3"'],
				'toId' => ['type' => 'string', 'description' => 'ID of the item'],
				'description' => ['type' => 'string', 'description' => 'Optional description of the link'],
			],
			'required' => ['accountId', 'mailbox', 'uids', 'toEntity', 'toId'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * Adds a link, it doesn't change or remove anything
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$account = $this->account($arguments['accountId'] ?? null);
		$mailbox = self::mailbox($arguments['mailbox'] ?? null);
		$uids = self::uids($arguments['uids'] ?? null);
		if (count($uids) > self::MAX_LINK_UIDS) {
			throw new ToolError('Link at most ' . self::MAX_LINK_UIDS . ' messages at once');
		}
		$description = $arguments['description'] ?? '';
		if (!is_string($description) || mb_strlen($description) > 190) {
			throw new ToolError('"description" must be a text of at most 190 characters');
		}

		$item = $this->item($arguments['toEntity'] ?? null, $arguments['toId'] ?? null);

		$linked = [];
		foreach ($uids as $uid) {
			try {
				$message = ImapMessage::model()->findByUid($account, $mailbox, $uid);
			} catch (\Exception $e) {
				throw new ToolError('Could not read message ' . $uid . ' in folder "' . $mailbox . '": ' . $e->getMessage());
			}
			if (!$message) {
				throw new ToolError('Message ' . $uid . ' wasn\'t found in folder "' . $mailbox . '"');
			}

			$linkedEmail = LinkedEmail::model()->createFromImapMessage($message, $item, $description);
			$linked[] = ['uid' => $uid, 'linkedEmailId' => (string) $linkedEmail->id];
		}

		return [
			'accountId' => (string) $account->id,
			'mailbox' => $mailbox,
			'toEntity' => $arguments['toEntity'],
			'toId' => (string) $arguments['toId'],
			'linked' => $linked
		];
	}

	/**
	 * The item to link to: of an entity type picked for the key, and readable by the user
	 *
	 * @return \go\core\orm\Entity|\GO\Base\Db\ActiveRecord
	 * @throws ToolError
	 */
	private function item(mixed $entityName, mixed $id): object
	{
		if (!is_string($entityName) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,99}$/', $entityName)) {
			throw new ToolError('"toEntity" must be an entity name, like "Contact"');
		}
		if (!is_scalar($id) || !ctype_digit((string) $id)) {
			throw new ToolError('"toId" must be the ID of the item');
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
