<?php

namespace go\modules\community\files\model;

use go\core\mail\Message;
use go\core\model\Acl;
use go\core\model\User;
use go\core\util\DateTime;

/**
 * E-mails to users about what changed in the folders they get notified of ({@see FileNode::getNotify()}), and in
 * their subfolders
 *
 * A change is queued in files_notification for each user who is notified of the folder it happened in, except the
 * user who made it, and a cron job sends each user one e-mail with what was queued. The queue holds the names and
 * paths as they were, as the nodes may be gone by then. Only users who may read the folder get a change, checked when
 * it's queued and again when it's sent; a move only tells where to when they may read the destination too.
 *
 * Also what changes in its subfolders, where the old module only told what changed in the folder itself.
 */
class FileNotification
{
	const TYPE_ADDED = 'added';
	const TYPE_RENAMED = 'renamed';
	const TYPE_UPDATED = 'updated';
	const TYPE_MOVED = 'moved';
	const TYPE_DELETED = 'deleted';

	/**
	 * Queue a change in a folder
	 *
	 * @param string $type One of the TYPE_ constants
	 * @param string $folderId The folder that it happened in
	 * @param string $name The name of the node
	 * @param int $nodeAclId The ACL of the node: a folder with an own ACL may hide it from those who read the folder
	 * @param string|null $oldName The name before a rename
	 * @param string|null $toFolderId Where the node moved to
	 */
	public static function queue(string $type, string $folderId, string $name, int $nodeAclId, ?string $oldName = null, ?string $toFolderId = null): void
	{
		$db = go()->getDbConnection();
		// of the folder and of the folders above it
		$userIds = $db->selectSingleValue('DISTINCT u.userId')->from('files_node_user', 'u')
			->join('files_node_tree', 't', 't.ancestorId = u.nodeId')
			->where('t.nodeId', '=', $folderId)->andWhere('u.notify', '=', true)
			->andWhere('u.userId', '!=', (int) go()->getUserId())->all();
		if (!$userIds) {
			return;
		}

		$folder = self::folder($folderId);
		if (!$folder || $folder['inTrash']) {
			return;
		}
		$to = $toFolderId === null ? null : self::folder($toFolderId);

		foreach ($userIds as $userId) {
			$userId = (int) $userId;
			if (!Acl::getUserPermissionLevel($folder['aclId'], $userId) || !Acl::getUserPermissionLevel($nodeAclId, $userId)) {
				continue;
			}
			$mayReadTo = $to && !$to['inTrash'] && Acl::getUserPermissionLevel($to['aclId'], $userId);
			$db->insert('files_notification', [
				'userId' => $userId,
				'type' => $type,
				'folderId' => $folderId,
				'path' => $folder['path'],
				'name' => $name,
				'oldName' => $oldName,
				'toFolderId' => $mayReadTo ? $toFolderId : null,
				'toPath' => $mayReadTo ? $to['path'] : null,
				'changedBy' => go()->getUserId() ?: null,
				'createdAt' => new DateTime(),
			])->execute();
		}
	}

	/**
	 * The ACL and path of a folder, and whether it's the trash or in it
	 *
	 * @return array{aclId: int, path: string, inTrash: bool}|null
	 */
	private static function folder(string $id): ?array
	{
		$row = go()->getDbConnection()->select('n.aclId, ' . FileNode::pathSql('n.id') . ' AS path')
			->from('files_node', 'n')->where('n.id', '=', $id)->single();
		if (!$row) {
			return null;
		}
		$trashId = FileNode::findTrashId();
		$inTrash = $trashId !== null && (bool) go()->getDbConnection()->selectSingleValue('nodeId')->from('files_node_tree')
			->where('nodeId', '=', $id)->andWhere('ancestorId', '=', $trashId)->single();
		return ['aclId' => (int) $row['aclId'], 'path' => (string) $row['path'], 'inTrash' => $inTrash];
	}

	/**
	 * The lines of the e-mail to a user, in the language of the current request, and the IDs of the queued changes they
	 * come from. A change in a folder that the user may not read anymore, or that is gone, is left out, but its ID is
	 * returned so it's removed.
	 *
	 * @return array{lines: string[], ids: string[]}
	 */
	public static function digest(int $userId): array
	{
		$rows = go()->getDbConnection()->select('q.*, f.aclId, t.aclId AS toAclId')->from('files_notification', 'q')
			->join('files_node', 'f', 'f.id = q.folderId', 'LEFT')
			->join('files_node', 't', 't.id = q.toFolderId', 'LEFT')
			->where('q.userId', '=', $userId)->orderBy(['q.id' => 'ASC'])->all();

		$lines = [];
		$ids = [];
		$names = [];
		foreach ($rows as $row) {
			$ids[] = (string) $row['id'];
			if ($row['aclId'] === null || !Acl::getUserPermissionLevel((int) $row['aclId'], $userId)) {
				continue;
			}
			$toPath = $row['toAclId'] !== null && Acl::getUserPermissionLevel((int) $row['toAclId'], $userId) ? $row['toPath'] : null;
			$by = $names[$row['changedBy']] ??= self::userName($row['changedBy']);
			$lines[] = self::line($row, $toPath, $by);
		}
		return ['lines' => $lines, 'ids' => $ids];
	}

	private static function userName(?string $userId): string
	{
		$name = $userId === null ? null : go()->getDbConnection()->selectSingleValue('displayName')->from('core_user')
			->where('id', '=', $userId)->single();
		return $name ?: go()->t("Deleted user", 'community', 'files');
	}

	private static function line(array $row, ?string $toPath, string $by): string
	{
		$t = fn(string $s) => go()->t($s, 'community', 'files');
		return match ($row['type']) {
			self::TYPE_ADDED => sprintf($t("%s was added to %s by %s"), $row['name'], $row['path'], $by),
			self::TYPE_RENAMED => sprintf($t("%s was renamed to %s in %s by %s"), $row['oldName'], $row['name'], $row['path'], $by),
			self::TYPE_UPDATED => sprintf($t("%s was changed in %s by %s"), $row['name'], $row['path'], $by),
			self::TYPE_MOVED => $toPath === null
				? sprintf($t("%s was moved out of %s by %s"), $row['name'], $row['path'], $by)
				: sprintf($t("%s was moved from %s to %s by %s"), $row['name'], $row['path'], $toPath, $by),
			default => sprintf($t("%s was deleted from %s by %s"), $row['name'], $row['path'], $by),
		};
	}

	/**
	 * Send every user the changes that were queued for them, and remove those from the queue
	 *
	 * @param callable(Message, User): void|null $send Sends the message, by default with the mailer of the system
	 * @return int The number of e-mails sent
	 */
	public static function sendAll(?callable $send = null): int
	{
		$send ??= fn(Message $message) => go()->getMailer()->send($message);
		$userIds = go()->getDbConnection()->selectSingleValue('DISTINCT userId')->from('files_notification')->all();
		$sent = 0;
		foreach ($userIds as $userId) {
			$user = User::findById($userId, ['id', 'displayName', 'email', 'language', 'enabled']);
			if (!$user) {
				continue;
			}
			$oldLanguage = go()->getLanguage()->getIsoCode();
			go()->getLanguage()->setLanguage($user->language);
			try {
				$digest = self::digest((int) $userId);
				if ($digest['lines'] && $user->enabled) {
					$message = go()->getMailer()->compose()
						->setTo(new \go\core\mail\Address($user->email, $user->displayName))
						->setSubject(go()->t("Changes in your folders", 'community', 'files'))
						->setBody(implode("\n", $digest['lines']) . "\n", 'text/plain');
					$send($message, $user);
					$sent++;
				}
				go()->getDbConnection()->delete('files_notification', ['id' => $digest['ids']])->execute();
			} catch (\Throwable $e) {
				// the changes stay queued for the next run, and the other users still get theirs
				\go\core\ErrorHandler::logException($e);
			} finally {
				go()->getLanguage()->setLanguage($oldLanguage);
			}
		}
		return $sent;
	}
}
