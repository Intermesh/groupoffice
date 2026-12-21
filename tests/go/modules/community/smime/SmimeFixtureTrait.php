<?php

namespace go\modules\community\smime;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\mail\SmimeTestCertificates;
use go\core\model\Module as ModuleModel;
use go\core\model\User;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\smime\model\SmimeCertificate;

require_once __DIR__ . '/../email/fixtures/AccountFixtureTrait.php';

/**
 * The users and the account of {@see AccountFixtureTrait}, with the module installed and certificates of the test
 * authority ({@see SmimeTestCertificates}). The account address is owner@example.com.
 */
trait SmimeFixtureTrait
{
	use AccountFixtureTrait;

	private static bool $installedByTest = false;

	private static function setUpSmime(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (!ModuleModel::findByName('community', 'smime')) {
			if (!Module::get()->install()) {
				throw new \Exception("Could not install the module community/smime");
			}
			self::$installedByTest = true;
		}
		// the listeners of the module
		\go\core\event\Listeners::get()->clear();
		self::setUpUsers();
		foreach (self::$users as $user) {
			self::grantModuleRights('community', 'smime', $user, []);
		}
	}

	private static function tearDownSmime(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (self::$users as $user) {
			self::revokeModuleRights('community', 'smime', $user);
		}
		self::tearDownUsers();
		if (self::$installedByTest) {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			Module::get()->uninstall();
			self::$installedByTest = false;
		}
	}

	/**
	 * Upload data as the current user, like the browser does
	 */
	private function upload(string $data, string $name = 'certificate.p12'): string
	{
		$blob = Blob::fromString($data);
		$blob->name = $name;
		$blob->type = 'application/x-pkcs12';
		$this->assertTrue($blob->save(), $blob->getValidationErrorsAsString());
		$blob->grantCurrentUser();
		return $blob->id;
	}

	/**
	 * Give the account the certificate of owner@example.com, as an administrator
	 */
	private function addOwnerCertificate(): SmimeCertificate
	{
		$current = go()->getAuthState();
		$this->actAs('admin');
		$certificate = new SmimeCertificate();
		$certificate->setValues([
			'emailAccountId' => $this->account->id,
			'blobId' => $this->upload(SmimeTestCertificates::for('owner@example.com')['p12']),
			'password' => SmimeTestCertificates::PASSWORD,
		]);
		$this->assertTrue($certificate->save(), $certificate->getValidationErrorsAsString());
		go()->setAuthState($current);
		return $certificate;
	}
}
