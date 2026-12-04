<?php

namespace go\modules\community\documentserver\model;

use go\core\http\Request;
use go\core\util\DateTime;

/**
 * Audit log of the access of guests and agents to documents
 *
 * Every invite that is created, sent again or revoked, every guest who opens a document, and every failed attempt to
 * open one is logged. The log is the record of who did what: names of authors inside a document can be written by
 * anyone who edits it.
 */
final class Audit
{
	private const TABLE = 'documentserver_audit';

	public const INVITE_CREATE = 'invite.create';
	public const INVITE_RESEND = 'invite.resend';
	public const INVITE_REVOKE = 'invite.revoke';
	public const GUEST_OPEN = 'guest.open';
	public const GUEST_FAIL = 'guest.fail';
	public const GUEST_CONNECT = 'guest.connect';
	public const GUEST_DISCONNECT = 'guest.disconnect';
	public const AGENT_READ = 'agent.read';
	public const AGENT_EDIT = 'agent.edit';
	public const AGENT_REFUSED = 'agent.refused';

	/**
	 * Log an action
	 *
	 * @param string $action One of the constants
	 * @param int|null $fileId The file
	 * @param int|null $inviteId The invite of a guest
	 * @param string|null $authorId The editor user id of who did it, see {@see Author}. Null for the current user. The
	 *   current user is always logged as well, like the user an assistant works for.
	 * @param array $details More about the action, stored as JSON
	 */
	public static function log(string $action, ?int $fileId = null, ?int $inviteId = null, ?string $authorId = null, array $details = []): void
	{
		$userId = go()->getAuthState()?->getUserId();
		$ip = go()->getEnvironment()->isCli() ? null : Request::get()->getRemoteIpAddress();

		go()->getDbConnection()->insert(self::TABLE, [
			'createdAt' => new DateTime(),
			'action' => $action,
			'fileId' => $fileId,
			'inviteId' => $inviteId,
			'userId' => $userId ? (int) $userId : null,
			'authorId' => $authorId,
			'ip' => $ip,
			'details' => empty($details) ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
		])->execute();
	}

	/**
	 * The log of a file, newest first
	 *
	 * @return array[] Rows with createdAt, action, inviteId, userId, authorId, ip and details
	 */
	public static function forFile(int $fileId, int $limit = 100): array
	{
		return go()->getDbConnection()
			->select('createdAt, action, inviteId, userId, authorId, ip, details')
			->from(self::TABLE)
			->where(['fileId' => $fileId])
			->orderBy(['id' => 'DESC'])
			->limit($limit)
			->all();
	}
}
