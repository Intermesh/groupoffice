<?php

namespace go\modules\community\mcp\model;

use go\core\util\DateTime;

/**
 * A short-lived token to download one blob for an MCP key
 *
 * An AI assistant that can run commands, like Codex or Claude Code, downloads the original file with curl, like an
 * attachment of an e-mail. The file doesn't pass through the model. The URL works once, for a few minutes, and only
 * the hash of the token is stored.
 */
class DownloadToken extends OneTimeToken
{
	protected static function table(): string
	{
		return 'mcp_download_token';
	}

	/**
	 * Create a token for one download
	 *
	 * @param McpKey $key The key that downloads, as its user
	 * @param string $blobId The blob to download
	 * @param string $name File name of the download
	 * @param string $type Media type of the download
	 * @return array{token: string, expiresAt: DateTime}
	 */
	public static function create(McpKey $key, string $blobId, string $name, string $type): array
	{
		return self::insert($key, ['blobId' => $blobId, 'name' => $name, 'type' => $type]);
	}

	/**
	 * Use a token. It can't be used again, also when the download fails.
	 *
	 * @return array{keyId: int, blobId: string, name: string, type: string}|null Null when the token is unknown, used or expired
	 */
	public static function consume(string $token): ?array
	{
		return self::use($token, 'blobId, name, type');
	}
}
