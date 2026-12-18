<?php

namespace GO\Email\Mcp;

use GO\Base\Model\Acl;
use GO\Email\Model\SavedMessage;
use go\core\model\Link as CoreLink;
use GO\Savemailas\Model\LinkedEmail;
use GO\Savemailas\SavemailasModule;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\tool\ToolError;

/**
 * Base of the tools that read a linked e-mail: a copy of a message that is stored with an item, like a task or contact
 *
 * Linked e-mails don't need a picked e-mail account: who may read the item may read its e-mails, also without access to
 * the mailbox the message came from. Every call checks that the user may read the linked e-mail and that it's linked
 * to an item the user may read, of an entity type that is picked for the key. Needs the savemailas module.
 */
abstract class LinkedEmailTool extends EmailTool
{
	/**
	 * Links of a linked e-mail that are checked for an item the key allows
	 */
	const MAX_LINKS = 100;

	/**
	 * Whether the tools can be used with the key: the key must read links, where the AI finds the linked e-mails
	 *
	 * Checks the savemailas module before any of its classes are loaded, because they're encoded in releases.
	 */
	public static function isAvailable(McpKey $key): bool
	{
		return $key->findEntity('Link') !== null && self::savemailasAvailable();
	}

	/**
	 * LinkedEmail has no JMAP API, so a JMAP call on it refers the model to these tools
	 */
	public function getEntityName(): ?string
	{
		return 'LinkedEmail';
	}

	/**
	 * Schema of the ID of a linked e-mail
	 */
	protected static function linkedEmailIdSchema(): array
	{
		return ['linkedEmailId' => ['type' => 'string', 'description' => 'ID of the linked e-mail: the toId of a Link with toEntity "LinkedEmail", or the linkedEmailId of email_link']];
	}

	/**
	 * Find a linked e-mail the tool may read
	 *
	 * @param mixed $id From the arguments of the model
	 * @param array $items Set to the readable items it's linked to, of entity types picked for the key
	 * @throws ToolError
	 */
	protected function linkedEmail(mixed $id, ?array &$items = null): LinkedEmail
	{
		if (!is_scalar($id) || !ctype_digit((string) $id) || (string) $id === '0') {
			throw new ToolError('"linkedEmailId" must be the ID of a linked e-mail, the toId of a Link with toEntity "LinkedEmail"');
		}

		$notFound = 'Linked e-mail ' . $id . ' wasn\'t found, or you may not read it';
		$linkedEmail = LinkedEmail::model()->findByPk($id, false, true);
		if (!$linkedEmail || !$linkedEmail->checkPermissionLevel(Acl::READ_PERMISSION)) {
			throw new ToolError($notFound);
		}

		// The ACL is a copy of the ACL of the item it was linked to. The key may only reach it through an item of an entity
		// type that is picked for it, like it would through Link/get.
		$items = [];
		$links = CoreLink::findLinks($linkedEmail)->limit(self::MAX_LINKS)->all();
		foreach ($links as $link) {
			$entity = $link->getToEntity();
			if (!$this->key->findEntity($entity) || !SavemailasModule::getLinkModel($entity, $link->toId)) {
				continue;
			}
			$items[] = ['entity' => $entity, 'id' => (string) $link->toId];
		}
		if (empty($items)) {
			throw new ToolError('Linked e-mail ' . $id . ' isn\'t linked to an item you may read of an entity that is allowed for this key. Call list_entities for the entities you may use.');
		}

		return $linkedEmail;
	}

	/**
	 * The stored message of a linked e-mail
	 *
	 * @throws ToolError
	 */
	protected static function message(LinkedEmail $linkedEmail): SavedMessage
	{
		try {
			$message = $linkedEmail->getMessage();
		} catch (\Exception $e) {
			throw new ToolError('Could not read linked e-mail ' . $linkedEmail->id . ': ' . $e->getMessage());
		}
		if (!$message) {
			throw new ToolError('The message file of linked e-mail ' . $linkedEmail->id . ' is missing');
		}
		return $message;
	}

	public function isReadOnly(): bool
	{
		return true;
	}
}
