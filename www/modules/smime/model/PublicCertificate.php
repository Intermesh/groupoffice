<?php
/**
 * Group-Office
 * 
 * Copyright Intermesh BV. 
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 * 
 * @license AGPL/Proprietary http://www.group-office.com/LICENSE.TXT
 * @link http://www.group-office.com
 * @package GO.modules.smime.model
 * @version $Id: example.php 7607 20120101Z <<USERNAME>> $
 * @copyright Copyright Intermesh BV.
 * @author <<FIRST_NAME>> <<LAST_NAME>> <<EMAIL>>@intermesh.nl
 */


namespace GO\Smime\Model;

use GO\Base\Db\FindCriteria;
use GO\Base\Db\FindParams;
use GO\Base\Exception\NotFound;
use GO\Base\Fs\File;
use GO\Base\Util\StringHelper;
use go\core\fs\File as CoreFile;
use go\core\http\Client;
use go\core\mail\Util;

/**
 * The PublicCertificate model
 *
 * @property int $user_id
 * @property string $email
 * @property string $cert
 */
class PublicCertificate extends \GO\Base\Db\ActiveRecord {

	private $valid;
	private $ocsp;
	private $ocspMsg;

	private bool $ocspFound = true;

	public function tableName() {
		return 'smi_certs';
	}

	/**
	 * A public certificate belongs to a user. Only the owner and administrators may read, change or delete it.
	 *
	 * @param int $level
	 * @return bool
	 */
	public function checkPermissionLevel($level) {
		if(\GO::$ignoreAclPermissions) {
			return true;
		}

		$userId = go()->getAuthState()->getUserId();
		if(!$userId) {
			return false;
		}

		return go()->getAuthState()->isAdmin() || $this->user_id == $userId;
	}

	/**
	 * Find the certificate the current user has for an e-mail address
	 *
	 * The database also finds the certificate of a look-alike address, see {@see Util::isSameAddress()}
	 */
	public static function findByEmail(string $email): ?self
	{
		// Without select() the cert column is left out, because it's a text column
		$certs = self::model()->find(FindParams::newInstance()->select('t.*')->criteria(FindCriteria::newInstance()
			->addCondition('email', $email)
			->addCondition('user_id', \GO::user()->id)
		));
		foreach ($certs as $cert) {
			if (Util::isSameAddress($cert->email, $email)) {
				return $cert;
			}
		}

		return null;
	}

	static function import($certData, $emails) {

		if(strpos($certData, "-BEGIN CERTIFICATE-") === false) {
			throw new \Exception(go()->t("The certificate must be in PEM format", "legacy", "smime"));
		}

		$success = true;
		foreach($emails as $email) {
			$cert = self::findByEmail($email);
			if (!$cert) {
				$cert = new self();
				$cert->email = $email;
				$cert->user_id = \GO::user()->id;
			}
			$cert->cert = $certData;
			$success = $cert->save() && $success;
		}
		return $success;
	}

	static function fromEmail($accountId, $mailbox, $uid) {
		$account = \GO\Email\Model\Account::model()->findByPk($accountId);
		$imapMessage = \GO\Email\Model\ImapMessage::model()->findByUid($account, $mailbox, $uid);

		$inputFile = \GO\Base\Fs\File::tempFile();
		if (!$imapMessage->saveToFile($inputFile->path())) {
			throw new \Exception("Could not fetch message from IMAP server");
		}

		$date = date('Y-m-d H:i:s', $imapMessage->udate);
		$cert = (new Smime($account->id))->latestCert($date);

		$data = $inputFile->getContents();
		if (strpos($data, "enveloped-data") || strpos($data, 'Encrypted Message')) {
			$inputFile = $cert->setPassword(\GO::session()->values['smime']['passwords'][$_REQUEST['account_id']])->decryptFile($inputFile);
			if(is_string($inputFile)) { // needs to be a File if decrypted succesfull
				throw new \Exception($inputFile);
			}
		}

		$pubCertFile = \GO\Base\Fs\File::tempFile();
		$valid = openssl_pkcs7_verify($inputFile->path(), 0, $pubCertFile->path(), Smime::rootCertificates());

		if (!$valid) {
			openssl_pkcs7_verify($inputFile->path(), PKCS7_NOVERIFY, $pubCertFile->path(), Smime::rootCertificates());
			$err = '';
			while ($msg = openssl_error_string())
				$err .= $msg . "\n";

			go()->debug($err);

		}
		$inputFile->delete();
		if (!$pubCertFile->exists()) {
			throw new \Exception('Could not get certificate from signature.');
		}
		$certData = $pubCertFile->getContents();

		if (empty($certData)){
			throw new \Exception('Could not get certificate from signature.');
		}

		$arr = openssl_x509_parse($certData);

		if(strpos($certData, "-BEGIN CERTIFICATE-") === false) {
			throw new \Exception(go()->t("The certificate must be in PEM format", "legacy", "smime"));
		}


		$emails = Smime::readEmails($arr);
		$success = true;
		foreach ($emails as $email) {
			// save in DB
			$cert = self::findByEmail($email);
			if (!$cert) {
				$cert = new self();
				$cert->email = $email;
				$cert->user_id = \GO::user()->id;
			}
			$cert->cert = $certData;
			$success = $valid && $cert->save() && $success;
		}


		self::oscp($cert, $pubCertFile, $arr);

		$pubCertFile->delete();

		// return latest
		$cert->valid = $valid;
		return $cert;

	}

	private static function oscp(self $cert, File $pubCertFile, array $arr) {
		try {
			$cert->ocsp = $cert->checkOCSP($pubCertFile, $arr);
			$cert->ocspMsg = $cert->ocsp ? "OK" : \GO::t("The certificate has been revoked!", "smime");
		}catch(NotFound $e) {
			$cert->ocspFound = false;
		}	catch(\Exception $e) {
			$cert->ocspMsg = $e->getMessage();
			$cert->ocsp = false;
		}
	}

	/**
	 * Return cert data in readable format
	 */
	public function parse() {
		$arr = openssl_x509_parse($this->cert);

		$issuer = [];
		foreach ($arr['issuer'] as $skey => $svalue) {
			if (is_array($svalue)) {
				foreach ($svalue as $sv) {
					$issuer[$skey] = $sv;
				}
			} else {
				$issuer[$skey] = $svalue;
			}
		}

		$result = [
			'emails' => Smime::readEmails($arr),
			'name' => $arr['name'],
			'hash' => $arr['hash'],
			'serialNumber' => $arr['serialNumber'],
			'version' => $arr['version'],
			'issuer' => $issuer,
			'validFrom' => date('Y-m-d H:i:s',$arr['validFrom_time_t']),
			'validTo' => date('Y-m-d H:i:s',$arr['validTo_time_t']),
			'type' => $arr['signatureTypeSN']
		];
		if(isset($this->valid)) {
			$result['valid'] = $this->valid;
		}
		if(!isset($this->ocsp)) {
			$pubCertFile = \GO\Base\Fs\File::tempFile();
			$pubCertFile->putContents($this->cert);
			self::oscp($this, $pubCertFile, $arr);
			$pubCertFile->delete();
		}
		$result['ocspFound'] = $this->ocspFound;
		$result['ocsp'] = $this->ocsp;
		if($this->ocspMsg) {
			$result['ocspMsg'] = $this->ocspMsg;
		}
		return $result;
	}

	/**
	 * Online Certificate Status Protocol
	 * checks is the certificate is still valid or revoked
	 * @param $publicCertFile
	 * @param $arr array the readed cert data
	 * @return false|string
	 * @throws \Exception
	 */
	private function checkOCSP($publicCertFile, $arr) {

		if(!isset($arr['extensions']['authorityInfoAccess'])) {
			throw new NotFound( "No OCSP information found in certificate");
		}

		preg_match_all('/^.*URI:(.*)$/m', $arr['extensions']['authorityInfoAccess'], $matches, PREG_SET_ORDER);

		foreach($matches as $match) {
			if(stristr($match[0], 'issuer')) {
				$issuerURI = $match[1];
			}
			if(stristr($match[0], 'ocsp')) {
				$ocspURI = $match[1];
			}
		}

		if(!isset($ocspURI)) {
			throw new NotFound(go()->t("No OCSP URI found", "legacy","smime"));
		}

		if(!isset($issuerURI)) {
			return go()->t("No issuer URI found", "legacy","smime");
		}

		//Get OSCP uri and Issuer uri

		//openssl x509 -in signer.pem -text
		//Authority Information Access:
		//                CA Issuers - URI:http://secure.globalsign.com/cacert/gspersonalsign1sha2g3ocsp.crt
		//                OCSP - URI:http://ocsp2.globalsign.com/gspersonalsign1sha2g3

		$issuerPemFile = false;
		if(!empty(\GO::config()->smime_root_cert_location)) {
			$issuerPemFile = $this->getIssuerPemFileFromLocal($publicCertFile);
		}

		if(!$issuerPemFile) {
			$issuerPemFile = $this->getIssuerPemFileFromURI($issuerURI);
		}

		//Do OCSP

		// The OCSP URI comes from the certificate, so openssl may not request it. It's sent with the HTTP client that only
		// connects to public addresses.
		$requestFile = File::tempFile('ocsp-request');
		$responseFile = File::tempFile('ocsp-response');
		try {
			$cmd = "openssl ocsp -no_nonce -issuer " . escapeshellarg($issuerPemFile->path()) . " -cert " . escapeshellarg($publicCertFile->path()) . " -reqout " . escapeshellarg($requestFile->path());
			go()->debug("Running: $cmd");
			exec($cmd, $requestOutput, $ret);
			if($ret != 0) {
				throw new \Exception( "OSCP request failed");
			}

			$response = self::httpClient()
				->setHeader('Content-Type', 'application/ocsp-request')
				->post($ocspURI, $requestFile->getContents());
			if($response['status'] != 200) {
				throw new \Exception( "OSCP request failed");
			}
			$responseFile->putContents($response['body']);

			$cmd = "openssl ocsp -issuer ". escapeshellarg($issuerPemFile->path()) ." -cert " . escapeshellarg($publicCertFile->path())." -respin ". escapeshellarg($responseFile->path()) ." -CAfile ". escapeshellarg($issuerPemFile->path());
			go()->debug("Running: $cmd");
			exec ($cmd, $output,$ret);
		} finally {
			$requestFile->delete();
			$responseFile->delete();
		}

		if($ret != 0) {
			throw new \Exception( "OSCP request failed");
		}

		//Response:
		//OSCP:	/tmp/groupoffice/1/15795372755e25d37b05b00: good
		//This Update: Jan 20 16:21:15 2020 GMT
		//Next Update: Jan 24 16:21:15 2020 GMT
		return stristr($output[0], 'good');
	}

	private function getIssuerPemFileFromLocal(File $cert) {
		exec ("openssl x509 -noout -in " . escapeshellarg($cert->path()) ." -issuer_hash", $output,$ret);
		if($ret != 0) {
			throw new \Exception( "OSCP request failed");
		}
		$hash = $output[0];

		$issuerPemFile = new File(\GO::config()->smime_root_cert_location . '/' . $hash . '.0');


		if(!$issuerPemFile->exists()) {
			\GO::debug("Local cert " . $issuerPemFile->path() ." does not exist.");
			return false;
		}

		\GO::debug("Checking local cert " . $issuerPemFile->path());

		return $issuerPemFile;
	}

	private function getIssuerPemFileFromURI($issuerURI) {

		$issuerDerFile = CoreFile::tempFile('der');
		$issuerPemFile = File::tempFile('issuer.pem');
		try {
			self::httpClient()->download($issuerURI, $issuerDerFile);
			if(!$issuerDerFile->exists() || !$issuerDerFile->getSize()) {
				throw new \Exception( "Failed to download issuer certificate");
			}

			//Convert DER to pem
			//openssl x509 -inform DER -in issuer.crt -out issuer.pem

			$cmd = "openssl x509 -inform DER -in ". escapeshellarg($issuerDerFile->getPath()) ." -out " .escapeshellarg($issuerPemFile->path());
			go()->debug("Running: $cmd");
			exec($cmd, $output, $ret);
		} finally {
			$issuerDerFile->delete();
		}

		if($ret != 0) {
			throw new \Exception( "Failed to convert issuer certificate");
		}

		if($ret != 0) {
			throw new \Exception( "OSCP request failed");
		}

		return $issuerPemFile;
	}

	/**
	 * HTTP client for the issuer and OCSP URI's of a certificate.
	 *
	 * Certificates can come from anyone, for example from a signed e-mail, so only public addresses may be requested.
	 *
	 * @return Client
	 */
	private static function httpClient(): Client {
		$client = new Client();
		$client->globalRangeOnly = true;
		$client->maxResponseSize = 1024 * 1024;
		$client->setOption(CURLOPT_TIMEOUT, 10);
		return $client;
	}

}
