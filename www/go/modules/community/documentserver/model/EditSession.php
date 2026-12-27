<?php

namespace go\modules\community\documentserver\model;

use go\core\util\DateTime;
use go\modules\community\files\service\FileInfo;

/**
 * An editing session of a file on the document server
 *
 * Everyone who opens the file while it's open in the editor must get the same document key, or they edit separate
 * copies. The key used to be made from the modification time of the file, so it changed after a forcesave and the
 * next person got a copy of their own. Now the key is stored and reused while the session is open. It's replaced by a
 * new key when the document server has saved the document after the last person left, or when the file was changed
 * outside the editor.
 *
 * At most one session of a file is open: the column "isOpen" is 1 for the open session and NULL for closed ones, and
 * (fileId, isOpen) is unique. That also holds when two web servers open a session at the same time.
 *
 * Closed sessions are kept for a while, because people who still had the document open with an older key may save
 * after the key was replaced.
 */
final class EditSession
{
	private const TABLE = 'documentserver_session';
	private const USER_TABLE = 'documentserver_session_user';

	/**
	 * Days that closed sessions are kept, see {@see collectGarbage()}
	 */
	public const KEEP_CLOSED_DAYS = 30;

	private function __construct(
		public readonly int $id,
		public readonly int $fileId,
		public readonly string $docKey,
		private int $fileMtime,
		private ?DateTime $savedAt,
		private bool $open
	) {
	}

	/**
	 * The session of a file to open the editor with
	 *
	 * Returns the open session, or opens a new one. When the file was changed after the open session started, and
	 * not by a save of that session, a new session is started on the new content.
	 *
	 * @param int $fileId
	 * @param int $fileMtime The modification time of the file on disk
	 * @param string|null $keyIfNew The key for a new session instead of a random one. Used for a document that was
	 *   opened before GroupOffice stored sessions, so people who open it now join the people who are still editing it.
	 *   A random key is used when a session already had this key.
	 */
	public static function open(int $fileId, int $fileMtime, ?string $keyIfNew = null): self
	{
		$session = self::findOpen($fileId);
		if ($session && $session->fileMtime === $fileMtime) {
			return $session;
		}

		if ($session) {
			go()->debug("Document server: file $fileId changed outside the editor, a new session starts");
			$session->close();
		}

		// Another request may open a session at the same time. Only one insert succeeds, so both use that one.
		go()->getDbConnection()->insertIgnore(self::TABLE, [
			'fileId' => $fileId,
			'docKey' => isset($keyIfNew) && !self::keyExists($keyIfNew) ? $keyIfNew : self::generateKey(),
			'fileMtime' => $fileMtime,
			'createdAt' => new DateTime(),
			'isOpen' => 1
		])->execute();

		$session = self::findOpen($fileId);
		if (!$session) {
			throw new \RuntimeException("Could not open an editing session for file " . $fileId);
		}
		return $session;
	}

	/**
	 * The session to open the editor of a file with
	 *
	 * A document that was opened before GroupOffice stored sessions is locked by the editor and has the key that was
	 * made from the modification time, so people who open it now join the people who are still editing it.
	 * TODO: remove the old key when no document can still be open from before the upgrade.
	 */
	public static function openForFile(FileInfo $file): self
	{
		$mtime = $file->modifiedAt->getTimestamp();
		$legacyKey = $file->lock?->id === \go\modules\community\documentserver\Module::LOCK_ID
			? \go\modules\community\documentserver\service\DocumentService::GenerateRevisionId($file->id . $mtime)
			: null;
		return self::open((int) $file->id, $mtime, $legacyKey);
	}

	/**
	 * The number of people connected to open sessions of all files
	 *
	 * The document server counts connections like this, see {@see Backend::$connections} for its limit.
	 */
	public static function countConnections(): int
	{
		return (int) go()->getDbConnection()
			->selectSingleValue('COUNT(*)')
			->from(self::USER_TABLE, 'su')
			->join(self::TABLE, 's', 's.id = su.sessionId')
			->where(['s.isOpen' => 1, 'su.disconnectedAt' => null])
			->single();
	}

	/**
	 * The open session of a file
	 */
	public static function findOpen(int $fileId): ?self
	{
		return self::findBy(['fileId' => $fileId, 'isOpen' => 1]);
	}

	/**
	 * The files that have an open session
	 *
	 * @return int[]
	 */
	public static function openFileIds(): array
	{
		return array_map('intval', go()->getDbConnection()
			->selectSingleValue('fileId')
			->from(self::TABLE)
			->where(['isOpen' => 1])
			->all());
	}

	/**
	 * A session by its id, open or closed
	 */
	public static function findById(int $id): ?self
	{
		return self::findBy(['id' => $id]);
	}

	private static function findBy(array $where): ?self
	{
		$row = go()->getDbConnection()
			->select('id, fileId, docKey, fileMtime, savedAt, isOpen')
			->from(self::TABLE)
			->where($where)
			->single();

		if (!$row) {
			return null;
		}

		return new self(
			(int) $row['id'],
			(int) $row['fileId'],
			$row['docKey'],
			(int) $row['fileMtime'],
			isset($row['savedAt']) ? new DateTime($row['savedAt'], new \DateTimeZone('UTC')) : null,
			!empty($row['isOpen'])
		);
	}

	private static function keyExists(string $key): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from(self::TABLE)->where(['docKey' => $key])->single();
	}

	/**
	 * A key that the document server accepts: up to 128 of 0-9, a-z, A-Z, "-", ".", "_" and "="
	 */
	private static function generateKey(): string
	{
		return bin2hex(random_bytes(16));
	}

	public function isOpen(): bool
	{
		return $this->open;
	}

	/**
	 * When the document server last saved the session, by a forcesave. Null when it hasn't saved yet.
	 */
	public function getSavedAt(): ?DateTime
	{
		return $this->savedAt;
	}

	/**
	 * Close the session, so the next person who opens the file gets a new key
	 *
	 * Everyone is disconnected. People who still have the document open can still save with the old key.
	 */
	public function close(): void
	{
		go()->getDbConnection()->update(self::TABLE, ['isOpen' => null, 'closedAt' => new DateTime()], ['id' => $this->id])->execute();
		$this->open = false;
		$this->setConnectedUsers([]);
	}

	/**
	 * Store that the document server saved the session without closing it, by a forcesave
	 *
	 * The new modification time of the file is stored, so the next person who opens the file still joins this
	 * session.
	 *
	 * @param int $fileMtime The modification time of the saved file on disk
	 */
	public function saved(int $fileMtime): void
	{
		$this->fileMtime = $fileMtime;
		$this->savedAt = new DateTime('now', new \DateTimeZone('UTC'));
		go()->getDbConnection()->update(self::TABLE, ['fileMtime' => $fileMtime, 'savedAt' => $this->savedAt], ['id' => $this->id])->execute();
	}

	/**
	 * Store who is connected now, from the "users" of a callback
	 *
	 * People who aren't in the list anymore are marked as disconnected.
	 *
	 * @param string[] $authorIds The editor user ids, see {@see Author}
	 */
	public function setConnectedUsers(array $authorIds): void
	{
		$db = go()->getDbConnection();
		$now = new DateTime();
		$authorIds = array_values(array_unique(array_filter($authorIds, fn($id) => is_string($id) && $id !== '' && strlen($id) <= 64)));

		$disconnect = ['sessionId' => $this->id, 'disconnectedAt' => null];
		$query = (new \go\core\db\Query())->where($disconnect);
		if (!empty($authorIds)) {
			$query->andWhere('authorId', 'NOT IN', $authorIds);
		}
		$db->update(self::USER_TABLE, ['disconnectedAt' => $now], $query)->execute();

		foreach ($authorIds as $authorId) {
			$db->insert(self::USER_TABLE, [
				'sessionId' => $this->id,
				'authorId' => $authorId,
				'connectedAt' => $now,
				'disconnectedAt' => null
			// Someone who reconnects gets a new connection time. The assignments run in this order, so connectedAt is
			// set before disconnectedAt is cleared.
			], [], new \go\core\db\Expression('connectedAt = IF(disconnectedAt IS NULL, connectedAt, VALUES(connectedAt)), disconnectedAt = NULL'))->execute();
		}
	}

	/**
	 * The editor user ids of the people connected to the session
	 *
	 * @return string[]
	 */
	public function getConnectedUsers(): array
	{
		return go()->getDbConnection()
			->selectSingleValue('authorId')
			->from(self::USER_TABLE)
			->where(['sessionId' => $this->id, 'disconnectedAt' => null])
			->all();
	}

	/**
	 * The last time something happened in the session: it started, saved, or someone connected or disconnected
	 */
	public function lastActivityAt(): DateTime
	{
		$db = go()->getDbConnection();
		$times = [
			$db->selectSingleValue('createdAt')->from(self::TABLE)->where(['id' => $this->id])->single(),
			$this->savedAt,
			$db->selectSingleValue('MAX(GREATEST(connectedAt, COALESCE(disconnectedAt, connectedAt)))')->from(self::USER_TABLE)->where(['sessionId' => $this->id])->single()
		];

		$last = new DateTime('@0');
		foreach ($times as $time) {
			if (is_string($time)) {
				$time = new DateTime($time, new \DateTimeZone('UTC'));
			}
			if ($time instanceof \DateTimeInterface && $time > $last) {
				$last = DateTime::createFromInterface($time);
			}
		}
		return $last;
	}

	/**
	 * Delete sessions that were closed more than {@see KEEP_CLOSED_DAYS} days ago
	 */
	public static function collectGarbage(): void
	{
		go()->getDbConnection()->delete(self::TABLE, (new \go\core\db\Query())
			->where('isOpen', 'IS', null)
			->andWhere('closedAt', '<', new DateTime('-' . self::KEEP_CLOSED_DAYS . ' days')))
			->execute();
	}
}
