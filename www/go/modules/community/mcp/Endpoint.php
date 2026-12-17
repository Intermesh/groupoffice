<?php

namespace go\modules\community\mcp;

use go\core\auth\TemporaryState;
use go\core\mail\Mailer;
use go\core\ErrorHandler;
use go\core\fs\Blob;
use go\core\model\Module as ModuleModel;
use go\core\model\User;
use go\modules\community\mcp\model\DownloadToken;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\model\UploadToken;
use go\modules\community\mcp\tool\CreateBlob;
use League\OAuth2\Server\ResourceServer;

/**
 * HTTP endpoint of the MCP server (Streamable HTTP transport)
 *
 * Checks the key and the user's access to the module, then hands the JSON-RPC message to {@see Server}.
 * It only answers POST with JSON. There is no event stream.
 */
class Endpoint
{
	/**
	 * Maximum number of requests per key per minute, so an AI assistant in a loop can't overload the server
	 */
	const MAX_REQUESTS_PER_MINUTE = 120;

	/**
	 * Handle a request
	 *
	 * @param string $method The HTTP method
	 * @param array<string, string> $headers HTTP headers with lower case names
	 * @param string $body The raw request body
	 * @return array{status: int, headers: array<string, string>, body: ?array}
	 */
	public function handle(string $method, array $headers, string $body): array
	{
		try {
			return $this->process($method, $headers, $body);
		} catch (\Throwable $e) {
			ErrorHandler::logException($e);
			return self::response(500, self::jsonRpcError(Server::INTERNAL_ERROR, 'Internal error. It was logged on the server.'));
		}
	}

	private function process(string $method, array $headers, string $body): array
	{
		if ($method !== 'POST') {
			// No event stream, see the Streamable HTTP transport
			return self::response(405, null, ['Allow' => 'POST']);
		}

		if (isset($headers['origin']) && !$this->isAllowedOrigin($headers['origin'])) {
			// Protection against DNS rebinding: browsers send an Origin header
			return self::response(403, self::jsonRpcError(Server::INVALID_REQUEST, 'Origin not allowed'));
		}

		$key = $this->authenticate($headers['authorization'] ?? '');
		if (!$key) {
			// Tells an AI assistant where to get a token with OAuth (RFC 9728)
			return self::response(401, self::jsonRpcError(Server::INVALID_REQUEST, 'Invalid or expired MCP key or access token'), [
				'WWW-Authenticate' => 'Bearer resource_metadata="' . OAuth::metadataUrl() . '", scope="' . OAuth::SCOPE . '"'
			]);
		}

		if (!$this->mayUseModule((int) $key->userId)) {
			return self::response(403, self::jsonRpcError(Server::INVALID_REQUEST, 'You don\'t have access to the MCP server module'));
		}

		if (!self::countRequest($key)) {
			return self::response(429, self::jsonRpcError(Server::INVALID_REQUEST, 'Too many requests. Wait a minute.'), ['Retry-After' => '60']);
		}

		go()->setAuthState(new TemporaryState((int) $key->userId));
		// Text written by others, like an e-mail the assistant reads, may not make it send data to someone. Also mail
		// that modules send when something is saved, like the comments of support tickets, isn't sent.
		Mailer::$sendingDisabled = 'AI assistants can\'t send e-mail. The user can send it in GroupOffice.';
		$key->markUsed();

		$message = json_decode($body, true);
		if (json_last_error() !== JSON_ERROR_NONE) {
			return self::response(400, self::jsonRpcError(Server::PARSE_ERROR, 'Parse error'));
		}

		$result = (new Server($key))->handle($message, $headers);
		return self::response($result['status'], $result['body']);
	}

	/**
	 * Count a request of a key
	 *
	 * @return bool False when the key made too many requests this minute
	 */
	public static function countRequest(McpKey $key): bool
	{
		$cacheKey = 'mcp-requests-' . $key->id . '-' . date('YmdHi');
		$count = (int) go()->getCache()->get($cacheKey);
		if ($count >= self::MAX_REQUESTS_PER_MINUTE) {
			return false;
		}
		go()->getCache()->set($cacheKey, $count + 1, true, 120);
		return true;
	}

	/**
	 * Find the key of the "Authorization: Bearer" header
	 *
	 * The header has an MCP key, or an OAuth access token of an AI assistant that the user approved.
	 *
	 * @return McpKey|null Null when the key or token is invalid or expired, or its user is disabled
	 */
	private function authenticate(string $authorization): ?McpKey
	{
		if (!preg_match('/^Bearer\s+(\S+)$/i', $authorization, $matches)) {
			return null;
		}

		$key = str_starts_with($matches[1], McpKey::TOKEN_PREFIX)
			? McpKey::findByToken($matches[1])
			: OAuth::keyForToken($matches[1], $this->resourceServer());
		if (!$key) {
			return null;
		}

		return self::isUserEnabled((int) $key->userId) ? $key : null;
	}

	private static function isUserEnabled(int $userId): bool
	{
		$user = User::find(['id', 'enabled'], true)->where(['id' => $userId])->single();
		return $user && $user->enabled;
	}

	/**
	 * Upload a file with a token of {@see UploadToken}, made by the create_upload_url tool
	 *
	 * The token works once. The key must still be valid and may still change something, like when the token was made.
	 *
	 * @param string $method The HTTP method
	 * @param string $token The token from the URL
	 * @param array<string, string> $headers HTTP headers with lower case names
	 * @param resource $input The file content
	 * @return array{status: int, headers: array<string, string>, body: ?array}
	 */
	public function upload(string $method, string $token, array $headers, $input): array
	{
		try {
			if ($method !== 'POST' && $method !== 'PUT') {
				return self::response(405, ['error' => 'Use POST'], ['Allow' => 'POST, PUT']);
			}
			if (isset($headers['origin']) && !$this->isAllowedOrigin($headers['origin'])) {
				return self::response(403, ['error' => 'Origin not allowed']);
			}

			$upload = UploadToken::consume($token);
			$key = $upload ? McpKey::findById($upload['keyId']) : null;
			if (!$key || $key->isExpired() || !self::mayWrite($key) || !self::isUserEnabled((int) $key->userId)) {
				return self::response(401, ['error' => 'Invalid, used or expired upload URL. Get a new one with create_upload_url.']);
			}
			if (!$this->mayUseModule((int) $key->userId)) {
				return self::response(403, ['error' => 'You don\'t have access to the MCP server module']);
			}
			if (!self::countRequest($key)) {
				return self::response(429, ['error' => 'Too many requests. Wait a minute.'], ['Retry-After' => '60']);
			}

			$tooLarge = self::response(413, ['error' => 'The file is larger than 5 MB']);
			if (isset($headers['content-length']) && (int) $headers['content-length'] > CreateBlob::MAX_SIZE) {
				return $tooLarge;
			}
			// One byte more than allowed, to know that it's too large without reading everything
			$data = stream_get_contents($input, CreateBlob::MAX_SIZE + 1);
			if ($data === false) {
				return self::response(400, ['error' => 'The file could not be read']);
			}
			if (strlen($data) > CreateBlob::MAX_SIZE) {
				return $tooLarge;
			}
			if ($data === '') {
				// PHP also drops a body larger than post_max_size
				return self::response(400, ['error' => 'The file is empty or larger than the server accepts. Send it with --data-binary @<path>.']);
			}

			go()->setAuthState(new TemporaryState((int) $key->userId));
			$key->markUsed();

			return self::response(201, CreateBlob::save($data, $upload['name'], $upload['type']));
		} catch (\Throwable $e) {
			ErrorHandler::logException($e);
			return self::response(500, ['error' => 'Internal error. It was logged on the server.']);
		}
	}

	/**
	 * Download a blob with a token of {@see DownloadToken}, made by the create_download_url tool
	 *
	 * The token works once. The key must still be valid and its user enabled, like when the token was made. A
	 * read-only key may download, like it may read the blob with get_blob.
	 *
	 * @param string $method The HTTP method
	 * @param string $token The token from the URL
	 * @param array<string, string> $headers HTTP headers with lower case names
	 * @return array{status: int, headers: array<string, string>, body: ?array, blob?: Blob, name?: string, type?: string}
	 *   With "blob" the file must be sent as the body, with "name" and "type"
	 */
	public function download(string $method, string $token, array $headers): array
	{
		try {
			if ($method !== 'GET') {
				return self::response(405, ['error' => 'Use GET'], ['Allow' => 'GET']);
			}
			if (isset($headers['origin']) && !$this->isAllowedOrigin($headers['origin'])) {
				return self::response(403, ['error' => 'Origin not allowed']);
			}

			$download = DownloadToken::consume($token);
			$key = $download ? McpKey::findById($download['keyId']) : null;
			if (!$key || $key->isExpired() || !self::isUserEnabled((int) $key->userId)) {
				return self::response(401, ['error' => 'Invalid, used or expired download URL. Get a new one with create_download_url.']);
			}
			if (!$this->mayUseModule((int) $key->userId)) {
				return self::response(403, ['error' => 'You don\'t have access to the MCP server module']);
			}
			if (!self::countRequest($key)) {
				return self::response(429, ['error' => 'Too many requests. Wait a minute.'], ['Retry-After' => '60']);
			}

			$blob = Blob::findById($download['blobId']);
			if (!$blob || !is_file($blob->path())) {
				return self::response(404, ['error' => 'File not found']);
			}

			$key->markUsed();

			return self::response(200, null) + ['blob' => $blob, 'name' => $download['name'], 'type' => $download['type']];
		} catch (\Throwable $e) {
			ErrorHandler::logException($e);
			return self::response(500, ['error' => 'Internal error. It was logged on the server.']);
		}
	}

	/**
	 * Whether a key may change something, like the write tools that come with it in {@see Server}
	 */
	private static function mayWrite(McpKey $key): bool
	{
		foreach ($key->entities as $entity) {
			if ($entity->mayWrite) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Validates OAuth access tokens. Null for the server of the installation.
	 */
	protected function resourceServer(): ?ResourceServer
	{
		return null;
	}

	/**
	 * Whether the user may use the module. An administrator decides which groups may connect AI clients.
	 */
	protected function mayUseModule(int $userId): bool
	{
		$module = ModuleModel::findByName('community', 'mcp');
		return $module && $module->getUserRights($userId)->mayRead;
	}

	/**
	 * The Origin of the GroupOffice URL. Requests from other web pages are refused.
	 */
	private function isAllowedOrigin(string $origin): bool
	{
		$url = parse_url((string) go()->getSettings()->URL);
		if (!is_array($url) || !isset($url['scheme'], $url['host'])) {
			return false;
		}
		$allowed = $url['scheme'] . '://' . $url['host'] . (isset($url['port']) ? ':' . $url['port'] : '');
		return strcasecmp(rtrim($origin, '/'), $allowed) === 0;
	}

	private static function jsonRpcError(int $code, string $message): array
	{
		return ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => $code, 'message' => $message]];
	}

	/**
	 * @return array{status: int, headers: array<string, string>, body: ?array}
	 */
	private static function response(int $status, ?array $body, array $headers = []): array
	{
		return ['status' => $status, 'headers' => $headers, 'body' => $body];
	}
}
