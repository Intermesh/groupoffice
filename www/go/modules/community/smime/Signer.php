<?php

namespace go\modules\community\smime;

use go\core\imap\SourceMessage;
use go\core\jmap\SetError;
use go\core\mail\Address;
use go\core\mail\Smime;
use go\core\mail\SmimeException;
use go\modules\community\email\write\OutgoingMessage;
use go\modules\community\smime\model\SmimeCertificate;
use go\modules\community\smime\model\SmimePublicCertificate;

/**
 * Signs and encrypts messages that are sent, when the submission asks for it
 *
 * EmailSubmission/set create takes the property "smime": {"sign": bool, "encrypt": bool}. Signing uses the newest valid
 * certificate of the account, with the password in the session ({@see Passwords}). Encrypting needs the public
 * certificate of every recipient ({@see SmimePublicCertificate}) and adds the sender's own, so the sent copy can be read.
 *
 * The errors are SetErrors of the submission: "smimePasswordRequired" (the client asks for the password, see
 * SmimeCertificate/unlock, and tries again), "smimeNoCertificate" and "smimeCertificateMissing".
 */
final class Signer
{
	/**
	 * The property of the submission
	 */
	const PROPERTY = 'smime';

	/**
	 * A recipient has no public certificate
	 */
	const CERTIFICATE_MISSING = 'smimeCertificateMissing';

	/**
	 * Listener of {@see \go\modules\community\email\model\EmailSubmission::EVENT_BEFORE_SEND}
	 *
	 * @throws \go\modules\community\email\write\UnsendableMessage
	 */
	public static function onBeforeSend(OutgoingMessage $message): void
	{
		$options = $message->takeProperty(self::PROPERTY);
		if ($options === null) {
			return;
		}
		if (!is_array($options) || array_diff(array_keys($options), ['sign', 'encrypt'])
			|| array_filter($options, fn($value) => !is_bool($value))) {
			$message->refuse(new SetError('invalidProperties', 'smime must be {"sign": boolean, "encrypt": boolean}', [self::PROPERTY]));
			return;
		}
		$sign = $options['sign'] ?? false;
		$encrypt = $options['encrypt'] ?? false;
		if (!$sign && !$encrypt) {
			return;
		}

		$accountId = (int) $message->account->id;
		$certificate = SmimeCertificate::findValid($accountId)[0] ?? null;
		if (!$certificate) {
			$message->refuse(new SetError(SmimeReader::NO_CERTIFICATE, go()->t("The account has no valid certificate"), [self::PROPERTY]));
			return;
		}
		$password = Passwords::get($accountId);
		try {
			$keys = isset($password) ? $certificate->read($password) : null;
		} catch (SmimeException $e) {
			if ($e->getCode() !== SmimeException::WRONG_PASSWORD) {
				throw $e;
			}
			// changed since it was entered
			Passwords::forget($accountId);
			$keys = null;
		}
		if (!$keys) {
			$message->refuse(new SetError(SmimeReader::PASSWORD_REQUIRED, go()->t("Enter the password of your certificate"), [self::PROPERTY]));
			return;
		}

		$certificates = [];
		if ($encrypt) {
			$recipients = self::recipients($message->getDraftSource());
			$certificates = SmimePublicCertificate::findCertificates($recipients);
			$missing = array_values(array_diff($recipients, array_keys($certificates)));
			if ($missing) {
				$text = go()->t("The message can't be encrypted, because there's no certificate of {addresses}. Open a signed message of them to add it.");
				$message->refuse(new SetError(self::CERTIFICATE_MISSING, str_replace('{addresses}', implode(', ', $missing), $text), [self::PROPERTY]));
				return;
			}
		}

		$source = $message->getSource();
		if ($sign) {
			$source = Smime::sign($source, $keys['cert'], $keys['pkey'], '', $keys['extracerts'] ?? []);
		}
		if ($encrypt) {
			$source = Smime::encrypt($source, array_merge(array_values($certificates), [$keys['cert']]));
		}
		$message->setSource($source);
	}

	/**
	 * The addresses of the To, Cc and Bcc recipients, in lower case
	 *
	 * @return string[]
	 */
	private static function recipients(string $source): array
	{
		[$header] = Smime::splitMessage($source);
		$parsed = new SourceMessage($header . "\r\n\r\n");
		$addresses = [];
		foreach (array_merge($parsed->to, $parsed->cc, $parsed->bcc) as $address) {
			if ($address instanceof Address) {
				$addresses[] = strtolower($address->getEmail());
			}
		}
		return array_values(array_unique($addresses));
	}
}
