<?php
namespace go\modules\community\documentserver\model;

use PHPUnit\Framework\TestCase;

/**
 * The URLs that the document server calls contain a token that only works for one purpose and one file
 */
class FileTokenTest extends TestCase
{
	public function testValidToken(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_CALLBACK, 10, 5, 3);
		$fileToken = FileToken::verify($token, FileToken::PURPOSE_CALLBACK, 10);

		$this->assertNotNull($fileToken);
		$this->assertSame(10, $fileToken->fileId);
		$this->assertSame(5, $fileToken->userId);
		$this->assertSame(3, $fileToken->sessionId);
		$this->assertTrue(FileToken::isFileToken($token));
	}

	public function testOtherPurposeIsRefused(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_DOWNLOAD, 10, 5);
		$this->assertNull(FileToken::verify($token, FileToken::PURPOSE_CALLBACK, 10));
	}

	public function testOtherFileIsRefused(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_DOWNLOAD, 10, 5);
		$this->assertNull(FileToken::verify($token, FileToken::PURPOSE_DOWNLOAD, 11));
	}

	public function testChangedTokenIsRefused(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_DOWNLOAD, 10, 5);
		[$body, $signature] = explode('.', $token);

		$data = json_decode(base64_decode(strtr($body, '-_', '+/')), true);
		$data['u'] = 1;
		$forged = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '=');

		$this->assertNull(FileToken::verify($forged . '.' . $signature, FileToken::PURPOSE_DOWNLOAD, 10));
		$this->assertNull(FileToken::verify($body . '.' . strrev($signature), FileToken::PURPOSE_DOWNLOAD, 10));
		$this->assertNull(FileToken::verify($body, FileToken::PURPOSE_DOWNLOAD, 10));
		$this->assertNull(FileToken::verify('', FileToken::PURPOSE_DOWNLOAD, 10));
	}

	public function testExpiredTokenIsRefused(): void
	{
		// Sign an expired body the way FileToken does
		$body = rtrim(strtr(base64_encode(json_encode(['p' => 'download', 'f' => 10, 'u' => 5, 's' => null, 'e' => time() - 1])), '+/', '-_'), '=');
		$token = $body . '.' . \go\core\util\Crypt::hmac('documentserver-file-token|' . $body);

		$this->assertNull(FileToken::verify($token, FileToken::PURPOSE_DOWNLOAD, 10));
	}

	/**
	 * @return int The expiry time in the token
	 */
	private function expiry(string $token): int
	{
		return json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true)['e'];
	}

	/**
	 * The script of the Document Builder and the download URL in it work for minutes, not for a day
	 */
	public function testBuilderTokenIsShortLived(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_BUILDER, 10, 5);
		$this->assertNotNull(FileToken::verify($token, FileToken::PURPOSE_BUILDER, 10));
		$this->assertNull(FileToken::verify($token, FileToken::PURPOSE_DOWNLOAD, 10));
		$this->assertNull(FileToken::verify(FileToken::create(FileToken::PURPOSE_DOWNLOAD, 10, 5), FileToken::PURPOSE_BUILDER, 10));
		$this->assertEqualsWithDelta(time() + FileToken::BUILDER_LIFETIME, $this->expiry($token), 2);

		$download = FileToken::create(FileToken::PURPOSE_DOWNLOAD, 10, 5, null, null, FileToken::BUILDER_LIFETIME);
		$this->assertEqualsWithDelta(time() + FileToken::BUILDER_LIFETIME, $this->expiry($download), 2);

		// A lifetime is never longer than that of the purpose
		$this->assertEqualsWithDelta(time() + FileToken::BUILDER_LIFETIME, $this->expiry(FileToken::create(FileToken::PURPOSE_BUILDER, 10, 5, null, null, 86400)), 2);
		$this->assertEqualsWithDelta(time() + 1, $this->expiry(FileToken::create(FileToken::PURPOSE_BUILDER, 10, 5, null, null, -5)), 2);
	}

	public function testAccessTokenIsNotAFileToken(): void
	{
		$this->assertFalse(FileToken::isFileToken(uniqid() . bin2hex(random_bytes(16))));
	}

	private const BLOB_ID = 'da39a3ee5e6b4b0d3255bfef95601890afd80709';
	private const OTHER_BLOB_ID = '356a192b7913b04c54574d18c28d46e6395428ab';

	public function testBlobTokenWorksForItsBlob(): void
	{
		$token = FileToken::createForBlob(self::BLOB_ID, 5);
		$fileToken = FileToken::verifyBlob($token, self::BLOB_ID);

		$this->assertNotNull($fileToken);
		$this->assertSame(self::BLOB_ID, $fileToken->blobId);
		$this->assertSame(5, $fileToken->userId);
		$this->assertEqualsWithDelta(time() + FileToken::DOWNLOAD_LIFETIME, $this->expiry($token), 2);

		$this->assertNull(FileToken::verifyBlob($token, self::OTHER_BLOB_ID));
	}

	/**
	 * A blob opens read-only: its token doesn't work for the callback that saves, or for the pages of a file
	 */
	public function testBlobTokenIsRefusedForAFile(): void
	{
		$token = FileToken::createForBlob(self::BLOB_ID, 5);

		foreach ([FileToken::PURPOSE_CALLBACK, FileToken::PURPOSE_DOWNLOAD, FileToken::PURPOSE_BUILDER] as $purpose) {
			$this->assertNull(FileToken::verify($token, $purpose, 0), $purpose);
			$this->assertNull(FileToken::verify($token, $purpose, 10), $purpose);
		}
	}

	public function testFileTokenIsRefusedForABlob(): void
	{
		foreach ([FileToken::PURPOSE_CALLBACK, FileToken::PURPOSE_DOWNLOAD] as $purpose) {
			$this->assertNull(FileToken::verifyBlob(FileToken::create($purpose, 10, 5), self::BLOB_ID), $purpose);
		}
	}

	public function testChangedOrExpiredBlobTokenIsRefused(): void
	{
		$sign = fn(array $data) => ($body = rtrim(strtr(base64_encode(json_encode($data)), '+/', '-_'), '='))
			. '.' . \go\core\util\Crypt::hmac('documentserver-file-token|' . $body);

		// Signed the way FileToken does, to prove the fields are checked and not only the signature
		$this->assertNotNull(FileToken::verifyBlob($sign(['p' => 'blob', 'b' => self::BLOB_ID, 'u' => 5, 'e' => time() + 60]), self::BLOB_ID));
		$this->assertNull(FileToken::verifyBlob($sign(['p' => 'blob', 'b' => self::BLOB_ID, 'u' => 5, 'e' => time() - 1]), self::BLOB_ID));
		$this->assertNull(FileToken::verifyBlob($sign(['p' => 'download', 'b' => self::BLOB_ID, 'u' => 5, 'e' => time() + 60]), self::BLOB_ID));

		$token = FileToken::createForBlob(self::BLOB_ID, 5);
		[$body, $signature] = explode('.', $token);
		$this->assertNull(FileToken::verifyBlob($body . '.' . strrev($signature), self::BLOB_ID));
		$this->assertNull(FileToken::verifyBlob($body, self::BLOB_ID));
	}
}
