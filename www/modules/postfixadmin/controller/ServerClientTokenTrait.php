<?php

namespace GO\Postfixadmin\Controller;

use GO\Base\Exception\AccessDenied;

/**
 * For actions that the server client module calls from another server.
 *
 * These are guest actions, so nothing else is checked for them: not the login, not the security token against
 * cross site requests and not the permissions for the module.
 */
trait ServerClientTokenTrait
{
	/**
	 * Require the "serverclient_token" of config.php in the request and run the rest of the request as administrator.
	 *
	 * The token is required from everybody. A user who is logged in doesn't get in without it.
	 *
	 * @param array $params The request parameters
	 * @throws AccessDenied
	 */
	protected function requireServerClientToken(array $params): void
	{
		$expected = \GO::config()->serverclient_token;
		$given = $params['serverclient_token'] ?? null;

		if (!is_string($expected) || $expected === '' || !is_string($given) || !hash_equals($expected, $given)) {
			throw new AccessDenied();
		}

		\GO::session()->runAsRoot();
	}

	/**
	 * For a guest action that is also used by the screens of this module.
	 *
	 * A request with the "serverclient_token" must have the right one. Without it a user must be logged in, and what the
	 * framework skips for guest actions is checked here: the security token against cross site requests and the
	 * permission for the module.
	 *
	 * @param array $params The request parameters
	 * @throws AccessDenied
	 */
	protected function requireServerClientTokenOrModuleUser(array $params): void
	{
		if (!\GO::user() || isset($params['serverclient_token'])) {
			$this->requireServerClientToken($params);
			return;
		}

		$this->checkSecurityToken();

		$module = $this->getModule();
		if (!$module || !$module->permissionLevel) {
			throw new AccessDenied();
		}
	}
}
