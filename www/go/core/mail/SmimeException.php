<?php

namespace go\core\mail;

/**
 * An S/MIME operation failed, see {@see Smime}
 *
 * The code tells why, so a caller can ask for the password again or tell that the message isn't for this certificate.
 */
class SmimeException extends \Exception
{
	/**
	 * The password of the PKCS#12 file is wrong
	 */
	const WRONG_PASSWORD = 1;

	/**
	 * The data isn't a PKCS#12 file, certificate or S/MIME message that can be read
	 */
	const INVALID_DATA = 2;

	/**
	 * The message wasn't encrypted for the certificate
	 */
	const NOT_FOR_CERTIFICATE = 3;

	/**
	 * Signing, encrypting or decrypting failed for another reason
	 */
	const FAILED = 4;
}
