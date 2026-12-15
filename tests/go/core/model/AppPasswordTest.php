<?php
namespace go\core\model;

use go\core\validate\ErrorCode;
use PHPUnit\Framework\TestCase;

class AppPasswordTest extends TestCase
{
	private function newAppPassword(array $protocols): AppPassword
	{
		$appPassword = new AppPassword();
		$appPassword->setValues([
			'userId' => User::ID_SUPER_ADMIN,
			'label' => 'Test',
			'scopes' => array_map(fn($p) => ['protocol' => $p], $protocols)
		]);
		return $appPassword;
	}

	/**
	 * An app password without a protocol can't be used anywhere, so it must not be saved (ticket #37713).
	 */
	public function testProtocolIsRequired(): void
	{
		$appPassword = $this->newAppPassword([]);

		$this->assertFalse($appPassword->save());
		$this->assertSame(ErrorCode::REQUIRED, $appPassword->getValidationErrors()['scopes']['code']);
	}

	public function testSavesWithProtocol(): void
	{
		$appPassword = $this->newAppPassword(['dav']);

		try {
			$this->assertTrue($appPassword->save(), var_export($appPassword->getValidationErrors(), true));
			$this->assertNotNull($appPassword->getSecret());
		} finally {
			if (!$appPassword->isNew()) {
				AppPassword::delete(['id' => $appPassword->id]);
			}
		}
	}
}
