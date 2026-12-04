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
}
