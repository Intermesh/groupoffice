<?php
namespace go\modules\community\otp;

use go\modules\community\otp\model\OtpAuthenticator;
use PHPUnit\Framework\TestCase;

/**
 * The secret is made in the browser and only sent to the server. A stored secret may never be given back, like the
 * old QR code page did: with it somebody who has a session of the user can copy the second factor.
 */
class QrCodeTest extends TestCase
{
	public function testStoredSecretCantBeDownloadedAsQrCode(): void
	{
		$this->assertFalse(method_exists(Module::class, 'downloadQr'), "The page community/otp/Qr may not exist");
		$this->assertFalse(method_exists(OtpAuthenticator::class, 'outputQr'));
	}
}
