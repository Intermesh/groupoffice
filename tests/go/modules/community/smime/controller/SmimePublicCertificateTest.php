<?php

namespace go\modules\community\smime\controller;

use go\core\mail\SmimeTestCertificates;
use go\modules\community\smime\model\SmimePublicCertificate as SmimePublicCertificateModel;
use go\modules\community\smime\SmimeFixtureTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../SmimeFixtureTrait.php';

/**
 * Each user keeps their own public certificates of the people they write to
 */
class SmimePublicCertificateTest extends TestCase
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

	protected function tearDown(): void
	{
		$this->actAs('admin');
		SmimePublicCertificateModel::delete(['user_id' => array_map(fn($user) => $user->id, self::$users)]);
	}

	private function set(array $params): array
	{
		return (new SmimePublicCertificate())->set($params)->getArrayCopy();
	}

	public function testOwnCertificates(): void
	{
		$this->actAs('owner');
		$result = $this->set(['create' => ['p1' => [
			'email' => 'Bob@Example.com',
			'certificate' => SmimeTestCertificates::for('bob@example.com')['cert'],
		]]]);
		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		$id = $result['created']['p1']['id'];

		$certificate = (new SmimePublicCertificate())->get(['ids' => [$id]])['list'][0];
		$this->assertSame('bob@example.com', $certificate['email']);
		$this->assertSame(['bob@example.com'], $certificate['emailAddresses']);
		$this->assertSame('GroupOffice test authority', $certificate['issuer']);
		$this->assertSame((string) self::$users['owner']->id, $certificate['userId']);

		// another user doesn't see them
		$this->actAs('writer');
		$this->assertSame([], (new SmimePublicCertificate())->query([])['ids']);
		$this->assertSame([$id], (new SmimePublicCertificate())->get(['ids' => [$id]])['notFound']);
		$this->assertSetError($this->set(['destroy' => [$id]]), 'notDestroyed', $id, 'notFound');

		$this->actAs('owner');
		$this->assertSame([$id], (new SmimePublicCertificate())->query(['filter' => ['email' => 'BOB@example.com']])['ids']);
		$this->assertSame([$id], $this->set(['destroy' => [$id]])['destroyed']);
	}

	public function testInvalidCertificates(): void
	{
		$this->actAs('owner');
		$result = $this->set(['create' => [
			'der' => ['email' => 'bob@example.com', 'certificate' => 'MIIB'],
			'broken' => ['email' => 'bob@example.com', 'certificate' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----"],
			'address' => ['email' => 'not an address', 'certificate' => SmimeTestCertificates::for('bob@example.com')['cert']],
		]]);
		$this->assertSame(['certificate'], $result['notCreated']['der']->properties);
		$this->assertSame(['certificate'], $result['notCreated']['broken']->properties);
		$this->assertSame(['email'], $result['notCreated']['address']->properties);
	}
}
