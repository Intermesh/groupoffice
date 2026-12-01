<?php

namespace go\core\util;

use go\core\model\Acl;
use go\core\orm\Entity;
use go\core\orm\EntityType;

/**
 * The item a user has open in the web client
 *
 * The web client sets it with User/setActiveItem when the user opens an item, like an e-mail or a contact. Other code,
 * like the MCP server for AI assistants, reads it to find out what "this e-mail" is.
 *
 * Only a reference is stored: the entity name, the id, a title and the time. Never the content of the item. The last
 * write wins, so tabs and devices of the same user overwrite each other.
 *
 * It's stored in the cache, not in the database, so it can be gone at any time, for example after a cache rebuild.
 * APCu, the default cache, isn't shared between servers, and not between PHP-FPM and the CLI. Installations with more
 * than one web server need a shared cache like Redis or Memcached for this to work.
 */
class ActiveItem
{
	/**
	 * Seconds after which the item is no longer the active item
	 */
	const TTL = 1800;

	/**
	 * Maximum length of the title
	 */
	const MAX_TITLE_LENGTH = 200;

	/**
	 * Maximum length of the id, or of the JSON of an id with more than one part
	 */
	const MAX_ID_LENGTH = 1000;

	/**
	 * Set the active item of a user
	 *
	 * @param int $userId
	 * @param string $entity The entity name, like "Contact". Items that aren't JMAP entities have a name of their own,
	 *   like "Email".
	 * @param string|int|array $id The id of the entity. An item that has no single id, like an e-mail message, has an
	 *   object of scalars, like ["accountId" => "1", "mailbox" => "INBOX", "uid" => 12].
	 * @param string $title A title for the user and the AI assistant, like the subject. It's cut to
	 *   {@see MAX_TITLE_LENGTH} characters.
	 * @throws \InvalidArgumentException When the entity name or id is invalid
	 */
	public static function set(int $userId, string $entity, string|int|array $id, string $title): void
	{
		if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,99}$/', $entity)) {
			throw new \InvalidArgumentException('Invalid entity name');
		}

		$item = [
			'entity' => $entity,
			'id' => self::normalizeId($id),
			'title' => StringUtil::cutString(trim($title), self::MAX_TITLE_LENGTH, false, ''),
			'time' => time()
		];

		$cache = go()->getCache();
		// Memcached::set() doesn't overwrite an existing key
		$cache->delete(self::cacheKey($userId));
		$cache->set(self::cacheKey($userId), $item, true, self::TTL);
	}

	/**
	 * Get the active item of a user
	 *
	 * No permissions are checked. Use {@see findEntity()} before using the item.
	 *
	 * @param int $userId
	 * @return array{entity: string, id: string|array, title: string, time: int}|null Null when no item was opened in the
	 *   last {@see TTL} seconds
	 */
	public static function get(int $userId): ?array
	{
		$item = go()->getCache()->get(self::cacheKey($userId));
		if (!is_array($item) || !isset($item['entity'], $item['id'], $item['time'])) {
			return null;
		}
		// Not every cache expires items, like the memory of the current request
		if ($item['time'] < time() - self::TTL) {
			return null;
		}
		return $item;
	}

	/**
	 * Remove the active item of a user
	 */
	public static function clear(int $userId): void
	{
		go()->getCache()->delete(self::cacheKey($userId));
	}

	/**
	 * The JMAP entity of an active item, when the current user may read it
	 *
	 * @param array $item An item of {@see get()}
	 * @return Entity|null Null when the item isn't a JMAP entity, doesn't exist anymore or the user may not read it
	 */
	public static function findEntity(array $item): ?Entity
	{
		if (!is_string($item['id'] ?? null) || !EntityType::existsByName($item['entity'] ?? '')) {
			return null;
		}
		$cls = EntityType::findByName($item['entity'])->getClassName();
		if (!is_a($cls, Entity::class, true)) {
			return null;
		}
		$entity = $cls::findById($item['id']);
		if (!$entity || !$entity->hasPermissionLevel(Acl::LEVEL_READ)) {
			return null;
		}
		return $entity;
	}

	private static function cacheKey(int $userId): string
	{
		return 'active-item-' . $userId;
	}

	/**
	 * @throws \InvalidArgumentException
	 */
	private static function normalizeId(string|int|array $id): string|array
	{
		if (!is_array($id)) {
			$id = (string) $id;
			if ($id === '' || strlen($id) > self::MAX_ID_LENGTH) {
				throw new \InvalidArgumentException('Invalid id');
			}
			return $id;
		}

		if (empty($id) || array_is_list($id)) {
			throw new \InvalidArgumentException('An id with more than one part must be an object');
		}
		foreach ($id as $name => $value) {
			if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,49}$/', (string) $name) || !is_scalar($value) || is_bool($value)) {
				throw new \InvalidArgumentException('Every part of the id must be a string or number');
			}
		}
		if (strlen(json_encode($id)) > self::MAX_ID_LENGTH) {
			throw new \InvalidArgumentException('Invalid id');
		}
		return $id;
	}
}
