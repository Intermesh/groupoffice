<?php

namespace go\modules\community\documentserver\model;

use go\core\util\DateTime;

/**
 * Who made the changes in a version of a file that the document server saved
 *
 * The files module stores one user per version. A version that the document server saves can contain changes of
 * several people, and of guests and AI agents that aren't GroupOffice users. Their names come from the "history" of
 * the callback.
 *
 * A version is identified by the file and the modification time of its content: the current file has the
 * modification time of the file on disk, and when it's replaced the files module keeps the old content as a version
 * with the same time ({@see \GO\Files\Model\Version::beforeSave()}).
 */
final class VersionAuthor
{
	private const TABLE = 'documentserver_version_author';

	/**
	 * Maximum length of a stored name
	 */
	public const MAX_NAME_LENGTH = 190;

	/**
	 * The authors of the changes in the "history" of a callback
	 *
	 * Only changes made after $since are used. After a forcesave the document server still sends the earlier changes
	 * of the session, which are in an earlier version.
	 *
	 * @param array $data The callback body
	 * @param DateTime|null $since When the session was last saved, see {@see EditSession::getSavedAt()}
	 * @return array<string, string> Editor user id => name
	 */
	public static function fromCallback(array $data, ?DateTime $since = null): array
	{
		$authors = [];

		$changes = $data['history']['changes'] ?? [];
		if (is_array($changes)) {
			foreach ($changes as $change) {
				$id = $change['user']['id'] ?? null;
				if (!is_string($id) || $id === '' || strlen($id) > 64) {
					continue;
				}

				if ($since && isset($change['created']) && is_string($change['created'])) {
					try {
						// The document server sends UTC, like "2026-12-04 10:15:00"
						$created = new DateTime($change['created'], new \DateTimeZone('UTC'));
						if ($created <= $since) {
							continue;
						}
					} catch (\Exception $e) {
						// Use a change with a time that can't be read
					}
				}

				$name = $change['user']['name'] ?? '';
				$authors[$id] = is_string($name) && $name !== '' ? $name : ($authors[$id] ?? '');
			}
		}

		// Without history, the document server still sends who changed the document last
		if (empty($authors) && empty($changes) && isset($data['users']) && is_array($data['users'])) {
			foreach ($data['users'] as $id) {
				if (is_string($id) && $id !== '' && strlen($id) <= 64) {
					$authors[$id] = '';
				}
			}
		}

		foreach ($authors as $id => $name) {
			if ($name === '' && Author::kind($id) === Author::KIND_USER) {
				$user = \go\core\model\User::findById(Author::userId($id), ['id', 'displayName']);
				$authors[$id] = $user ? $user->displayName : '';
			}
		}

		return $authors;
	}

	/**
	 * Store the authors of a version
	 *
	 * @param int $fileId
	 * @param int $mtime The modification time of the content on disk
	 * @param array<string, string> $authors Editor user id => name, see {@see fromCallback()}
	 */
	public static function record(int $fileId, int $mtime, array $authors): void
	{
		foreach ($authors as $id => $name) {
			go()->getDbConnection()->replace(self::TABLE, [
				'fileId' => $fileId,
				'mtime' => $mtime,
				'authorId' => (string) $id,
				'authorName' => mb_substr($name, 0, self::MAX_NAME_LENGTH)
			])->execute();
		}
	}

	/**
	 * The authors of a version
	 *
	 * @param int $fileId
	 * @param int $mtime The modification time of the content: of the file on disk, or of a {@see \GO\Files\Model\Version}
	 * @return array<string, string> Editor user id => name
	 */
	public static function find(int $fileId, int $mtime): array
	{
		$rows = go()->getDbConnection()
			->select('authorId, authorName')
			->from(self::TABLE)
			->where(['fileId' => $fileId, 'mtime' => $mtime])
			->orderBy(['authorName' => 'ASC'])
			->all();

		$authors = [];
		foreach ($rows as $row) {
			$authors[$row['authorId']] = $row['authorName'];
		}
		return $authors;
	}
}
