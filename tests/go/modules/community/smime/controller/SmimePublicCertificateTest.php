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
		$this->assertSame([$id], (new SmimePublicCertificate())->query(['filter' => ['email' => ['nobody@example.com', 'Bob@Example.com']]])['ids']);
		$this->assertSame([$id], $this->set(['destroy' => [$id]])['destroyed']);
	}

	/**
	 * A file in PEM or DER format, for the address in the certificate unless another is given
	 */
	public function testImportFile(): void
	{
		$this->actAs('owner');
		$pem = SmimeTestCertificates::for('bob@example.com')['cert'];
		$der = base64_decode(preg_replace('/-----[A-Z ]+-----|\s/', '', $pem));
		$result = $this->set(['create' => [
			'pem' => ['blobId' => $this->upload("Bob's certificate\n" . $pem, 'bob.pem')],
			'der' => ['blobId' => $this->upload($der, 'bob.cer'), 'email' => 'Bob.Work@example.com'],
		]]);
		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));

		$list = (new SmimePublicCertificate())->get(['ids' => [$result['created']['pem']['id'], $result['created']['der']['id']]])['list'];
		$this->assertSame(['bob@example.com', 'bob.work@example.com'], array_column($list, 'email'));
		$this->assertStringStartsWith('-----BEGIN CERTIFICATE-----', $list[0]['certificate'], 'Only the certificate is kept');
		$this->assertSame($list[0]['certificate'], $list[1]['certificate']);

		// replaced by a new file
		$carol = SmimeTestCertificates::for('carol@example.com')['cert'];
		$id = $result['created']['pem']['id'];
		$updated = $this->set(['update' => [$id => ['blobId' => $this->upload($carol, 'new.pem')]]]);
		$this->assertNull($updated['notUpdated'], var_export($updated['notUpdated'], true));
		$this->assertSame(['carol@example.com'], (new SmimePublicCertificate())->get(['ids' => [$id]])['list'][0]['emailAddresses']);

		// the same address again tells which certificate it has, so the client can replace it
		$again = $this->set(['create' => ['p' => ['blobId' => $this->upload($pem)]]]);
		$this->assertSetError($again, 'notCreated', 'p', 'invalidProperties');
		$this->assertSame(['id' => $id, 'email' => 'bob@example.com'],
			array_intersect_key($again['notCreated']['p']->validationErrors['email'], ['id' => 1, 'email' => 1]));
	}

	public function testImportErrors(): void
	{
		$this->actAs('writer');
		// unique: a blob ID is the hash of its content, which the owner may have uploaded too
		$othersUpload = $this->upload(SmimeTestCertificates::for('bob@example.com')['cert'] . "\n" . uniqid('writer', true));

		$this->actAs('owner');
		$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
		$cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'No address'], $key, ['digest_alg' => 'sha256']), null, $key, 30, ['digest_alg' => 'sha256']);
		openssl_x509_export($cert, $noAddress);

		$result = $this->set(['create' => [
			'text' => ['blobId' => $this->upload('Not a certificate')],
			'other' => ['blobId' => $othersUpload],
			'noAddress' => ['blobId' => $this->upload($noAddress)],
		]]);
		$this->assertSame(['blobId'], $result['notCreated']['text']->properties);
		$this->assertSame(['blobId'], $result['notCreated']['other']->properties, "Another user's upload can't be read");
		$this->assertSame(['email'], $result['notCreated']['noAddress']->properties);

		$result = $this->set(['create' => ['n' => ['blobId' => $this->upload($noAddress), 'email' => 'dave@example.com']]]);
		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
	}

	/**
	 * An imported certificate isn't checked, so it tells why it can't be trusted
	 */
	public function testProblem(): void
	{
		$this->actAs('owner');
		$result = $this->set(['create' => [
			'ca' => ['email' => 'bob@example.com', 'certificate' => SmimeTestCertificates::for('bob@example.com')['cert']],
			'self' => ['email' => 'mallory@example.com', 'certificate' => SmimeTestCertificates::for('mallory@example.com', true)['cert']],
		]]);
		$this->assertNull($result['notCreated'], var_export($result['notCreated'], true));
		$ids = [$result['created']['ca']['id'], $result['created']['self']['id']];
		$problems = fn() => array_column((new SmimePublicCertificate())->get(['ids' => $ids, 'properties' => ['problem']])['list'], 'problem');

		$this->assertSame([
			"The certificate was issued by GroupOffice test authority, which isn't a trusted authority on this server.",
			"Its owner made the certificate themselves, so no authority vouches for who they are."
		], $problems());

		// trusted like an administrator does with the setting of the old smime module
		$authorityFile = SmimeTestCertificates::authorityFile();
		$property = new \ReflectionProperty(go(), 'config');
		$config = $property->getValue(go());
		$property->setValue(go(), array_merge(go()->getConfig(), ['smime_root_cert_location' => $authorityFile]));
		try {
			$this->assertSame([null, "Its owner made the certificate themselves, so no authority vouches for who they are."], $problems());
		} finally {
			$property->setValue(go(), $config);
			unlink($authorityFile);
		}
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
