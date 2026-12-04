<?php

namespace go\modules\community\documentserver\model;

/**
 * The user ids that the editor gets for the people and agents in a document
 *
 * The document server attributes changes and comments to "editorConfig.user.id". GroupOffice users get their numeric
 * user id. Guests and AI agents get an id with a prefix, so they can never be taken for a GroupOffice user.
 */
final class Author
{
	public const KIND_USER = 'user';
	public const KIND_AGENT = 'agent';
	public const KIND_GUEST = 'guest';

	/**
	 * The id of a GroupOffice user
	 */
	public static function user(int $userId): string
	{
		return (string) $userId;
	}

	/**
	 * The id of an AI agent that works for a user through an MCP key
	 */
	public static function agent(int $keyId, int $userId): string
	{
		return self::KIND_AGENT . '-' . $keyId . '-' . $userId;
	}

	/**
	 * The id of a guest who was invited to edit a file
	 */
	public static function guest(int $inviteId): string
	{
		return self::KIND_GUEST . '-' . $inviteId;
	}

	/**
	 * What kind of author an id is
	 *
	 * @return string|null One of the KIND_* constants, or null for an id that GroupOffice didn't make
	 */
	public static function kind(string $id): ?string
	{
		return match (true) {
			(bool) preg_match('/^[1-9][0-9]*$/', $id) => self::KIND_USER,
			(bool) preg_match('/^agent-[1-9][0-9]*-[1-9][0-9]*$/', $id) => self::KIND_AGENT,
			(bool) preg_match('/^guest-[1-9][0-9]*$/', $id) => self::KIND_GUEST,
			default => null
		};
	}

	/**
	 * The GroupOffice user of an id: the user, or the user the agent works for
	 *
	 * @return int|null Null for a guest or an unknown id
	 */
	public static function userId(string $id): ?int
	{
		return match (self::kind($id)) {
			self::KIND_USER => (int) $id,
			self::KIND_AGENT => (int) explode('-', $id)[2],
			default => null
		};
	}

	/**
	 * The invite of a guest's id
	 *
	 * @return int|null Null for an id that isn't a guest's
	 */
	public static function inviteId(string $id): ?int
	{
		return self::kind($id) === self::KIND_GUEST ? (int) substr($id, strlen(self::KIND_GUEST) + 1) : null;
	}
}
