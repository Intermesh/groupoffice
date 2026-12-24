<?php
namespace go\modules\business\onlyoffice\model;

use go\core\model\Token;
use go\core\model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The document server gets URLs with a token to download and save a file. That token may only give access to that
 * file, and never be the access token of the session.
 */
class FileTokenTest extends TestCase
{
	private static User $user;

	public static function setUpBeforeClass(): void
	{
		$name = uniqid('filetoken');
		self::$user = new User();
		self::$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if (!self::$user->save()) {
			throw new \Exception(self::$user->getValidationErrorsAsString());
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$user)) {
			User::delete(['id' => self::$user->id]);
		}
	}

	protected function tearDown(): void
	{
		self::$user->enabled = true;
		self::$user->save();
	}

	public function testTokenIsForOneFile(): void
	{
		$token = FileToken::create(5, 12);

		$this->assertSame(5, FileToken::verify($token, 12));
		$this->assertNull(FileToken::verify($token, 13));
		$this->assertNull(FileToken::verify($token, 1));
	}

	public function testTokenExpires(): void
	{
		$token = FileToken::create(5, 12, 1000);

		$this->assertSame(5, FileToken::verify($token, 12, 1000 + FileToken::LIFETIME));
		$this->assertNull(FileToken::verify($token, 12, 1001 + FileToken::LIFETIME));
	}

	/**
	 * @return array<string, array{callable}>
	 */
	public static function forgeries(): array
	{
		return [
			'other user' => [fn(array $p) => [$p[0], '1', $p[2], $p[3], $p[4]]],
			'other file' => [fn(array $p) => [$p[0], $p[1], '13', $p[3], $p[4]]],
			'later expiry' => [fn(array $p) => [$p[0], $p[1], $p[2], (string) ($p[3] + 1), $p[4]]],
			'no signature' => [fn(array $p) => [$p[0], $p[1], $p[2], $p[3], '']],
			'signature of nothing' => [fn(array $p) => [$p[0], $p[1], $p[2], $p[3], hash_hmac('sha256', '', '')]],
			'missing part' => [fn(array $p) => [$p[0], $p[1], $p[2], $p[3]]],
			'negative user' => [fn(array $p) => [$p[0], '-5', $p[2], $p[3], $p[4]]],
		];
	}

	#[DataProvider('forgeries')]
	public function testChangedTokenIsRefused(callable $change): void
	{
		$token = implode('.', $change(explode('.', FileToken::create(5, 12))));

		$this->assertNull(FileToken::verify($token, 12));
		$this->assertNull(FileToken::verify($token, 13));
	}

	public function testTokenOnlyDownloadsAndSavesItsFile(): void
	{
		$fileId = 12;
		$token = FileToken::create(self::$user->id, $fileId);

		$state = FileToken::authenticate($token, 'GET', '/file/download/12');
		$this->assertNotNull($state);
		$this->assertEquals(self::$user->id, $state->getUserId());
		$this->assertNotNull(FileToken::authenticate($token, 'POST', '/file/12'));

		// the editor is opened by the browser with the session of the user
		$this->assertNull(FileToken::authenticate($token, 'GET', '/file/12'));
		$this->assertNull(FileToken::authenticate($token, 'GET', '/file/download/13'));
		$this->assertNull(FileToken::authenticate($token, 'POST', '/file/13'));
		$this->assertNull(FileToken::authenticate($token, 'POST', '/file/download/12'));
		$this->assertNull(FileToken::authenticate($token, 'GET', '/file/download/12/../13'));
	}

	public function testTokenOfDisabledUserIsRefused(): void
	{
		$token = FileToken::create(self::$user->id, 12);

		self::$user->enabled = false;
		$this->assertTrue(self::$user->save());

		$this->assertNull(FileToken::authenticate($token, 'GET', '/file/download/12'));
	}

	public function testTokenIsNotAnAccessToken(): void
	{
		$token = FileToken::create(self::$user->id, 12);

		$this->assertNull(Token::find()->where(['accessToken' => $token])->single());
	}

	/**
	 * Documents that were opened before the upgrade still have the access token of the session in their URLs
	 */
	public function testOldUrlWithAccessTokenWorksUntilItExpires(): void
	{
		$accessToken = new Token();
		$accessToken->userId = self::$user->id;
		$this->assertTrue($accessToken->setAuthenticated(false));

		try {
			$state = FileToken::authenticate($accessToken->accessToken, 'POST', '/file/12');
			$this->assertNotNull($state);
			$this->assertEquals(self::$user->id, $state->getUserId());

			// not for other requests than the ones of the document server
			$this->assertNull(FileToken::authenticate($accessToken->accessToken, 'GET', '/file/12'));

			$accessToken->expiresAt = new \DateTime('-1 hour', new \DateTimeZone('UTC'));
			$this->assertTrue($accessToken->save());
			$this->assertNull(FileToken::authenticate($accessToken->accessToken, 'POST', '/file/12'));

			$this->assertNull(FileToken::authenticate('doesnotexist', 'POST', '/file/12'));
		} finally {
			Token::delete(['accessToken' => $accessToken->accessToken]);
		}
	}
}
