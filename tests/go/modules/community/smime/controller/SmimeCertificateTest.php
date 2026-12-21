<?php

namespace go\modules\community\smime\controller;

use go\core\jmap\exception\InvalidArguments;
use go\core\mail\SmimeTestCertificates;
use go\modules\community\smime\Passwords;
use go\modules\community\smime\SmimeFixtureTrait;
use go\modules\community\smime\SmimeReader;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SmimeFixtureTrait.php';

/**
 * The certificates of an account: who may read the account sees them and may use them, who may write it adds and
 * deletes them. The file and its password never come back.
 */
class SmimeCertificateTest extends TestCase
{
	use SmimeFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		self::setUpSmime();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownSmime();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
	}

	protected function tearDown(): void
	{
		Passwords::forget((int) $this->account->id);
		$this->tearDownAccount();
	}

	private function set(array $params): array
	{
		return (new SmimeCertificate())->set($params)->getArrayCopy();
	}

	private function create(string $password = SmimeTestCertificates::PASSWORD): array
	{
		return $this->set(['create' => ['c1' => [
			'emailAccountId' => $this->account->id,
			'blobId' => $this->upload(SmimeTestCertificates::for('owner@example.com')['p12']),
			'password' => $password,
		]]]);
	}

	public function testCreateFromUpload(): void
	{
		$this->actAs('writer');
		$result = $this->create();
		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		$id = $result['created']['c1']['id'];

		$certificate = (new SmimeCertificate())->get(['ids' => [$id]])['list'][0];
		$this->assertSame((string) $this->account->id, $certificate['emailAccountId']);
		$this->assertSame('GroupOffice test authority', $certificate['issuer']);
		$this->assertTrue($certificate['isValid']);
		$this->assertNotEmpty($certificate['serialNumber']);
		foreach (['cert', 'password', 'blobId'] as $secret) {
			$this->assertArrayNotHasKey($secret, $certificate);
		}
		$this->assertStringNotContainsString(SmimeTestCertificates::PASSWORD, json_encode($certificate));

		// the same certificate again
		$this->assertSetError($this->create(), 'notCreated', 'c1', 'invalidProperties');

		// it can only be replaced
		$result = $this->set(['update' => [$id => ['password' => 'other']]]);
		$this->assertArrayHasKey($id, $result['notUpdated'] ?? [], 'The password of a stored certificate is write only on create');
	}

	public function testWrongOrNoPassword(): void
	{
		$this->actAs('writer');
		foreach (['Guess-1234', ''] as $password) {
			$result = $this->create($password);
			$this->assertSetError($result, 'notCreated', 'c1', 'invalidProperties');
			$this->assertSame(['password'], $result['notCreated']['c1']->properties);
		}

		$result = $this->set(['create' => ['c1' => [
			'emailAccountId' => $this->account->id,
			'blobId' => $this->upload('not a certificate'),
			'password' => 'x',
		]]]);
		$this->assertSame(['blobId'], $result['notCreated']['c1']->properties);
	}

	/**
	 * Read on the account to see and use them, write to add and delete them
	 */
	public function testPermissions(): void
	{
		foreach (['user', 'delegate', 'reader'] as $role) {
			$this->actAs($role);
			$this->assertSetError($this->create(), 'notCreated', 'c1', 'forbidden');
		}

		$id = $this->addOwnerCertificate()->id;
		foreach (['reader', 'user', 'writer', 'owner'] as $role) {
			$this->actAs($role);
			$this->assertSame([$id], (new SmimeCertificate())->query(['filter' => ['emailAccountId' => $this->account->id]])['ids'], $role);
		}
		$this->actAs('stranger');
		$this->assertSame([], (new SmimeCertificate())->query(['filter' => ['emailAccountId' => $this->account->id]])['ids']);
		$this->assertSame([$id], (new SmimeCertificate())->get(['ids' => [$id]])['notFound']);

		$this->actAs('reader');
		$this->assertSetError($this->set(['destroy' => [$id]]), 'notDestroyed', $id, 'forbidden');
		$this->actAs('writer');
		$this->assertSame([$id], $this->set(['destroy' => [$id]])['destroyed']);
	}

	/**
	 * The PKCS#12 file with the private key: only who may change the certificates of the account downloads it, and it's
	 * never a property of the API
	 */
	public function testDownload(): void
	{
		$id = (string) $this->addOwnerCertificate()->id;
		$download = function () use ($id): string {
			ob_start();
			try {
				\go\modules\community\smime\Module::get()->downloadCertificate($id);
			} finally {
				$output = (string) ob_get_clean();
			}
			return $output;
		};
		foreach (['writer', 'owner'] as $role) {
			$this->actAs($role);
			$this->assertSame(SmimeTestCertificates::for('owner@example.com')['p12'], $download(), $role);
		}
		foreach (['delegate', 'user', 'reader', 'stranger'] as $role) {
			$this->actAs($role);
			$this->assertSame("Not found", $download(), $role);
		}
		$this->assertSame("Not found", (function () {
			ob_start();
			\go\modules\community\smime\Module::get()->downloadCertificate('1 OR 1');
			return ob_get_clean();
		})());

		$this->actAs('reader');
		$certificate = (new SmimeCertificate())->get(['ids' => [$id]])['list'][0];
		$json = json_encode($certificate);
		$this->assertStringNotContainsString(base64_encode(substr(SmimeTestCertificates::for('owner@example.com')['p12'], 0, 30)), $json);
		$this->assertArrayNotHasKey('pkcs12File', (array) json_decode($json, true));
		$this->assertArrayNotHasKey('cert', (array) json_decode($json, true));
	}

	public function testUnlock(): void
	{
		$controller = new SmimeCertificate();
		$this->actAs('reader');
		$this->assertSame(SmimeReader::NO_CERTIFICATE, $controller->unlock(['emailAccountId' => $this->account->id, 'password' => 'x'])['error']['type']);

		$this->addOwnerCertificate();
		$this->assertFalse($controller->unlock(['emailAccountId' => $this->account->id])['isUnlocked']);

		$result = $controller->unlock(['emailAccountId' => $this->account->id, 'password' => 'Guess-1234']);
		$this->assertFalse($result['isUnlocked']);
		$this->assertSame(SmimeReader::WRONG_PASSWORD, $result['error']['type']);
		$this->assertNull(Passwords::get((int) $this->account->id));

		$this->assertTrue($controller->unlock(['emailAccountId' => $this->account->id, 'password' => SmimeTestCertificates::PASSWORD])['isUnlocked']);
		$this->assertTrue($controller->unlock(['emailAccountId' => $this->account->id])['isUnlocked']);

		$controller->lock(['emailAccountId' => $this->account->id]);
		$this->assertFalse($controller->unlock(['emailAccountId' => $this->account->id])['isUnlocked']);

		$this->actAs('stranger');
		$this->expectException(InvalidArguments::class);
		$controller->unlock(['emailAccountId' => $this->account->id, 'password' => SmimeTestCertificates::PASSWORD]);
	}

	/**
	 * Signing by default is a setting of the account, which who may write it changes
	 */
	public function testAlwaysSign(): void
	{
		$controller = new \go\modules\community\email\controller\EmailAccount();
		$id = (string) $this->account->id;
		$this->actAs('reader');
		$result = $controller->set(['update' => [$id => ['smime' => ['alwaysSign' => true]]]])->getArrayCopy();
		$this->assertArrayHasKey($id, $result['notUpdated'] ?? []);

		$this->actAs('writer');
		$result = $controller->set(['update' => [$id => ['smime' => ['alwaysSign' => true]]]])->getArrayCopy();
		$this->assertNull($result['notUpdated'], var_export($result['notUpdated'], true));
		$this->actAs('reader');
		$this->assertSame(['alwaysSign' => true], $controller->get(['ids' => [$id], 'properties' => ['smime']])['list'][0]['smime']);
	}

	/**
	 * An AI assistant's key can't pick the certificates: the private keys decrypt and sign mail
	 */
	public function testNotForAiAssistants(): void
	{
		if (!\go\modules\community\mcp\Module::get()->isAvailable()) {
			$this->markTestSkipped('The MCP server module is not available');
		}
		foreach ([\go\modules\community\smime\model\SmimeCertificate::class, \go\modules\community\smime\model\SmimePublicCertificate::class] as $cls) {
			$this->assertFalse(\go\modules\community\mcp\model\McpKey::isPickable($cls::entityType()), $cls);
		}
	}
}
