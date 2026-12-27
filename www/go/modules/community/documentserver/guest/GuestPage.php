<?php

namespace go\modules\community\documentserver\guest;

use Firebase\JWT\JWT;
use go\core\auth\Authenticate;
use go\core\exception\Forbidden;
use go\core\http\Request;
use go\core\http\Response;
use go\core\auth\TemporaryState;
use go\core\model\User;
use go\core\util\DateTime;
use go\core\webclient\CSP;
use go\modules\community\documentserver\model\Audit;
use go\modules\community\documentserver\model\Author;
use go\modules\community\documentserver\model\Backend;
use go\modules\community\documentserver\model\Document;
use go\modules\community\documentserver\model\DocumentInvite;
use go\modules\community\documentserver\model\EditorTheme;
use go\modules\community\documentserver\model\EditSession;
use go\modules\community\documentserver\model\FileToken;
use go\modules\community\documentserver\model\GuestSession;
use go\modules\community\documentserver\model\Settings;
use go\modules\community\documentserver\Module;
use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;

/**
 * The page where a guest without a GroupOffice account opens the file of an invite
 *
 * /api/page.php/community/documentserver/guest/{inviteId}#{token}
 *
 * The token is in the fragment of the link, so it's never sent in a request, logged or sent as referrer. The page asks
 * the guest's name, and the password when the invite has one, and posts them with the token. Then the browser gets a
 * cookie for this page only ({@see GuestSession}) and the page shows the editor with nothing else of GroupOffice.
 *
 * What the guest can do comes from the invite on the server, see {@see DocumentInvite::getEffectivePermission()}.
 */
final class GuestPage
{
	private const THROTTLE_SCOPE = 'documentserver-guest';

	/**
	 * Header that a post of the page must have. A form on another site can't send it.
	 */
	private const REQUEST_HEADER = 'x-go-guest';

	private ?DocumentInvite $invite = null;

	/**
	 * Handle a request of the page
	 */
	public function run(string $inviteId): void
	{
		// The guest isn't a user. The state gives the URLs of the pages, and it's never authenticated.
		// The guest isn't a user, so there's no session either. Code that runs as the user who sent the invite would
		// otherwise give the guest a session of that user.
		\GO\Base\Session::disableForRequest();
		go()->setAuthState(new TemporaryState());

		$response = Response::get();
		$response->setHeader('Referrer-Policy', 'no-referrer');
		$response->setHeader('X-Robots-Tag', 'noindex, nofollow');
		$response->setHeader('Cache-Control', 'no-store');
		$response->setHeader('X-Frame-Options', 'DENY');

		if (ctype_digit($inviteId) && Module::get()->isLicensed()) {
			$this->invite = DocumentInvite::findById($inviteId);
		}

		if ($this->invite) {
			$creator = User::findById($this->invite->createdBy, ['id', 'language']);
			if ($creator) {
				go()->getLanguage()->setLanguage($creator->language);
			}
		}

		if (Request::get()->getMethod() === 'POST') {
			$this->login((int) $inviteId);
			return;
		}

		$this->show();
	}

	/**
	 * The path of the page of an invite, which is the path of its cookie
	 */
	public static function path(int $inviteId): string
	{
		return parse_url(go()->getAuthState()->getPageUrl(), PHP_URL_PATH) . '/community/documentserver/guest/' . $inviteId;
	}

	/**
	 * Check the token, password and name that the page posts, and set the cookie
	 */
	private function login(int $inviteId): void
	{
		$request = Request::get();
		if ($request->getHeader(self::REQUEST_HEADER) !== '1' || !$request->isJson()) {
			$this->json(400, 'invalid');
			return;
		}

		$auth = new Authenticate();
		$throttleKey = 'invite-' . $inviteId;
		try {
			$auth->checkThrottle($throttleKey, self::THROTTLE_SCOPE);
		} catch (Forbidden $e) {
			$this->json(429, 'throttled');
			return;
		}

		$body = $request->getBody();
		$token = is_string($body['token'] ?? null) ? $body['token'] : '';
		$password = is_string($body['password'] ?? null) ? $body['password'] : '';
		$name = self::cleanName(is_string($body['name'] ?? null) ? $body['name'] : '');

		// An unknown invite and a wrong token get the same answer
		if (!$this->invite || !$this->invite->checkToken($token)) {
			$auth->registerFailure($throttleKey, self::THROTTLE_SCOPE);
			Audit::log(Audit::GUEST_FAIL, $this->invite ? (int) $this->invite->fileId : null, $this->invite ? $inviteId : null, null, ['reason' => 'token']);
			$this->json(403, 'invalid');
			return;
		}

		$fileId = (int) $this->invite->fileId;
		if ($this->invite->getEffectivePermission() === null) {
			Audit::log(Audit::GUEST_FAIL, $fileId, $inviteId, Author::guest($inviteId), ['reason' => $this->invite->getStatus()]);
			$this->json(403, 'invalid');
			return;
		}

		if ($this->invite->getHasPassword()) {
			if ($password === '') {
				$this->json(401, 'password');
				return;
			}
			if (!$this->invite->checkPassword($password)) {
				$auth->registerFailure($throttleKey, self::THROTTLE_SCOPE);
				Audit::log(Audit::GUEST_FAIL, $fileId, $inviteId, Author::guest($inviteId), ['reason' => 'password']);
				$this->json(401, 'wrongPassword');
				return;
			}
		}

		if ($name === '') {
			$this->json(400, 'name');
			return;
		}

		$auth->clearThrottle($throttleKey, self::THROTTLE_SCOPE);
		go()->getDbConnection()->update('documentserver_invite', ['guestName' => $name], ['id' => $inviteId])->execute();

		Response::get()->setCookie(GuestSession::COOKIE_NAME, GuestSession::create($this->invite), [
			'expires' => time() + GuestSession::LIFETIME,
			'path' => self::path($inviteId),
			'secure' => $request->isHttps(),
			'httponly' => true,
			'samesite' => 'Lax'
		]);

		$this->json(200, null);
	}

	/**
	 * A name the guest entered: without control characters and at most {@see DocumentInvite::MAX_GUEST_NAME_LENGTH}
	 * characters
	 */
	public static function cleanName(string $name): string
	{
		$name = preg_replace('/[\p{C}]+/u', ' ', $name) ?? '';
		return trim(mb_substr(trim(preg_replace('/\s+/u', ' ', $name) ?? ''), 0, DocumentInvite::MAX_GUEST_NAME_LENGTH));
	}

	private function json(int $status, ?string $error): void
	{
		Response::get()->setStatus($status);
		Response::get()->output($error === null ? ['success' => true] : ['success' => false, 'error' => $error]);
	}

	/**
	 * Show the editor when the guest has a valid cookie, and else the form
	 */
	private function show(): void
	{
		$cookie = $_COOKIE[GuestSession::COOKIE_NAME] ?? null;
		if (!$this->invite || !is_string($cookie) || !GuestSession::verify($cookie, $this->invite)) {
			$this->renderForm();
			return;
		}

		$permission = $this->invite->getEffectivePermission();
		try {
			// The invite gives the permission
			$file = FilesService::system()->getFile((int) $this->invite->fileId);
		} catch (\go\core\exception\NotFound) {
			$file = null;
		}
		if ($permission === null || !$file || empty(Settings::get()->documentServerSecret)) {
			$this->renderMessage(go()->t("This link doesn't work. It may have expired or been revoked.", "community", "documentserver"), 403);
			return;
		}

		if ($this->isBusy()) {
			$this->renderMessage(go()->t("The editor is busy: too many people are working on documents right now. Please try again later.", "community", "documentserver"), 503);
			return;
		}

		$session = EditSession::openForFile($file);
		$config = self::editorConfig($this->invite, $file, $permission, $session);

		$inviteId = (int) $this->invite->id;
		go()->getDbConnection()->update('documentserver_invite', ['lastAccessAt' => new DateTime()], ['id' => $inviteId])->execute();
		Audit::log(Audit::GUEST_OPEN, (int) $file->id, $inviteId, Author::guest($inviteId), ['permission' => $config['document']['permissions']['edit'] ? 'edit' : $permission]);

		$this->renderEditor($config);
	}

	/**
	 * Whether the document server has no room for another connection
	 *
	 * Only the editor sessions that GroupOffice knows are counted. When the document server can't be asked, the guest
	 * may try: the editor then shows its own message.
	 */
	private function isBusy(): bool
	{
		try {
			$limit = Backend::detect()->connections;
		} catch (\Exception $e) {
			return false;
		}

		if ($limit === null) {
			return false;
		}

		$session = EditSession::findOpen((int) $this->invite->fileId);
		if ($session && in_array(Author::guest((int) $this->invite->id), $session->getConnectedUsers(), true)) {
			return false;
		}

		return EditSession::countConnections() >= $limit;
	}

	/**
	 * The editor config of a guest. All permissions come from the invite.
	 *
	 * The download and callback URLs work as the user who created the invite, so the files module checks that user's
	 * permissions when the document server saves.
	 *
	 * @param string $permission The effective permission, see {@see DocumentInvite::getEffectivePermission()}
	 */
	public static function editorConfig(DocumentInvite $invite, FileInfo $file, string $permission, EditSession $session): array
	{
		// Someone else locked the file outside the editor
		if ($file->lock && $file->lock->id !== Module::LOCK_ID) {
			$permission = DocumentInvite::PERMISSION_VIEW;
		}

		$documentType = Document::getDocumentType($file);
		// Only text documents track changes
		if ($permission === DocumentInvite::PERMISSION_REVIEW && $documentType !== 'word') {
			$permission = DocumentInvite::PERMISSION_COMMENT;
		}

		$edit = $permission === DocumentInvite::PERMISSION_EDIT;
		$review = $edit || $permission === DocumentInvite::PERMISSION_REVIEW;
		$comment = $permission !== DocumentInvite::PERMISSION_VIEW;
		$creatorId = (int) $invite->createdBy;
		$settings = Settings::get();
		$creator = User::findById($creatorId, ['id', 'language']);

		$config = [
			"type" => "desktop",
			"documentType" => $documentType,
			"document" => [
				"title" => $file->name,
				// Bound to the invite, because the guest's browser gets this URL too
				"url" => Module::documentServerUrl(FileToken::PURPOSE_DOWNLOAD, (int) $file->id, $creatorId, $session->id, $invite),
				"fileType" => $file->extension(),
				"key" => $session->docKey,
				"permissions" => [
					"edit" => $edit,
					"review" => $review,
					"comment" => $comment,
					"editCommentAuthorOnly" => true,
					"deleteCommentAuthorOnly" => true,
					"fillForms" => $edit,
					"modifyFilter" => $edit,
					"modifyContentControl" => $edit,
					"download" => true,
					"print" => true,
					"copy" => true,
					"chat" => false,
					"protect" => false
				]
			],
			"editorConfig" => [
				"mode" => $comment ? "edit" : "view",
				"lang" => $creator ? $creator->language : 'en',
				"callbackUrl" => Module::documentServerUrl(FileToken::PURPOSE_CALLBACK, (int) $file->id, $creatorId, $session->id) . '&type=track',
				"user" => [
					"id" => Author::guest((int) $invite->id),
					"name" => $invite->guestName ?? '',
				],
				"coEditing" => [
					"mode" => $settings->customizationAutoSave ? "fast" : "strict",
					"change" => true
				],
				"customization" => [
					"autosave" => (bool) $settings->customizationAutoSave,
					"forcesave" => (bool) $settings->customizationForceSave,
					"comments" => true,
					"compactHeader" => (bool) $settings->customizationCompactHeader,
					"compactToolbar" => (bool) $settings->customizationCompactToolbar,
					"hideRightMenu" => (bool) $settings->customizationHideRightMenu,
					"review" => [
						"reviewDisplay" => $settings->customizationReviewDisplay,
						"trackChanges" => $permission === DocumentInvite::PERMISSION_REVIEW ? true : null,
					],
					"features" => [
						"spellcheck" => (bool) $settings->customizationSpellcheck,
					],
					"unit" => $settings->customizationUnit,
					"zoom" => $settings->customizationZoom,
					// Guests get only the editor: no plugins, macros, chat, help, feedback or link back to GroupOffice
					"plugins" => false,
					"macros" => false,
					"chat" => false,
					"help" => false,
					"feedback" => false,
					"about" => false,
					"uiTheme" => EditorTheme::uiTheme(null),
				]
			],
		];

		$config["editorConfig"]["customization"]["review"] = array_filter($config["editorConfig"]["customization"]["review"], fn($v) => $v !== null);

		// Signed like the editor of users. It expires with the guest's cookie, so an old page can't be opened again.
		$config["token"] = JWT::encode($config + ['exp' => time() + GuestSession::LIFETIME], $settings->jwtSecret(), 'HS256');

		return $config;
	}

	private static function e(string $text): string
	{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	}

	private static function t(string $text): string
	{
		return go()->t($text, "community", "documentserver");
	}

	private function head(string $title): string
	{
		return '<!DOCTYPE html><html lang="' . self::e(go()->getLanguage()->getIsoCode()) . '"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex, nofollow">'
			. '<title>' . self::e($title) . '</title>'
			. '<style>html,body{height:100%;margin:0}body{font-family:system-ui,Arial,sans-serif;font-size:15px;color:#222;background:#f4f4f5}'
			. '.box{max-width:420px;margin:12vh auto;padding:32px;background:#fff;border-radius:8px;box-shadow:0 1px 4px rgba(0,0,0,.15)}'
			. 'h1{font-size:20px;margin:0 0 16px}label{display:block;margin:16px 0 4px;font-weight:600}'
			. 'input{box-sizing:border-box;width:100%;padding:10px;font-size:15px;border:1px solid #bbb;border-radius:4px}'
			. 'button{margin-top:20px;padding:10px 20px;font-size:15px;border:0;border-radius:4px;background:#1565c0;color:#fff;cursor:pointer}'
			. '.hint{color:#666;font-size:13px;margin-top:4px}.error{color:#b00020;margin-top:12px}[hidden]{display:none}'
			. '#editor{height:100%}</style>';
	}

	private function renderMessage(string $message, int $status): void
	{
		Response::get()->setStatus($status);
		Response::get()->sendHeaders();
		echo $this->head(go()->getSettings()->title) . '</head><body><div class="box"><p>' . self::e($message) . '</p></div></body></html>';
	}

	private function renderForm(): void
	{
		$messages = [
			'invalid' => self::t("This link doesn't work. It may have expired or been revoked."),
			'password' => self::t("This document is protected with a password."),
			'wrongPassword' => self::t("The password is wrong."),
			'name' => self::t("Enter your name."),
			'throttled' => self::t("Too many failed attempts. Please try again later."),
			'error' => self::t("Something went wrong. Please try again.")
		];

		Response::get()->sendHeaders();
		echo $this->head(self::t("Open the document"))
			. '</head><body><div class="box"><h1>' . self::e(self::t("Open the document")) . '</h1>'
			. '<form id="form" novalidate>'
			. '<label for="name">' . self::e(self::t("Your name")) . '</label>'
			. '<input id="name" name="name" autocomplete="name" maxlength="' . DocumentInvite::MAX_GUEST_NAME_LENGTH . '" required>'
			. '<div class="hint">' . self::e(self::t("Your name is shown with your changes and comments.")) . '</div>'
			. '<div id="passwordField" hidden><label for="password">' . self::e(go()->t("Password")) . '</label>'
			. '<input id="password" name="password" type="password" autocomplete="current-password"></div>'
			. '<div id="error" class="error" role="alert"></div>'
			. '<button type="submit">' . self::e(go()->t("Open")) . '</button>'
			. '</form></div>'
			. '<script>(function(){'
			. 'var messages=' . json_encode($messages, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';'
			. 'var token=location.hash.slice(1);'
			// Remove the token from the address bar and the history
			. 'if(token){history.replaceState(null,"",location.pathname);}'
			. 'var form=document.getElementById("form"),error=document.getElementById("error");'
			. 'if(!token){error.textContent=messages.invalid;}'
			. 'form.addEventListener("submit",function(e){e.preventDefault();error.textContent="";'
			. 'fetch(location.pathname,{method:"POST",credentials:"same-origin",headers:{"Content-Type":"application/json","X-GO-Guest":"1"},'
			. 'body:JSON.stringify({token:token,name:form.name.value,password:form.password.value})})'
			. '.then(function(r){return r.json();}).then(function(r){'
			. 'if(r.success){location.replace(location.pathname);return;}'
			. 'if(r.error==="password"||r.error==="wrongPassword"){document.getElementById("passwordField").hidden=false;form.password.focus();}'
			. 'error.textContent=messages[r.error]||messages.error;'
			. '}).catch(function(){error.textContent=messages.error;});});'
			. '})();</script></body></html>';
	}

	private function renderEditor(array $config): void
	{
		$documentServerUrl = rtrim(Settings::get()->documentServerUrl, '/');
		CSP::get()->add("frame-src", $documentServerUrl)->add("script-src", $documentServerUrl);
		Response::get()->sendHeaders();

		echo $this->head($config['document']['title'])
			. EditorTheme::head(null)
			. '</head><body><div id="editor"></div>'
			. '<script src="' . self::e($documentServerUrl . '/web-apps/apps/api/documents/api.js') . '"></script>'
			. '<script>(function(){'
			. 'var config=' . json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';'
			. 'config.width="100%";config.height="100%";'
			. 'config.events={onAppReady:function(){console.log("Document editor ready");}};'
			. 'new DocsAPI.DocEditor("editor",config);'
			. '})();</script></body></html>';
	}
}
