<?php

namespace go\modules\community\files;

use go\core\auth\TemporaryState;
use go\core\jmap\Response;
use go\core\jmap\Router;
use go\core\model\User;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\TestCase;

/**
 * The files module gives a user with a disk quota a JMAP Quota for FileNode
 */
class QuotaProviderTest extends TestCase
{
	private static User $user;

	private static string $language;

	public static function setUpBeforeClass(): void
	{
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			$name = uniqid('quotaprovider');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			self::assertTrue(self::$user->save(), self::$user->getValidationErrorsAsString());
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			if (isset(self::$user)) {
				User::delete(['id' => self::$user->id]);
			}
		} finally {
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private function setDiskQuota(?int $megaBytes): void
	{
		go()->getDbConnection()->update('core_user', ['disk_quota' => $megaBytes], ['id' => self::$user->id])->execute();
	}

	private function quotas(): array
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(self::$user->id));
		try {
			ob_start();
			(new Router())->run([['Quota/get', ['ids' => null], 'c1']], false);
			ob_end_clean();
		} finally {
			go()->setAuthState($authState);
		}
		$responses = Response::get()->getData();
		$response = end($responses);
		$this->assertSame('Quota/get', $response[0], json_encode($response));
		return array_values(array_filter(json_decode(json_encode($response[1]['list']), true),
			fn($q) => in_array('FileNode', $q['types'], true)));
	}

	public function testAUserWithADiskQuotaHasAFilesQuota(): void
	{
		$this->setDiskQuota(5);
		try {
			$quotas = $this->quotas();
			$this->assertCount(1, $quotas);
			$this->assertSame(5 * 1024 * 1024, $quotas[0]['hardLimit']);
			$this->assertSame(FilesService::system()->usage((int) self::$user->id), $quotas[0]['used']);
			$this->assertSame('Files', $quotas[0]['name']);
		} finally {
			$this->setDiskQuota(null);
		}
		$this->assertSame([], $this->quotas(), 'Without a disk quota there is none');
	}
}
