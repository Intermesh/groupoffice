<?php

namespace go\modules\community\mcp;

use go\core\model\Module as ModuleModel;
use go\core\model\OauthClient;
use go\core\oauth\server\IdTokenResponse;
use go\core\oauth\server\OAuthServer;
use go\core\util\ArrayObject;
use go\core\util\DateTime;
use go\modules\community\mcp\model\McpKey;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;
use League\OAuth2\Server\ResourceServer;

/**
 * AI assistants that connect with OAuth, like claude.ai
 *
 * The MCP module offers the "mcp" scope to the OAuth server of GroupOffice. When the user approves an assistant, the
 * items they picked are stored in an {@see McpKey} of the assistant's OAuth client. The assistant then uses OAuth
 * access tokens instead of a key token.
 *
 * Tokens with the "mcp" scope are only issued for {@see resource()}: the OAuth server refuses a request for another
 * resource (RFC 8707), and no other endpoint accepts them. So the scope binds the token to this server.
 */
class OAuth
{
	const SCOPE = 'mcp';

	/**
	 * Path of the pages before the module moved from business to community in 26.1. Assistants that were connected
	 * before keep using these URLs, see {@see \go\core\Module::findClassForRequest()}.
	 */
	const LEGACY_PATH = 'business/mcp';

	/**
	 * A key of an OAuth client is valid this long. The user can delete it to disconnect the assistant.
	 */
	const GRANT_LIFETIME = '+1 year';

	/**
	 * The URL of the MCP endpoint. It identifies the server in OAuth (RFC 8707 resource, RFC 9728 metadata).
	 */
	public static function resource(): string
	{
		return self::pageUrl('mcp');
	}

	/**
	 * URL of the protected resource metadata (RFC 9728)
	 */
	public static function metadataUrl(): string
	{
		return self::pageUrl('protectedResource');
	}

	/**
	 * URL of a page of this module, from the configured URL of GroupOffice so it's the same for every request
	 *
	 * A request to an old URL gets old URLs too, so the resource of the metadata matches the URL the assistant uses
	 * (RFC 9728).
	 */
	public static function pageUrl(string $page): string
	{
		return self::pageUrlOf(self::isLegacyRequest() ? self::LEGACY_PATH : 'community/mcp', $page);
	}

	private static function pageUrlOf(string $path, string $page): string
	{
		return rtrim((string) go()->getSettings()->URL, '/') . '/api/page.php/' . $path . '/' . $page;
	}

	/**
	 * Whether the current request came in through an old URL of {@see LEGACY_PATH}
	 */
	private static function isLegacyRequest(): bool
	{
		return str_starts_with((string) ($_SERVER['PATH_INFO'] ?? ''), '/' . self::LEGACY_PATH . '/');
	}

	/**
	 * The protected resource metadata (RFC 9728)
	 */
	public static function protectedResourceMetadata(): array
	{
		return [
			'resource' => self::resource(),
			'authorization_servers' => [IdTokenResponse::issuer()],
			'scopes_supported' => [self::SCOPE],
			'bearer_methods_supported' => ['header'],
			'resource_name' => 'GroupOffice'
		];
	}

	/**
	 * Listener of {@see OAuthServer::EVENT_SCOPES}: offers the "mcp" scope
	 */
	public static function onScopes(ArrayObject $scopes): void
	{
		self::addScope($scopes);
	}

	/**
	 * Add the "mcp" scope
	 */
	public static function addScope(ArrayObject $scopes): void
	{
		$scopes[self::SCOPE] = [
			'description' => go()->t("Read the items you select below, as you", "community", "mcp"),
			'resource' => self::pageUrlOf('community/mcp', 'mcp'),
			// Assistants that were connected before the module moved ask for tokens of the old URL
			'resourceAliases' => [self::pageUrlOf(self::LEGACY_PATH, 'mcp')]
		];
	}

	/**
	 * Listener of {@see OAuthServer::EVENT_CONSENT}: stores the items the user picked for the assistant
	 *
	 * @throws OAuthServerException When the user may not use the MCP server
	 */
	public static function onConsent(AuthorizationRequestInterface $authRequest, int $userId, array $data): void
	{
		$requested = array_map(fn($s) => $s->getIdentifier(), $authRequest->getScopes());
		if (!in_array(self::SCOPE, $requested, true)) {
			return;
		}

		$module = ModuleModel::findByName('community', 'mcp');
		if (!$module || !$module->getUserRights($userId)->mayRead) {
			throw OAuthServerException::accessDenied(go()->t("You don't have access to the MCP server module", "community", "mcp"));
		}

		$client = $authRequest->getClient();
		if (!$client instanceof OauthClient) {
			throw OAuthServerException::accessDenied();
		}

		$entities = $data[self::SCOPE]['entities'] ?? [];
		self::grant($client, $userId, is_array($entities) ? $entities : []);
	}

	/**
	 * Create or update the key of an OAuth client for a user
	 *
	 * @param array $entities The entity types the assistant may use: [{entityTypeId, entityId?, mayWrite}], or entity
	 *   type IDs for read access. "entityId" is a single item of a tool provider, like an e-mail account.
	 * @throws OAuthServerException When the key can't be saved, for example when an entity type can't be picked
	 */
	public static function grant(OauthClient $client, int $userId, array $entities): McpKey
	{
		$key = McpKey::find()->where(['userId' => $userId, 'oauthClientId' => $client->id])->single() ?: new McpKey();
		$key->userId = (string) $userId;
		$key->oauthClientId = (string) $client->id;
		$key->name = $client->getName();
		$key->expiresAt = new DateTime(self::GRANT_LIFETIME);
		$list = [];
		foreach ($entities as $entity) {
			$id = is_array($entity) ? ($entity['entityTypeId'] ?? null) : $entity;
			$entityId = is_array($entity) && isset($entity['entityId']) && is_scalar($entity['entityId']) ? (string) $entity['entityId'] : null;
			if (!is_scalar($id)) {
				continue;
			}
			$listKey = $id . '/' . $entityId;
			if (!isset($list[$listKey])) {
				$list[$listKey] = ['entityTypeId' => (string) $id, 'entityId' => $entityId, 'mayWrite' => is_array($entity) && !empty($entity['mayWrite'])];
			}
		}
		$key->setValues(['entities' => array_values($list)]);
		if (!$key->save()) {
			throw OAuthServerException::accessDenied($key->getValidationErrorsAsString());
		}
		return $key;
	}

	/**
	 * The key of an OAuth access token
	 *
	 * @param string $token The access token
	 * @param ResourceServer|null $server Validates the token. The server of the installation when null.
	 * @return McpKey|null Null when the token is invalid, expired, revoked, has no "mcp" scope, or the user didn't
	 *   approve the assistant
	 */
	public static function keyForToken(string $token, ?ResourceServer $server = null): ?McpKey
	{
		try {
			$request = ($server ?? OAuthServer::resourceServer())->validateAuthenticatedRequest(
				(new ServerRequest('POST', self::resource()))->withHeader('Authorization', 'Bearer ' . $token)
			);
		} catch (\Exception $e) {
			return null;
		}

		if (!in_array(self::SCOPE, (array) $request->getAttribute('oauth_scopes'), true)) {
			return null;
		}

		$client = OauthClient::find()->where('identifier', '=', (string) $request->getAttribute('oauth_client_id'))->single();
		if (!$client) {
			return null;
		}

		$key = McpKey::find()->where(['userId' => (int) $request->getAttribute('oauth_user_id'), 'oauthClientId' => $client->id])->single();
		if (!$key || $key->isExpired()) {
			return null;
		}
		return $key;
	}
}
