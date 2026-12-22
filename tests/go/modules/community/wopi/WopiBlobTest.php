<?php

namespace go\modules\community\wopi;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\fs\Blob;
use go\core\http\Exception;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\wopi\controller\Edit;
use go\modules\community\wopi\controller\Wopi;
use go\modules\community\wopi\controller\WopiBlob;
use go\modules\community\wopi\model\Service;
use go\modules\community\wopi\model\Token;
use PHPUnit\Framework\TestCase;

/**
 * A blob, like an e-mail attachment, opens read-only in a WOPI editor: its token only reads that blob, for a user who
 * may read it, and nothing can be saved or locked with it.
 *
 * The constructor of the controller authenticates with the request, so it's created without it and the token is
 * injected.
 */
class WopiBlobTest extends TestCase
{
	private static $authState;
	private static ?User $user = null;
	private static ?User $stranger = null;
	private static ?Blob $blob = null;
	private static ?Blob $otherBlob = null;
	private static ?int $serviceId = null;
	private static ?int $aclId = null;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		try {
			self::$user = self::createUser('wopiblob');
			self::$stranger = self::createUser('wopistranger');

			// Saving a Service runs WOPI discovery over HTTP, so insert the row directly
			$acl = new Acl();
			$acl->usedIn = 'wopi_service.aclId';
			$acl->ownedBy = User::ID_SUPER_ADMIN;
			$acl->addGroup(self::$user->getPersonalGroup()->id, Acl::LEVEL_READ);
			$acl->addGroup(self::$stranger->getPersonalGroup()->id, Acl::LEVEL_READ);
			self::assertTrue($acl->save());
			self::$aclId = $acl->id;
			go()->getDbConnection()->insert('wopi_service', [
				'name' => 'Test',
				'url' => 'https://wopi.example.com',
				'aclId' => $acl->id,
				'type' => uniqid('test')
			])->execute();
			self::$serviceId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
			foreach ([['docx', 'edit'], ['XLSX', 'edit'], ['xlsx', 'view'], ['', 'getinfo']] as [$ext, $name]) {
				go()->getDbConnection()->insert('wopi_action', ['serviceId' => self::$serviceId, 'app' => 'Test', 'name' => $name, 'ext' => $ext, 'url' => 'https://wopi.example.com/' . $name . '?'])->execute();
			}

			// The user made the blobs, so only the user may read them
			go()->setAuthState(new TemporaryState(self::$user->id));
			self::$blob = self::createBlob('attachment.docx');
			self::$otherBlob = self::createBlob('other.docx');
		} catch (\Throwable $e) {
			// tearDownAfterClass() isn't called when setUpBeforeClass() fails
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState(self::$authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(self::$authState);

		foreach ([self::$blob, self::$otherBlob] as $blob) {
			if ($blob) {
				go()->getDbConnection()->delete('core_blob_grant', ['blobId' => $blob->id])->execute();
				Blob::delete(['id' => $blob->id]);
			}
		}
		if (self::$serviceId) {
			go()->getDbConnection()->delete('wopi_service', ['id' => self::$serviceId])->execute();
		}
		if (self::$aclId) {
			Acl::delete(['id' => self::$aclId]);
		}
		$userIds = array_map(fn(User $u) => $u->id, array_filter([self::$user, self::$stranger]));
		if ($userIds) {
			User::delete(['id' => $userIds]);
		}
		self::$blob = self::$otherBlob = self::$user = self::$stranger = self::$serviceId = self::$aclId = null;
	}

	protected function tearDown(): void
	{
		go()->getDbConnection()->delete('wopi_token', ['serviceId' => self::$serviceId])->execute();
		go()->setAuthState(self::$authState);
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

	private static function createBlob(string $name): Blob
	{
		$blob = Blob::fromString(uniqid('Content of ' . $name . ' '));
		$blob->name = $name;
		$blob->type = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
		self::assertTrue($blob->save());
		return $blob;
	}

	/**
	 * The controller as it is after authenticate(): with the token, running as the user of the token
	 */
	private function controller(Token $token): WopiBlob
	{
		$ref = new \ReflectionClass(WopiBlob::class);
		$controller = $ref->newInstanceWithoutConstructor();
		$ref->getProperty('token')->setValue($controller, $token);
		go()->setAuthState(new TemporaryState((int) $token->userId));
		return $controller;
	}

	private function token(?User $user = null, ?Blob $blob = null): Token
	{
		return Token::getForBlob(self::$serviceId, ($user ?? self::$user)->id, ($blob ?? self::$blob)->id, 'Invoice.docx');
	}

	public function testTokenIsBoundToItsBlob(): void
	{
		$token = $this->token();

		$found = Token::findValidForBlob($token->getToken(), self::$blob->id);
		$this->assertNotNull($found);
		$this->assertSame(self::$blob->id, $found->blobId);
		$this->assertSame('Invoice.docx', $found->blobName);

		$this->assertNull(Token::findValidForBlob($token->getToken(), self::$otherBlob->id));
		$this->assertNull(Token::findValidForBlob('', self::$blob->id));
		$this->assertNull(Token::findValidForBlob('nonsense', self::$blob->id));

		// The same token again, until it's half way its lifetime
		$this->assertSame($token->getToken(), $this->token()->getToken());
	}

	/**
	 * The routes of a file save and lock, so a token of a blob must not pass there, also not for file 0
	 */
	public function testBlobTokenIsRefusedForAFile(): void
	{
		$token = $this->token();

		$this->assertNull(Token::findValid($token->getToken(), 0));
		$this->assertNull(Token::findValid($token->getToken(), 1));
	}

	public function testFileTokenIsRefusedForABlob(): void
	{
		// Without a file: only the token matters here
		go()->getDbConnection()->insert('wopi_token', [
			'serviceId' => self::$serviceId,
			'userId' => self::$user->id,
			'fileId' => null,
			'token' => 'filetoken',
			'expiresAt' => new \DateTime('+1 day', new \DateTimeZone('UTC'))
		])->execute();

		$this->assertNull(Token::findValidForBlob('filetoken', self::$blob->id));
	}

	public function testExpiredBlobTokenIsRefused(): void
	{
		$token = $this->token();
		go()->getDbConnection()->update('wopi_token', ['expiresAt' => new \DateTime('-1 minute', new \DateTimeZone('UTC'))], ['token' => $token->getToken()])->execute();

		$this->assertNull(Token::findValidForBlob($token->getToken(), self::$blob->id));
	}

	public function testCheckFileInfoIsReadOnly(): void
	{
		$info = $this->controller($this->token())->checkFileInfo(self::$blob->id);

		$this->assertSame('Invoice.docx', $info['BaseFileName']);
		$this->assertFalse($info['UserCanWrite']);
		$this->assertTrue($info['ReadOnly']);
		$this->assertTrue($info['UserCanNotWriteRelative']);
		$this->assertFalse($info['UserCanRename']);
		$this->assertFalse($info['SupportsLocks']);
		$this->assertFalse($info['SupportsUpdate']);
		$this->assertFalse($info['SupportsDeleteFile']);
		$this->assertSame(self::$blob->size, $info['Size']);
	}

	public function testTokenCannotReadAnotherBlob(): void
	{
		$controller = $this->controller($this->token());

		foreach (['checkFileInfo', 'getFile'] as $method) {
			try {
				$controller->$method(self::$otherBlob->id);
				$this->fail($method . ' read another blob than the one of the token');
			} catch (Forbidden $e) {
				$this->assertInstanceOf(Forbidden::class, $e);
			}
		}
	}

	/**
	 * A token alone isn't enough: the user of the token must still be able to read the blob
	 */
	public function testBlobTheUserMayNotReadIsNotFound(): void
	{
		$controller = $this->controller($this->token(self::$stranger));

		foreach (['checkFileInfo', 'getFile'] as $method) {
			try {
				$controller->$method(self::$blob->id);
				$this->fail($method . ' read a blob that the user of the token may not read');
			} catch (Exception $e) {
				$this->assertSame(404, $e->getCode());
			}
		}
	}

	public function testChangingAndLockingIsRefused(): void
	{
		$this->expectException(Exception::class);
		$this->expectExceptionCode(501);
		$this->controller($this->token())->refuse(self::$blob->id);
	}

	/**
	 * Every WOPI operation on a blob that isn't CheckFileInfo or GetFile goes to refuse(), and none reaches the
	 * controller for files, which saves and locks
	 */
	public function testRoutesOfABlobOnlyRead(): void
	{
		$source = file_get_contents(go()->getEnvironment()->getInstallPath() . '/go/modules/community/wopi/wopi.php');
		$blobRoutes = substr($source, strpos($source, 'A blob'));

		$this->assertSame(2, preg_match_all("/WopiBlob::class, '(?!refuse)/", $blobRoutes));
		$this->assertStringNotContainsString('Wopi::class', $blobRoutes);
		foreach (["LOCK", "GET_LOCK", "REFRESH_LOCK", "UNLOCK", "PUT_RELATIVE", "RENAME_FILE", "DELETE", "PUT_USER_INFO", "POST", "PUT"] as $method) {
			$this->assertStringContainsString('"' . $method . '"', $blobRoutes);
		}

		// The routes of a file only take a number, so "blob-…" never matches them
		$this->assertSame(0, preg_match('/files\/([0-9]+)$/', 'wopi/files/blob-' . self::$blob->id));
		$this->assertSame(0, preg_match('/files\/([0-9]+)\/contents$/', 'wopi/files/blob-' . self::$blob->id . '/contents'));
	}

	/**
	 * Launch a blob and return the page
	 */
	private function launch(Blob $blob): string
	{
		$controller = (new \ReflectionClass(Edit::class))->newInstanceWithoutConstructor();
		ob_start();
		try {
			$controller->launchBlob(self::$serviceId, $blob->id);
		} finally {
			$page = ob_get_clean();
		}
		return $page;
	}

	public function testLaunchOpensTheBlobWithATokenForIt(): void
	{
		go()->setAuthState(new TemporaryState(self::$user->id));
		$page = $this->launch(self::$blob);

		$token = Token::find()->where(['serviceId' => self::$serviceId])->single();
		$this->assertNotNull($token);
		$this->assertSame(self::$blob->id, $token->blobId);
		$this->assertNull($token->fileId);
		$this->assertSame((int) self::$user->id, (int) $token->userId);
		$this->assertSame('attachment.docx', $token->blobName);

		$this->assertStringContainsString('value="' . $token->getToken() . '"', $page);
		$this->assertStringContainsString(urlencode('/wopi/files/blob-' . self::$blob->id), $page);
	}

	public function testLaunchNeedsReadPermissionOnTheBlobAndTheService(): void
	{
		$controller = (new \ReflectionClass(Edit::class))->newInstanceWithoutConstructor();

		go()->setAuthState(new TemporaryState(self::$stranger->id));
		try {
			$this->launch(self::$blob);
			$this->fail('A user who may not read the blob opened it');
		} catch (Exception $e) {
			$this->assertSame(404, $e->getCode());
		}

		// The user may read the blob, but not a service that isn't shared with them
		$acl = new Acl();
		$acl->usedIn = 'wopi_service.aclId';
		$acl->ownedBy = User::ID_SUPER_ADMIN;
		$this->assertTrue($acl->save());
		go()->getDbConnection()->insert('wopi_service', ['name' => 'Private', 'url' => 'https://private.example.com', 'aclId' => $acl->id, 'type' => uniqid('test')])->execute();
		$privateServiceId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		go()->getDbConnection()->insert('wopi_action', ['serviceId' => $privateServiceId, 'app' => 'Test', 'name' => 'edit', 'ext' => 'docx', 'url' => 'https://private.example.com/?'])->execute();

		go()->setAuthState(new TemporaryState(self::$user->id));
		try {
			ob_start();
			try {
				$controller->launchBlob($privateServiceId, self::$blob->id);
			} finally {
				ob_end_clean();
			}
			$this->fail('A user who may not use the service opened a blob with it');
		} catch (Forbidden $e) {
			$this->assertInstanceOf(Forbidden::class, $e);
		} finally {
			go()->setAuthState(self::$authState);
			go()->getDbConnection()->delete('wopi_service', ['id' => $privateServiceId])->execute();
			Acl::delete(['id' => $acl->id]);
		}

		$this->assertSame(0, (int) go()->getDbConnection()->selectSingleValue('count(*)')->from('wopi_token')->where(['serviceId' => self::$serviceId])->single());
	}

	public function testBlobOpensWithTheViewAction(): void
	{
		$this->assertSame('v', Edit::blobAction(['edit' => 'e', 'view' => 'v']));
		// Collabora has no view action for documents; CheckFileInfo makes it read-only
		$this->assertSame('e', Edit::blobAction(['edit' => 'e']));
		$this->assertNull(Edit::blobAction([]));
	}

	public function testServiceListsItsExtensions(): void
	{
		$extensions = Service::findById(self::$serviceId)->getExtensions();
		sort($extensions);
		$this->assertSame(['docx', 'xlsx'], $extensions);

		// The client reads them for its "Open with" menu
		$this->assertEqualsCanonicalizing(['docx', 'xlsx'], Service::findById(self::$serviceId)->toArray()['extensions']);
	}
}
