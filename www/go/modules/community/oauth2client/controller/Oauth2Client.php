<?php

namespace go\modules\community\oauth2client\controller;


use go\core\auth\Authenticate;
use go\core\auth\ExternalUserLink;
use go\core\ErrorHandler;
use go\core\exception\Forbidden;
use go\core\http\Exception;
use go\core\jmap\EntityController;
use go\core\model\Acl;
use go\core\webclient\Extjs3;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\oauth2client\model;
use go\modules\community\oauth2client\provider\Azure;
use League\OAuth2\Client\Provider\AbstractProvider;
use League\OAuth2\Client\Token\AccessTokenInterface;

use TheNetworg\OAuth2\Client\Token\AccessToken;

/**
 * @extends EntityController<\go\modules\community\oauth2client\model\Oauth2Client>
 */
final class Oauth2Client extends EntityController
{

	/**
	 * Set by gauth.php. The OpenID login and its callback are used before the user is logged in.
	 */
	public static bool $isPageRequest = false;

	protected function authenticate()
	{
		if (self::$isPageRequest) {
			return;
		}

		// Users without access to the module need to read the clients to choose one for their e-mail account. Only
		// administrators can change them.
		if (!go()->getAuthState()->isAuthenticated()) {
			throw new Exception(401, "Unauthorized");
		}
		$this->rights = $this->getClassRights();
	}

	/**
	 * The class name of the entity this controller is for
	 *
	 * @return string
	 */
	protected function entityClass(): string
	{
		return model\Oauth2Client::class;
	}

	public function query(array $params)
	{
		return $this->defaultQuery($params);
	}

	public function get(array $params)
	{
		return $this->defaultGet($params);
	}

	public function set(array $params)
	{
		return $this->defaultSet($params);
	}

	public function changes(array $params)
	{
		return $this->defaultChanges($params);
	}

	/**
	 * Callback function for use by Google's OAuth2 server
	 *
	 * Recieve token, add refreshtoken and expiry date to current OAuth2 account record
	 *
	 * @noapi Browser redirect from the OAuth2 provider via gauth.php
	 * @throws Exception
	 * @throws \League\OAuth2\Client\Provider\Exception\IdentityProviderException
	 */
	public function callback()
	{
		if (!empty($_GET['error'])) {
			throw new Exception(500, 'Got error: ' . htmlspecialchars($_GET['error'], ENT_QUOTES));
		}
		if (!isset($_SESSION['oauth2state'])) {
			throw new Exception(500, 'A session variable is missing. Please retry with a new session.');
		}

		if (empty($_GET['state']) || !is_string($_GET['state']) || !is_string($_SESSION['oauth2state']) || !hash_equals($_SESSION['oauth2state'], $_GET['state'])) {

			// State is invalid, possible CSRF attack in progress
			unset($_SESSION['oauth2state']);
			unset($_SESSION['accountId']);
			\GO::session()->closeWriting();
			throw new Exception(500, 'Invalid state');
		}

		// The state can only be used once
		unset($_SESSION['oauth2state']);

		if(!empty($_SESSION['accountId'])) {
			$this->callbackEmailAccount();
		} else {
			$this->callbackOpenId();
		}
	}


	private function callbackOpenId() {
		$client = model\Oauth2Client::findById($_SESSION['oauth2clientId']);

		/**
		 * @var Azure $provider;
		 */
		$provider = $client->getProvider(['openid', 'profile', 'email']);

		$token = $provider->getAccessToken('authorization_code', [
			'code' => $_GET['code']
		]);

		$userinfoEndPoint = $provider->getResourceOwnerDetailsUrl($token);
		/*
		 * eg.
 * {
"sub": "OLu859SGc2Sr9ZsqbkG-QbeLgJlb41KcdiPoLYNpSFA",
"name": "Mikah Ollenburg", // all names require the “profile” scope.
"family_name": " Ollenburg",
"given_name": "Mikah",
"picture": "https://graph.microsoft.com/v1.0/me/photo/$value",
"email": "mikoll@contoso.com" // requires the “email” scope.
}
 */
		$request  = $provider->getAuthenticatedRequest("GET", $userinfoEndPoint, $token);
		$response = $provider->getParsedResponse($request);

		$this->createUser($response, $token, $client);
	}

	private function createUser(array $response, AccessTokenInterface $token, model\Oauth2Client $client) {
		// Found by the subject at the provider. The e-mail address is only used to link a user the first time.
		$user = (new ExternalUserLink('oauth2client_openid_user', $client->id))->findOrCreateUser($response);

		$auth = new Authenticate();
		$auth->setAuthenticated($user);

		$default = model\DefaultClient::findById($client->defaultClientId);


		if(empty($default->imapHost)) {
			header("Location: " . go()->getSettings()->URL);
			exit();
		}

		//old framework code here
		$account = \GO\Email\Model\Account::model()->findSingleByAttributes(array(
			'host' => $default->imapHost,
			'username' => $response['email'],
			'user_id' => $user->id
		));

		if(!$account) {
			/** @noinspection DuplicatedCode */
			$account = new \GO\Email\Model\Account();
			$account->user_id = $user->id;
			$account->host = $default->imapHost;
			$account->port = $default->imapPort;
			$account->username = $response['email'];
			$account->password = "***";
			$account->imap_encryption = $default->imapEncryption;

			$account->smtp_username = $response['email'];
			$account->smtp_password = "";
			$account->smtp_host = $default->smtpHost;
			$account->smtp_port = $default->smtpPort;
			$account->smtp_encryption = $default->smtpEncryption;

			if($default->name == "Azure") {
				// Disable sent folder for Azure as it automatically saves sent items.
				$account->save_sent = false;
			}

			//$account->mbroot = ??

			$wasNew = $account->getIsNew();
			$account->checkImapConnectionOnSave = false;

			if(!$account->save(true)){
				throw new Exception("Could not save e-mail account: ".implode("\n", $account->getValidationErrors()));
			}

			if($wasNew) {
				$account->addAlias($user->email, $user->displayName);
			}
		}

		$acct = EmailAccount::findById($account->id);
		if(empty($acct->oauth2_account)) {
			$acct->oauth2_account = new model\Oauth2Account($acct);
			$acct->oauth2_account->oauth2ClientId = $client->id;
		}
		$acct->oauth2_account->token = $token->getToken();
		$acct->oauth2_account->expires = $token->getExpires();

		if ($refreshToken = $token->getRefreshToken()) {
			$acct->oauth2_account->refreshToken = $refreshToken;
		}

		if(!$acct->save()) {
			throw new Exception(500, "Unable to save token");
		}

		// The user was logged in by this request, but the auth state doesn't know that yet. So don't use auth() that
		// checks the permissions. The user owns this account.
		$this->redirectToProvider($acct);
//		header("Location: " . go()->getSettings()->URL);

	}


	private function callbackEmailAccount() {
		$accountId = $_SESSION['accountId'];

		$acct = EmailAccount::findById($accountId);
		if(!$acct || !$acct->hasPermissionLevel(Acl::LEVEL_WRITE)) {
			throw new Forbidden();
		}

		$provider = $this->getProvider($accountId);

		// Try to get an access token (using the authorization code grant)
		$token = $provider->getAccessToken('authorization_code', [
			'code' => $_GET['code']
		]);

		try {
			$acct = EmailAccount::findById($accountId);

			$acct->oauth2_account->token = $token->getToken();
			$acct->oauth2_account->expires = $token->getExpires();

			if ($refreshToken = $token->getRefreshToken()) {
				$acct->oauth2_account->refreshToken = $refreshToken;
			}

			if(!$acct->save()) {
				throw new Exception(500, "Unable to save token");
			}

			$account = \GO\Email\Model\Account::model()->findByPk($accountId);


			// Don't overwrite: shared-mailbox tokens may belong to a different user.
			if(empty($account->username) && method_exists($token, "getIdTokenClaims") && !empty($token->getIdTokenClaims()['email'])) {
				$account->username = $token->getIdTokenClaims()['email'];
				$account->save();
			}

			if(method_exists($token, "getIdTokenClaims") && !empty($token->getIdTokenClaims()['email']) && $account->smtp_username != $token->getIdTokenClaims()['email']) {
				$account->smtp_username = $token->getIdTokenClaims()['email'];
				$account->save();
			} else if(empty($account->smtp_username)) {
				$account->smtp_username = $account->username;
				$account->save();
			}

			$account->createDefaultFolders();
			//$ownerDetails = $provider->getResourceOwner($token);
		} catch (\Exception $e) {
			// Failed to get user details
			exit('Something went wrong: ' . $e->getMessage());

			ErrorHandler::logException($e);
		}
		unset($_SESSION['oauth2state']);
		unset($_SESSION['accountId']);

		if(isset($_SESSION['oauth2clientId'])) {
			//we did openid and email auth afterward
			unset($_SESSION['oauth2clientId']);
			header("Location: " . go()->getSettings()->URL);
		}else {

			$str = '<div class="card"><h3>' . go()->t('Hello', 'community', 'oauth2client') . '</h3>' .
				'<p>' . go()->t('OAuth2 authentication was successful.', 'community', 'oauth2client') . '</p>' .
				'<p><a href="javascript:window.close()">' . go()->t("Click here", 'community', 'oauth2client') . '</a>&nbsp;' .
				go()->t("to close this window.", 'community', 'oauth2client') . '</p></div>';

			$webClient = Extjs3::get();
			$webClient->renderPage($str, go()->t('Success'));
		}
	}


	/**
	 * Authenticate using google Oauth settings for current account ID
	 *
	 * @noapi Browser redirect to the OAuth2 provider via gauth.php
	 * @param int $accountId
	 * @throws Exception
	 */
	public function auth(int $accountId)
	{
		$acct = EmailAccount::findById($accountId);
		if(!$acct || !$acct->hasPermissionLevel(Acl::LEVEL_WRITE)) {
			throw new Forbidden();
		}

		$this->redirectToProvider($acct);
	}

	/**
	 * Redirect to the OAuth2 provider to authorize the account. The callback stores the token in this account.
	 *
	 * @param EmailAccount $acct
	 * @throws Exception
	 */
	private function redirectToProvider(EmailAccount $acct): void
	{
		// Only set after the permission check because the callback saves the token in this account
		$_SESSION['accountId'] = $acct->id;

		$provider = false;
		if ($acctSettings = $acct->oauth2_account) {
			$client = model\Oauth2Client::findById($acctSettings->oauth2ClientId);

			$provider = $client->getProvider();
		}

		if (!$provider) {
			throw new Exception(412, 'No OAuth2 client settings found for current email account.');
		}

		if (!empty($_GET['error'])) {
			throw new Exception(500, 'Got error: ' . htmlspecialchars($_GET['error'], ENT_QUOTES));
		}

		$authOpts = [
			"login_hint" => $acct->getUsername()
		];

		if(!empty($_GET['prompt'])) {
			$authOpts['prompt'] = $_GET['prompt'];
		}

		// If we don't have an authorization code then get one
		$authUrl = $provider->getAuthorizationUrl($authOpts);

		$_SESSION['oauth2state'] = $provider->getState();


		\GO::session()->closeWriting();
		$r = \go\core\http\Response::get();
		$r->setHeader('Location', $authUrl);
		$r->sendHeaders();
		exit(0);
	}


	/**
	 * Find provider for current account ID.
	 *
	 * @param int $accountId
	 * @return ?AbstractProvider
	 * @throws \go\core\exception\NotFound
	 */
	private function getProvider(int $accountId): ?AbstractProvider
	{
		$acct = EmailAccount::findById($accountId);
		if ($acctSettings = $acct->oauth2_account) {
			$client = model\Oauth2Client::findById($acctSettings->oauth2ClientId);

			return $client->getProvider();
		}
		return null;
	}

	/**
	 * Log in with OpenID Connect by redirecting the browser to the OAuth2 provider
	 *
	 * http://localhost/go/modules/commmunity/oauth2client/gauth.php/openid
	 *
	 *
	 * sadshs-Ssd3-sd&
	 *
	 * @apiPermission Module access: starts the OpenID Connect login of the caller's own session. The redirect contains the public client ID but no secret.
	 * @noapi Browser redirect to the OAuth2 provider via gauth.php
	 * @return void
	 * @throws \go\core\exception\NotFound
	 */
	public function openId($clientId) {

		$_SESSION['oauth2clientId'] = $clientId;

		$client = model\Oauth2Client::findById($_SESSION['oauth2clientId']);

		// MS needs two tokens :( one for login and one for accessing mail:
		// https://stackoverflow.com/questions/61597263/office-365-xoauth2-for-imap-and-smtp-authentication-fails/61678485#61678485
		// Google can do it in one.
		$provider = $client->getProvider(['openid', 'profile', 'email']);
		$url = $provider->getAuthorizationUrl([
			"scope" => ['openid', 'profile', 'email'],
		]);

		//$url .= '&login_hint=MSchering@txg8h.onmicrosoft.com';

		$_SESSION['oauth2state'] = $provider->getState();

		$r = \go\core\http\Response::get();
		$r->setHeader('Location', $url);
		$r->sendHeaders();
		exit(0);
	}

}
