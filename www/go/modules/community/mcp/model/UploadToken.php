<?php

namespace go\modules\community\mcp\model;

use go\core\util\DateTime;

/**
 * A short-lived token to upload one file for an MCP key
 *
 * An AI assistant that can read local files, like Claude Code, uploads a file with curl to the URL of the token. The
 * file doesn't pass through the model as base64. The URL works once, for a few minutes, and only the hash of the
 * token is stored.
 */
class UploadToken extends OneTimeToken
{
	protected static function table(): string
	{
		return 'mcp_upload_token';
	}

	/**
	 * Create a token for one upload
	 *
	 * @param McpKey $key The key that uploads, as its user
	 * @param string $name File name of the blob
	 * @param string $type Media type of the blob
	 * @return array{token: string, expiresAt: DateTime}
	 */
	public static function create(McpKey $key, string $name, string $type): array
	{
		return self::insert($key, ['name' => $name, 'type' => $type]);
	}

	/**
	 * Use a token. It can't be used again, also when the upload fails.
	 *
	 * @return array{keyId: int, name: string, type: string}|null Null when the token is unknown, used or expired
	 */
	public static function consume(string $token): ?array
	{
		return self::use($token, 'name, type');
	}
}
