<?php

namespace go\modules\community\smime;

use go\core;
use go\core\fs\Blob;
use go\core\http\Request;
use go\core\http\Response;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Module as ModuleModel;
use go\core\model\Permission;
use go\core\imap\SinglePart;
use go\core\imap\Streamer;
use go\core\orm\Mapping;
use go\core\orm\Property;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\EmailSubmission;

/**
 * S/MIME for the e-mail module: certificates of the accounts, public certificates of other people, reading signed
 * and encrypted messages and signing and encrypting messages that are sent
 *
 * The module owns the tables smi_pkcs12, smi_certs and smi_account_settings. The old smime module (legacy "smime")
 * still uses them and depends on this module, so they are kept when the old module is uninstalled.
 *
 * The certificate with its private key stays on the server, protected by its password. The password is kept in the
 * session after the user enters it, see {@see Passwords}. Decrypted messages are never stored: they are decrypted
 * again for every request, see {@see SmimeReader}.
 */
class Module extends core\Module
{
	/**
	 * The tables that this module shares with the old smime module
	 */
	const SHARED_TABLES = ['smi_pkcs12', 'smi_certs', 'smi_account_settings'];

	public function getAuthor(): string
	{
		return "Intermesh BV";
	}

	public static function getCategory(): string
	{
		return go()->t("E-mail", static::getPackage(), static::getName());
	}

	public function getDependencies(): array
	{
		return ['community/email'];
	}

	/**
	 * Installed by an upgrade, the users of the old smime module get access. In a new installation all internal users
	 * get access, like to the e-mail module.
	 */
	protected function beforeInstall(ModuleModel $model): bool
	{
		$legacyId = go()->getDbConnection()->selectSingleValue('id')->from('core_module')
			->where(['name' => 'smime', 'package' => null])->single();
		$groupIds = $legacyId
			? go()->getDbConnection()->selectSingleValue('groupId')->from('core_permission')->where(['moduleId' => $legacyId])->all()
			: [Group::ID_INTERNAL];
		foreach ($groupIds as $groupId) {
			$model->permissions[$groupId] = new Permission($model);
		}
		return parent::beforeInstall($model);
	}

	public function defineListeners()
	{
		EmailAccount::on(Property::EVENT_MAPPING, static::class, 'onMapAccount');
		EmailSubmission::on(EmailSubmission::EVENT_BEFORE_SEND, Signer::class, 'onBeforeSend');
	}

	/**
	 * The S/MIME settings of an account, see {@see model\AccountSettings}
	 */
	public static function onMapAccount(Mapping $mapping): void
	{
		$mapping->addHasOne('smime', model\AccountSettings::class, ['id' => 'account_id'], false);
	}

	/**
	 * Download a part of a decrypted message, like an attachment
	 *
	 * The blob ID is "community-smime-part-<emailId>-<section>", see {@see SmimeReader::partBlobId()}. The message is
	 * decrypted again with the password in the session. Parts are sent as by
	 * {@see \go\modules\community\email\Module::downloadPart()}.
	 *
	 * @param string $partId The section with "_" for ".", eg. "2_1". The GET parameter "inline" shows it in the browser when that is safe.
	 * @apiPermission Checked in SmimeReader::findReadableEmail(): read permission on the e-mail account of the message.
	 */
	public function downloadPart(string $emailId = '', string $partId = ''): void
	{
		self::sendPart(SmimeReader::findPart($emailId, $partId));
	}

	/**
	 * Download a part of a decrypted message in a blob, like an attachment of an encrypted .eml file
	 *
	 * The blob ID is "community-smime-blobPart-<blobId>-<section>", see {@see SmimeReader::blobPartBlobId()}.
	 *
	 * @apiPermission Checked in SmimeReader::openBlob(): read permission on the blob, and on the e-mail account whose certificate decrypts it.
	 */
	public function downloadBlobPart(string $blobId = '', string $partId = ''): void
	{
		self::sendPart(SmimeReader::findBlobPart($blobId, $partId));
	}

	/**
	 * Send a part of a decrypted message, see {@see downloadPart()}
	 */
	private static function sendPart(?SinglePart $part): void
	{
		if (!$part) {
			if (!headers_sent()) {
				http_response_code(404);
			}
			echo "Not found";
			return;
		}
		$headers = \go\modules\community\email\Module::partHeaders($part, !empty($_GET['inline']), Request::get()->getHeader('Sec-Fetch-Dest'));
		if (!headers_sent()) {
			foreach ($headers as $name => $value) {
				header($name . ': ' . $value);
			}
		}
		$part->getData(true, new Streamer(fopen('php://output', 'w'), $part->encoding));
	}

	/**
	 * Store a part of a decrypted message as a blob, when the user forwards it or saves it, like to Files
	 *
	 * Called by {@see Blob::findById()} for the blob ID "community-smime-part-<emailId>-<section>".
	 *
	 * @apiPermission Checked in SmimeReader::findReadableEmail(): read permission on the e-mail account of the message.
	 * @throws \Exception
	 */
	public function blobPart(string $emailId, string $partId): ?Blob
	{
		return self::storePart(SmimeReader::findPart($emailId, $partId));
	}

	/**
	 * Store a part of a decrypted message in a blob, see {@see blobPart()}
	 *
	 * Called by {@see Blob::findById()} for the blob ID "community-smime-blobPart-<blobId>-<section>".
	 *
	 * @apiPermission Checked in SmimeReader::openBlob(): read permission on the blob, and on the e-mail account whose certificate decrypts it.
	 * @throws \Exception
	 */
	public function blobBlobPart(string $blobId, string $partId): ?Blob
	{
		return self::storePart(SmimeReader::findBlobPart($blobId, $partId));
	}

	/**
	 * @throws \Exception
	 */
	private static function storePart(?SinglePart $part): ?Blob
	{
		if (!$part) {
			return null;
		}
		$fp = fopen('php://temp', 'w+');
		try {
			$part->getData(true, new Streamer($fp, $part->encoding));
			rewind($fp);
			$blob = Blob::fromString((string) stream_get_contents($fp));
		} finally {
			fclose($fp);
		}
		$blob->name = mb_substr($part->getFilename() ?? ('part-' . $part->partNumber), 0, 255);
		$type = $part->getContentType();
		$blob->type = strlen($type) > 127 ? 'application/octet-stream' : $type;
		return $blob->save() ? $blob : null;
	}

	/**
	 * Download the certificate of an account with its private key: the PKCS#12 file as it was uploaded, protected by its
	 * password, like to use it in a desktop mail program
	 *
	 * The blob ID is "community-smime-certificate-<id>".
	 *
	 * @apiPermission Write permission on the e-mail account of the certificate, like adding and deleting its
	 *   certificates: who may only read the account uses the certificate on the server but may not take it.
	 */
	public function downloadCertificate(string $id = ''): void
	{
		$certificate = ctype_digit($id) ? model\SmimeCertificate::findById($id) : null;
		if (!$certificate || !$certificate->hasPermissionLevel(Acl::LEVEL_WRITE)) {
			if (!headers_sent()) {
				http_response_code(404);
			}
			echo "Not found";
			return;
		}
		$account = EmailAccount::findById($certificate->getEmailAccountId());
		$name = ($account?->getUsername() ?: 'certificate') . '.p12';
		if (!headers_sent()) {
			header('Content-Type: application/x-pkcs12');
			header('Content-Disposition: ' . Response::contentDisposition('attachment', $name));
			header('X-Content-Type-Options: nosniff');
			header('Cache-Control: no-store');
		}
		echo $certificate->pkcs12File();
	}

	/**
	 * Drops the shared tables
	 *
	 * Not in an uninstall.sql, because the installation runs that file when it fails. On an existing installation,
	 * where the old module created the tables, that would delete all certificates. This module can only be uninstalled
	 * after the old module, which depends on it.
	 */
	protected function beforeUninstall(): bool
	{
		$oldFKchecks = go()->getDbConnection()->foreignKeyChecks(false);
		try {
			foreach (self::SHARED_TABLES as $table) {
				go()->getDbConnection()->exec("DROP TABLE IF EXISTS `" . $table . "`");
			}
		} finally {
			if ($oldFKchecks) {
				go()->getDbConnection()->foreignKeyChecks(true);
			}
		}
		return parent::beforeUninstall();
	}
}
