<?php

namespace go\modules\legacy\sieve;

use GO\Sieve\Controller\SieveController;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../email/fixtures/SharedAccountTrait.php';

/**
 * Actions that work without a connection to the Sieve server, so also when the module isn't installed.
 */
class SieveAccountTest extends TestCase
{
	use \go\modules\legacy\email\SharedAccountTrait;

	protected function setUp(): void
	{
		// "Use account"
		$this->setUpSharedAccount(\go\core\model\Acl::LEVEL_CREATE);
	}

	protected function tearDown(): void
	{
		$this->tearDownSharedAccount();
	}

	public function testUserWithoutManagePermissionCannotListAliases(): void
	{
		$this->actAs($this->other->id);
		$this->assertDenied(new SieveController(), 'actionAccountAliases', ['account_id' => $this->account->id]);
	}

	public function testOwnerCanListAliases(): void
	{
		$this->actAs($this->owner->id);
		$response = $this->invoke(new SieveController(), 'actionAccountAliases', [['account_id' => $this->account->id]]);
		$this->assertSame($this->owner->email, $response['data']['aliases']);
	}

	public function testIsSupportedReturnsNoStackTrace(): void
	{
		$this->actAs($this->other->id);
		$response = $this->invoke(new SieveController(), 'actionIsSupported', [['account_id' => $this->account->id]]);
		$this->assertFalse($response['supported']);
		$this->assertStringNotContainsString('SieveController.php', $response['error']);
	}
}
