<?php

namespace go\modules\community\mcp\tool;

use go\core\util\ActiveItem;
use go\modules\community\mcp\ActiveItemProvider;
use go\modules\community\mcp\Server;

/**
 * The item the user has open in the web client
 *
 * Returns a reference only. The assistant reads the item with jmap_read or the tools of a module, like email_get. The
 * item must be of an entity type picked for the key, and the user must still be allowed to read it.
 */
class GetActiveItem extends Tool
{
	public function getName(): string
	{
		return 'get_active_item';
	}

	public function getTitle(): string
	{
		return 'Get active item';
	}

	public function getDescription(): string
	{
		return 'Returns the item the user currently has open in the GroupOffice web client: its entity, id and title, '
			. 'not its content. Call this when the user refers to "this email", "this contact", "the item I\'m looking '
			. 'at", "this document", "this spreadsheet" or similar without identifying it, then read the item with '
			. 'jmap_read, for an email with email_get, or for a file that the user has open in the editor with '
			. 'document_read (a text document), spreadsheet_read (a spreadsheet) or presentation_read (a presentation). '
			. 'Check secondsAgo: if the item was opened a while ago or doesn\'t match what the user '
			. 'describes, confirm with the user before acting.';
	}

	public function getInputSchema(): array
	{
		return self::noArguments();
	}

	public function call(array $arguments): array
	{
		$item = ActiveItem::get(go()->getAuthState()->getUserId());
		if (!$item) {
			return self::none('The user has no item open in the web client, or opened it more than '
				. (ActiveItem::TTL / 60) . ' minutes ago.');
		}

		if (is_string($item['id']) && $this->key->findEntity($item['entity'])) {
			// A JMAP entity
			$entity = ActiveItem::findEntity($item);
			if (!$entity) {
				return self::none('The item the user has open isn\'t available to you.');
			}
			$id = $item['id'];
			// The title of the entity itself is more reliable than the one the client sent
			$title = $entity->title() ?: $item['title'];
		} else {
			$id = $this->resolveOther($item);
			if ($id === null) {
				return self::none('The item the user has open isn\'t available to you.');
			}
			$title = $item['title'];
		}

		return [
			'activeItem' => [
				'entity' => $item['entity'],
				'id' => $id,
				'title' => $title,
				'openedAt' => date(DATE_ATOM, $item['time']),
				'secondsAgo' => max(0, time() - $item['time'])
			]
		];
	}

	/**
	 * The id of an item that isn't a JMAP entity the key can use, like an e-mail, from the tool provider of its module
	 *
	 * @return array|null Null when no provider knows the item, or it's not picked for the key or not readable
	 */
	private function resolveOther(array $item): ?array
	{
		foreach (Server::toolProviders() as $provider) {
			if ($provider instanceof ActiveItemProvider) {
				$id = $provider->resolveActiveItem($this->key, $item['entity'], $item['id']);
				if ($id !== null) {
					return $id;
				}
			}
		}
		return null;
	}

	private static function none(string $reason): array
	{
		return ['activeItem' => null, 'reason' => $reason];
	}
}
