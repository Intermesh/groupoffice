<?php

namespace go\modules\community\mcp;

use go\core;
use go\core\oauth\server\OAuthServer;

/**
 * MCP server for AI clients
 *
 * Exposes GroupOffice to AI clients like Claude and ChatGPT through the Model Context Protocol. The client acts as the
 * user that owns its MCP key and only reaches the entities that were picked for that key.
 *
 * @copyright (c) 2026, Intermesh BV https://www.intermesh.nl
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Module extends core\Module
{
	public function getAuthor(): string
	{
		return "Intermesh BV";
	}

	public function getStatus(): string
	{
		return self::STATUS_BETA;
	}

	/**
	 * Installed with every new installation
	 */
	public function autoInstall(): bool
	{
		return true;
	}

	protected function beforeInstall(core\model\Module $model): bool
	{
		// Every user may connect an AI assistant. It only reaches what the user can see and what was picked for its key.
		$model->permissions[core\model\Group::ID_INTERNAL] = (new core\model\Permission($model))
			->setRights(['mayRead' => true]);

		return parent::beforeInstall($model);
	}

	public function defineListeners()
	{
		// AI assistants that connect with OAuth, like claude.ai
		OAuthServer::on(OAuthServer::EVENT_SCOPES, OAuth::class, 'onScopes');
		OAuthServer::on(OAuthServer::EVENT_CONSENT, OAuth::class, 'onConsent');
	}

	/**
	 * Protected resource metadata (RFC 9728): /api/page.php/community/mcp/protectedResource
	 *
	 * Tells an AI assistant which OAuth server issues tokens for the MCP endpoint. The 401 of the endpoint links to it.
	 */
	public function pageProtectedResource(): void
	{
		header('Content-Type: application/json; charset=utf-8');
		header('Cache-Control: max-age=3600');
		echo json_encode(OAuth::protectedResourceMetadata(), JSON_UNESCAPED_SLASHES);
	}

	/**
	 * The MCP endpoint: /api/page.php/community/mcp/mcp
	 *
	 * Called by api/page.php, which only checks that the module is installed and enabled. The key and the module
	 * permission are checked by {@see Endpoint}.
	 */
	public function pageMcp(): void
	{
		// An MCP request authenticates with its key. It must not start a web session with a cookie.
		if (!defined('GO_NO_SESSION')) {
			define('GO_NO_SESSION', true);
		}

		$request = core\http\Request::get();
		$result = (new Endpoint())->handle($request->getMethod(), $request->getHeaders(), $request->getRawBody());

		http_response_code($result['status']);
		foreach ($result['headers'] as $name => $value) {
			header($name . ': ' . $value);
		}
		header('Cache-Control: no-store');
		if (isset($result['body'])) {
			header('Content-Type: application/json; charset=utf-8');
			echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		}
	}

	/**
	 * Upload a file with a URL of the create_upload_url tool: /api/page.php/community/mcp/upload/<token>
	 *
	 * The token in the URL authenticates, see {@see Endpoint::upload()}.
	 */
	public function pageUpload(string $token = ''): void
	{
		if (!defined('GO_NO_SESSION')) {
			define('GO_NO_SESSION', true);
		}

		$request = core\http\Request::get();
		$input = fopen('php://input', 'r');
		$result = (new Endpoint())->upload($request->getMethod(), $token, $request->getHeaders(), $input);
		fclose($input);

		http_response_code($result['status']);
		foreach ($result['headers'] as $name => $value) {
			header($name . ': ' . $value);
		}
		header('Cache-Control: no-store');
		if (isset($result['body'])) {
			header('Content-Type: application/json; charset=utf-8');
			echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
		}
	}

	/**
	 * Download a file with a URL of the create_download_url tool: /api/page.php/community/mcp/download/<token>
	 *
	 * The token in the URL authenticates, see {@see Endpoint::download()}. The file is sent as it is stored, as an
	 * attachment.
	 */
	public function pageDownload(string $token = ''): void
	{
		if (!defined('GO_NO_SESSION')) {
			define('GO_NO_SESSION', true);
		}

		$request = core\http\Request::get();
		$result = (new Endpoint())->download($request->getMethod(), $token, $request->getHeaders());

		if (isset($result['blob'])) {
			$result['blob']->getFile()->output(true, false, [
				'Content-Type' => $result['type'],
				'Content-Disposition' => core\http\Response::contentDisposition('attachment', $result['name'])
			]);
			return;
		}

		http_response_code($result['status']);
		foreach ($result['headers'] as $name => $value) {
			header($name . ': ' . $value);
		}
		header('Cache-Control: no-store');
		header('Content-Type: application/json; charset=utf-8');
		echo json_encode($result['body'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
	}

	public function getDocumentationURL(): ?string
	{
		return "https://www.group-office.com/docs/latest/using/mcp.html";
	}
}
