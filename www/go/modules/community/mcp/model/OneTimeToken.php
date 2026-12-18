<?php

namespace go\modules\community\mcp\model;

use DateTimeZone;
use go\core\db\Query;
use go\core\util\DateTime;

/**
 * A short-lived token in a URL that works once for an MCP key, like {@see UploadToken} and {@see DownloadToken}
 *
 * Only the hash of the token is stored. A subclass sets the table, which has the columns id, keyId, tokenHash and
 * expiresAt.
 */
abstract class OneTimeToken
{
	/**
	 * Seconds that a token may be used
	 */
	const LIFETIME = 300;

	/**
	 * The table of the tokens
	 */
	abstract protected static function table(): string;

	/**
	 * Store a new token
	 *
	 * @param McpKey $key The key that uses the token, as its user
	 * @param array<string, mixed> $values Other columns of the row
	 * @return array{token: string, expiresAt: DateTime}
	 */
	protected static function insert(McpKey $key, array $values): array
	{
		self::deleteExpired();

		$token = bin2hex(random_bytes(32));
		$expiresAt = new DateTime('+' . static::LIFETIME . ' seconds', new DateTimeZone('UTC'));

		go()->getDbConnection()->insert(static::table(), $values + [
			'keyId' => $key->id,
			'tokenHash' => self::hash($token),
			'expiresAt' => $expiresAt->format('Y-m-d H:i:s')
		])->execute();

		return ['token' => $token, 'expiresAt' => $expiresAt];
	}

	/**
	 * Use a token. It can't be used again, also when the request fails.
	 *
	 * @param string $columns Columns to return besides keyId
	 * @return array|null The row, null when the token is unknown, used or expired
	 */
	protected static function use(string $token, string $columns): ?array
	{
		if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
			return null;
		}

		$row = go()->getDbConnection()
			->select('id, keyId, ' . $columns)
			->from(static::table())
			->where('tokenHash', '=', self::hash($token))
			->andWhere('expiresAt', '>', self::now())
			->single();
		if (!$row) {
			return null;
		}

		// Only one of two requests at the same time deletes it
		$stmt = go()->getDbConnection()->delete(static::table(), ['id' => $row['id']]);
		$stmt->execute();
		if ($stmt->rowCount() !== 1) {
			return null;
		}

		unset($row['id']);
		$row['keyId'] = (int) $row['keyId'];
		return $row;
	}

	private static function deleteExpired(): void
	{
		go()->getDbConnection()->delete(static::table(), (new Query())->where('expiresAt', '<=', self::now()))->execute();
	}

	private static function now(): string
	{
		return (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s');
	}

	/**
	 * The token is a long random string, so a fast hash is enough
	 */
	private static function hash(string $token): string
	{
		return hash('sha256', $token);
	}
}
