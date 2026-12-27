<?php
namespace go\modules\community\documentserver\model;

use GO\Base\Model\Acl as LegacyAcl;
use go\core\exception\Forbidden;
use go\core\model\Acl;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\documentserver\controller\DocumentInvite as DocumentInviteController;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use go\modules\community\documentserver\guest\GuestPage;
use PHPUnit\Framework\TestCase;

/**
 * Guests without a GroupOffice account open a file with the link of an invite
 *
 * Only users who may change a file can invite guests to it and see its invites, which contain e-mail addresses. A guest
 * can never do more than the user who invited them can do with the file at that moment. Only a hash of the link's
 * token is stored, and neither the token nor its hash is sent to the browser of the user who invites.
 */
class DocumentInviteTest extends TestCase
{
	use DocumentServerFixtureTrait;

	private static ?User $writer = null;
	private static ?User $reader = null;
	private static ?User $stranger = null;
	private static string $secret = '';
	private static bool $ignoreAcl = false;
	private static bool $disableModelCache = false;

	private $authState;

	public static function setUpBeforeClass(): void
	{
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		self::$disableModelCache = \GO::$disableModelCache;
		// Cached models keep the permission level of the user that loaded them
		\GO::$disableModelCache = true;

		$state = go()->getAuthState();
		try {
			self::setUpDocumentServer();

			self::actAs(User::ID_SUPER_ADMIN);
			self::$writer = self::createUser('dsiwriter');
			self::$reader = self::createUser('dsireader');
			self::$stranger = self::createUser('dsistranger');

			\GO::$ignoreAclPermissions = true;
			$acl = LegacyAcl::model()->findByPk(self::$ownerFolder->acl_id);
			$acl->addGroup(self::$writer->getPersonalGroup()->id, LegacyAcl::WRITE_PERMISSION);
			$acl->addGroup(self::$reader->getPersonalGroup()->id, LegacyAcl::READ_PERMISSION);
			\GO::$ignoreAclPermissions = false;

			self::grantModuleRights([self::$owner, self::$writer, self::$reader, self::$stranger]);

			$settings = Settings::get();
			self::$secret = (string) $settings->documentServerSecret;
			$settings->documentServerSecret = 'jwtSecretForTestThatIsLongEnough123';
			self::assertTrue($settings->save());
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($state);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$state = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		$settings = Settings::get();
		$settings->documentServerSecret = self::$secret;
		$settings->save();

		$ids = array_filter([self::$writer?->id, self::$reader?->id, self::$stranger?->id]);
		foreach ($ids as $id) {
			$home = \GO\Files\Model\Folder::model()->findByPath('users/' . User::findById($id, ['id', 'username'])->username);
			if ($home) {
				$home->delete(true);
			}
		}
		if ($ids) {
			User::delete(['id' => array_values($ids)]);
		}
		self::$writer = self::$reader = self::$stranger = null;

		self::tearDownDocumentServer();

		\GO::$ignoreAclPermissions = self::$ignoreAcl;
		\GO::$disableModelCache = self::$disableModelCache;
		go()->setAuthState($state);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		go()->getDbConnection()->delete('documentserver_invite', ['fileId' => self::$file->id])->execute();
		go()->getDbConnection()->delete('documentserver_audit', ['fileId' => self::$file->id])->execute();
		go()->setAuthState($this->authState);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		return $user;
	}

	/**
	 * Create an invite as a user through the model
	 */
	private function invite(User $as, array $values = [], bool $expectSaved = true): DocumentInvite
	{
		self::actAs($as->id);
		$invite = new DocumentInvite();
		$invite->setValues($values + [
			'fileId' => self::$file->id,
			// The test mail server only delivers to its own mailboxes
			'email' => 'admin@intermesh.localhost',
			'permission' => DocumentInvite::PERMISSION_EDIT
		]);
		$saved = $invite->save();
		if ($expectSaved) {
			$this->assertTrue($saved, var_export($invite->getValidationErrors(), true));
		} else {
			$this->assertFalse($saved, 'The invite was saved');
			$this->assertTrue($invite->isNew());
		}
		return $invite;
	}

	private function controller(User $as): DocumentInviteController
	{
		self::actAs($as->id);
		return new DocumentInviteController();
	}

	public function testWriterInvitesAndGetsALinkWithAToken(): void
	{
		$invite = $this->invite(self::$writer);
		$this->assertEmpty($invite->getValidationErrors(), var_export($invite->getValidationErrors(), true));

		$link = $invite->link();
		$this->assertStringContainsString('/api/page.php/community/documentserver/guest/' . $invite->id . '#', $link);
		$token = substr($link, strpos($link, '#') + 1);
		$this->assertGreaterThanOrEqual(43, strlen($token));
		$this->assertTrue($invite->checkToken($token));
		$this->assertFalse($invite->checkToken($token . 'x'));
		$this->assertFalse($invite->checkToken(''));

		// Only the hash is stored
		$stored = go()->getDbConnection()->selectSingleValue('tokenHash')->from('documentserver_invite')->where(['id' => $invite->id])->single();
		$this->assertSame(DocumentInvite::hashToken($token), $stored);
		$this->assertStringNotContainsString($token, json_encode(go()->getDbConnection()->select('*')->from('documentserver_invite')->where(['id' => $invite->id])->single()));

		$this->assertSame((string) self::$writer->id, (string) $invite->createdBy);
		$this->assertSame(DocumentInvite::STATUS_PENDING, $invite->getStatus());

		$audit = Audit::forFile((int) self::$file->id);
		$this->assertSame(Audit::INVITE_CREATE, $audit[0]['action']);
		$this->assertSame((int) self::$writer->id, (int) $audit[0]['userId']);
	}

	public function testTokenAndPasswordAreNotSentToTheBrowser(): void
	{
		$invite = $this->invite(self::$writer, ['password' => 'secret-pass']);
		$this->assertEmpty($invite->getValidationErrors());
		$token = substr($invite->link(), strpos($invite->link(), '#') + 1);

		$result = $this->controller(self::$writer)->get(['ids' => [$invite->id]])->getArray();
		$json = json_encode($result);
		$this->assertCount(1, $result['list']);
		$this->assertTrue($result['list'][0]['hasPassword']);
		$this->assertStringNotContainsString($token, $json);
		$this->assertStringNotContainsString(DocumentInvite::hashToken($token), $json);
		$this->assertArrayNotHasKey('tokenHash', $result['list'][0]);
		$this->assertArrayNotHasKey('passwordHash', $result['list'][0]);
		$this->assertArrayNotHasKey('link', $result['list'][0]);
		$this->assertStringNotContainsString('secret-pass', $json);
	}

	public function testReaderCanNotInvite(): void
	{
		foreach (DocumentInvite::PERMISSIONS as $permission) {
			$invite = $this->invite(self::$reader, ['permission' => $permission], false);
			$this->assertTrue($invite->isNew(), "A reader created an invite with permission " . $permission);
			$this->assertArrayHasKey('permission', $invite->getValidationErrors());
		}
	}

	public function testReaderCanNotInviteThroughTheApi(): void
	{
		$result = $this->controller(self::$reader)->set(['create' => ['new' => [
			'fileId' => self::$file->id,
			'email' => 'admin@intermesh.localhost',
			'permission' => DocumentInvite::PERMISSION_VIEW
		]]])->getArray();

		$this->assertArrayNotHasKey('created', array_filter($result));
		$this->assertArrayHasKey('new', $result['notCreated']);
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('documentserver_invite')->where(['fileId' => self::$file->id])->single());
	}

	public function testStrangerAndReaderDoNotSeeInvites(): void
	{
		$invite = $this->invite(self::$writer);
		$this->assertFalse($invite->isNew());

		foreach ([self::$reader, self::$stranger] as $user) {
			$controller = $this->controller($user);
			$this->assertSame([], $controller->query(['filter' => ['fileId' => self::$file->id]])->getArray()['ids'], $user->username . ' found the invite');
			$get = $controller->get(['ids' => [$invite->id]])->getArray();
			$this->assertSame([], $get['list'], $user->username . ' got the invite');
			$this->assertSame([$invite->id], $get['notFound']);
		}

		// The owner and the writer see it
		foreach ([self::$owner, self::$writer] as $user) {
			$ids = $this->controller($user)->query(['filter' => ['fileId' => self::$file->id]])->getArray()['ids'];
			$this->assertSame([$invite->id], array_map('strval', $ids));
		}
	}

	public function testStrangerCanNotRevokeOrResend(): void
	{
		$invite = $this->invite(self::$writer);

		$result = $this->controller(self::$stranger)->set(['update' => [$invite->id => ['revoked' => true]]])->getArray();
		$this->assertArrayHasKey($invite->id, $result['notUpdated']);
		$this->assertFalse(DocumentInvite::findById($invite->id)->getRevoked());

		try {
			$this->controller(self::$reader)->resend(['id' => $invite->id]);
			$this->fail('A reader sent the link again');
		} catch (Forbidden|\go\core\jmap\exception\InvalidArguments $e) {
			$this->assertInstanceOf(Forbidden::class, $e);
		}
	}

	public function testInviteCanNotBeChangedOnlyRevoked(): void
	{
		$invite = $this->invite(self::$writer, ['permission' => DocumentInvite::PERMISSION_VIEW]);
		$controller = $this->controller(self::$writer);

		$result = $controller->set(['update' => [$invite->id => ['permission' => DocumentInvite::PERMISSION_EDIT]]])->getArray();
		$this->assertArrayHasKey($invite->id, $result['notUpdated']);
		$result = $controller->set(['update' => [$invite->id => ['email' => 'other@example.com']]])->getArray();
		$this->assertArrayHasKey($invite->id, $result['notUpdated']);
		// Read only
		$controller->set(['update' => [$invite->id => ['guestName' => 'Mallory', 'lastAccessAt' => '2020-01-01T00:00:00Z']]]);

		$reloaded = DocumentInvite::findById($invite->id);
		$this->assertSame(DocumentInvite::PERMISSION_VIEW, $reloaded->permission);
		$this->assertSame('admin@intermesh.localhost', $reloaded->email);
		$this->assertNull($reloaded->guestName);
		$this->assertNull($reloaded->lastAccessAt);

		$result = $controller->set(['update' => [$invite->id => ['revoked' => true]]])->getArray();
		$this->assertArrayHasKey($invite->id, $result['updated']);
		$reloaded = DocumentInvite::findById($invite->id);
		$this->assertSame(DocumentInvite::STATUS_REVOKED, $reloaded->getStatus());
		$this->assertNull($reloaded->getEffectivePermission());
		$this->assertSame(Audit::INVITE_REVOKE, Audit::forFile((int) self::$file->id)[0]['action']);

		// Revoking can't be undone
		$controller->set(['update' => [$invite->id => ['revoked' => false]]]);
		$this->assertTrue(DocumentInvite::findById($invite->id)->getRevoked());
	}

	public function testExpiry(): void
	{
		$invite = $this->invite(self::$writer, ['expiresAt' => (new DateTime())->modify('-1 hour')], false);
		$this->assertArrayHasKey('expiresAt', $invite->getValidationErrors());

		$invite = $this->invite(self::$writer, ['expiresAt' => (new DateTime())->modify('+1 hour')]);
		$this->assertFalse($invite->isNew());
		$this->assertSame(DocumentInvite::PERMISSION_EDIT, $invite->getEffectivePermission());

		// Expire it in the database
		go()->getDbConnection()->update('documentserver_invite', ['expiresAt' => (new DateTime())->modify('-1 minute')], ['id' => $invite->id])->execute();
		$reloaded = DocumentInvite::findById($invite->id);
		$this->assertSame(DocumentInvite::STATUS_EXPIRED, $reloaded->getStatus());
		$this->assertNull($reloaded->getEffectivePermission());
		$this->assertFalse($reloaded->resend());
	}

	/**
	 * An invite that expires doesn't end the connection that the guest already has with the document server, so
	 * GroupOffice disconnects them.
	 */
	public function testGuestOfExpiredInviteIsDisconnected(): void
	{
		$valid = $this->invite(self::$writer, ['expiresAt' => (new DateTime())->modify('+1 hour')]);
		$expired = $this->invite(self::$writer, ['expiresAt' => (new DateTime())->modify('+1 hour')]);

		$session = EditSession::open((int) self::$file->id, time());
		try {
			$session->setConnectedUsers([Author::user((int) self::$writer->id), Author::guest((int) $valid->id), Author::guest((int) $expired->id), Author::guest(PHP_INT_MAX)]);
			$this->assertSame([Author::guest(PHP_INT_MAX)], DocumentInvite::unusableGuests($session), 'a guest without invite');

			go()->getDbConnection()->update('documentserver_invite', ['expiresAt' => (new DateTime())->modify('-1 minute')], ['id' => $expired->id])->execute();
			$unusable = DocumentInvite::unusableGuests($session);
			sort($unusable);
			$expected = [Author::guest((int) $expired->id), Author::guest(PHP_INT_MAX)];
			sort($expected);
			$this->assertSame($expected, $unusable);
			$this->assertContains((int) self::$file->id, EditSession::openFileIds());
		} finally {
			$session->close();
		}
	}

	public function testGuestNeverGetsMoreThanTheCreatorHasNow(): void
	{
		$invite = $this->invite(self::$writer);
		$this->assertSame(DocumentInvite::PERMISSION_EDIT, $invite->getEffectivePermission());

		$acl = LegacyAcl::model()->findByPk(self::$ownerFolder->acl_id);
		$group = self::$writer->getPersonalGroup()->id;
		\GO::$ignoreAclPermissions = true;
		try {
			// The writer can only read now
			$acl->addGroup($group, LegacyAcl::READ_PERMISSION);
			$this->assertSame(DocumentInvite::PERMISSION_VIEW, DocumentInvite::findById($invite->id)->getEffectivePermission());

			// The writer has no access anymore
			$acl->removeGroup($group);
			$this->assertNull(DocumentInvite::findById($invite->id)->getEffectivePermission());
		} finally {
			$acl->addGroup($group, LegacyAcl::WRITE_PERMISSION);
			\GO::$ignoreAclPermissions = false;
		}

		// A disabled creator invites nobody
		$this->assertSame(DocumentInvite::PERMISSION_EDIT, DocumentInvite::findById($invite->id)->getEffectivePermission());
		go()->getDbConnection()->update('core_user', ['enabled' => false], ['id' => self::$writer->id])->execute();
		try {
			$this->assertNull(DocumentInvite::findById($invite->id)->getEffectivePermission());
		} finally {
			go()->getDbConnection()->update('core_user', ['enabled' => true], ['id' => self::$writer->id])->execute();
		}
	}

	public function testPassword(): void
	{
		$invite = $this->invite(self::$writer, ['password' => 'secret-pass']);
		$reloaded = DocumentInvite::findById($invite->id);
		$this->assertTrue($reloaded->getHasPassword());
		$this->assertTrue($reloaded->checkPassword('secret-pass'));
		$this->assertFalse($reloaded->checkPassword('Secret-pass'));
		$this->assertFalse($reloaded->checkPassword(''));

		$invite = $this->invite(self::$writer);
		$this->assertFalse($invite->getHasPassword());
		$this->assertFalse($invite->checkPassword(''));
	}

	public function testResendReplacesTheTokenAndEndsGuestSessions(): void
	{
		$invite = $this->invite(self::$writer);
		$oldToken = substr($invite->link(), strpos($invite->link(), '#') + 1);
		$cookie = GuestSession::create($invite);
		$this->assertTrue(GuestSession::verify($cookie, DocumentInvite::findById($invite->id)));

		$result = $this->controller(self::$writer)->resend(['id' => $invite->id]);
		$this->assertTrue($result['success']);

		$reloaded = DocumentInvite::findById($invite->id);
		$this->assertFalse($reloaded->checkToken($oldToken));
		$this->assertFalse(GuestSession::verify($cookie, $reloaded), 'The session of the old link still works');
		$this->assertSame(Audit::INVITE_RESEND, Audit::forFile((int) self::$file->id)[0]['action']);
	}

	public function testGuestSession(): void
	{
		$invite = $this->invite(self::$writer);
		$other = $this->invite(self::$writer, ['permission' => DocumentInvite::PERMISSION_VIEW]);
		$this->assertNotSame($invite->id, $other->id);

		$cookie = GuestSession::create($invite);
		$this->assertTrue(GuestSession::verify($cookie, $invite));
		// Not for another invite
		$this->assertFalse(GuestSession::verify($cookie, $other));
		// Not changed
		[$body, $signature] = explode('.', $cookie);
		$forged = rtrim(strtr(base64_encode(json_encode(['i' => (int) $other->id, 'g' => $other->getTokenGeneration(), 'e' => time() + 3600])), '+/', '-_'), '=');
		$this->assertFalse(GuestSession::verify($forged . '.' . $signature, $other));
		$this->assertFalse(GuestSession::verify($body . '.' . strrev($signature), $invite));
		$this->assertFalse(GuestSession::verify('', $invite));
		$this->assertFalse(GuestSession::verify('a.b.c', $invite));
		// Not expired
		$this->assertFalse(GuestSession::verify(GuestSession::create($invite, time() - 1), $invite));
	}

	public function testGuestName(): void
	{
		$this->assertSame('Jane Doe', GuestPage::cleanName("  Jane \t\n Doe\u{0000}"));
		$this->assertSame('Jane Doe', GuestPage::cleanName("Jane\u{202E}Doe"));
		$this->assertSame('', GuestPage::cleanName(" \u{200B} "));
		$this->assertSame(DocumentInvite::MAX_GUEST_NAME_LENGTH, mb_strlen(GuestPage::cleanName(str_repeat('é', 300))));
	}

	public function testGuestEditorConfig(): void
	{
		$invite = $this->invite(self::$writer, ['permission' => DocumentInvite::PERMISSION_REVIEW]);
		$file = \go\modules\community\files\service\FilesService::system()->getFile((int) self::$file->id);
		$session = EditSession::openForFile($file);
		try {
			$config = GuestPage::editorConfig($invite, $file, DocumentInvite::PERMISSION_REVIEW, $session);

			$this->assertSame(Author::guest((int) $invite->id), $config['editorConfig']['user']['id']);
			$this->assertSame($session->docKey, $config['document']['key']);
			$this->assertFalse($config['document']['permissions']['edit']);
			$this->assertTrue($config['document']['permissions']['review']);
			$this->assertTrue($config['document']['permissions']['comment']);
			$this->assertTrue($config['document']['permissions']['download']);
			$this->assertTrue($config['document']['permissions']['print']);
			$this->assertTrue($config['editorConfig']['customization']['review']['trackChanges']);
			$this->assertFalse($config['editorConfig']['customization']['plugins']);
			$this->assertSame('theme-system', $config['editorConfig']['customization']['uiTheme']);
			// Never the plugin of AI assistants, which works for the user
			$this->assertArrayNotHasKey('plugins', $config['editorConfig']);
			$this->assertFalse($config['editorConfig']['customization']['macros']);
			$this->assertArrayNotHasKey('goback', $config['editorConfig']['customization']);

			// The document server works as the user who invited the guest
			$query = [];
			parse_str((string) parse_url($config['editorConfig']['callbackUrl'], PHP_URL_QUERY), $query);
			$token = FileToken::verify($query['token'], FileToken::PURPOSE_CALLBACK, (int) $file->id);
			$this->assertSame((int) self::$writer->id, $token->userId);
			$this->assertSame((int) $session->id, $token->sessionId);

			$this->assertNotEmpty($config['token']);
			$this->assertStringNotContainsString('token=' . urlencode(go()->getAuthState()?->getUserId() ?? ''), '');

			// View only
			$config = GuestPage::editorConfig($invite, $file, DocumentInvite::PERMISSION_VIEW, $session);
			$this->assertSame('view', $config['editorConfig']['mode']);
			$this->assertFalse($config['document']['permissions']['comment']);
		} finally {
			$session->close();
			go()->getDbConnection()->delete('documentserver_session', ['id' => $session->id])->execute();
		}
	}

	public function testGuestActionsAreAudited(): void
	{
		$invite = $this->invite(self::$writer);
		$guest = Author::guest((int) $invite->id);

		$count = \go\modules\community\documentserver\controller\CallbackController::auditGuestActions((int) self::$file->id, ['actions' => [
			['type' => 1, 'userid' => $guest],
			['type' => 1, 'userid' => (string) self::$writer->id],
			['type' => 0, 'userid' => $guest],
			['type' => 1, 'userid' => 'guest-x'],
			'nonsense'
		]]);
		$this->assertSame(2, $count);

		$actions = array_column(Audit::forFile((int) self::$file->id), 'action');
		$this->assertSame([Audit::GUEST_DISCONNECT, Audit::GUEST_CONNECT, Audit::INVITE_CREATE], $actions);
		$this->assertNotNull(DocumentInvite::findById($invite->id)->lastAccessAt);
		$this->assertSame(DocumentInvite::STATUS_ACTIVE, DocumentInvite::findById($invite->id)->getStatus());
	}

	public function testNoInviteWhenTheMailCanNotBeSent(): void
	{
		\go\core\mail\Mailer::$sendingDisabled = 'No e-mail now';
		try {
			$invite = $this->invite(self::$writer, [], false);
			$this->assertArrayHasKey('email', $invite->getValidationErrors());
		} finally {
			\go\core\mail\Mailer::$sendingDisabled = null;
		}
		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('documentserver_invite')->where(['fileId' => self::$file->id])->single());
	}

	/**
	 * The page of a guest contains the download URL of the document server, so the guest can call it. It must stop
	 * working when the guest may not open the file anymore.
	 */
	public function testDownloadTokenOfGuestStopsWorking(): void
	{
		$fileId = (int) self::$file->id;
		$download = fn(DocumentInvite $invite) => FileToken::create(FileToken::PURPOSE_DOWNLOAD, $fileId, (int) $invite->createdBy, null, $invite);
		$works = fn(string $token) => \go\modules\community\documentserver\Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, $fileId, $token) !== null;

		// Revoked
		$invite = $this->invite(self::$writer);
		$token = $download($invite);
		$callback = FileToken::create(FileToken::PURPOSE_CALLBACK, $fileId, (int) $invite->createdBy, null, $invite);
		$this->assertTrue($works($token));
		$this->assertArrayHasKey($invite->id, $this->controller(self::$writer)->set(['update' => [$invite->id => ['revoked' => true]]])->getArray()['updated']);
		$this->assertFalse($works($token), 'The download token works after the invite was revoked');
		// The callback of the document server still saves the changes of the others
		$this->assertNotNull(\go\modules\community\documentserver\Module::authenticateDocumentServer(FileToken::PURPOSE_CALLBACK, $fileId, $callback));

		// Sent again
		$invite = $this->invite(self::$writer);
		$token = $download($invite);
		$this->assertTrue($this->controller(self::$writer)->resend(['id' => $invite->id])['success']);
		$this->assertFalse($works($token), 'The download token of the old link works');
		$this->assertTrue($works($download(DocumentInvite::findById($invite->id))));

		// Expired
		go()->getDbConnection()->update('documentserver_invite', ['expiresAt' => (new DateTime())->modify('-1 minute')], ['id' => $invite->id])->execute();
		$this->assertFalse($works($download(DocumentInvite::findById($invite->id))));

		// Deleted
		$invite = $this->invite(self::$writer);
		$token = $download($invite);
		go()->getDbConnection()->delete('documentserver_invite', ['id' => $invite->id])->execute();
		$this->assertFalse($works($token));
	}

	public function testAuthorInviteId(): void
	{
		$this->assertSame(12, Author::inviteId('guest-12'));
		$this->assertNull(Author::inviteId('12'));
		$this->assertNull(Author::inviteId('agent-1-2'));
		$this->assertNull(Author::inviteId('guest-0'));
	}
}
