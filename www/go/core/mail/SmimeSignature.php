<?php

namespace go\core\mail;

/**
 * The result of verifying a signed message, see {@see Smime::verify()}
 */
final class SmimeSignature
{
	/**
	 * @param bool $valid The signature matches the content and the certificate chains to a trusted root
	 * @param bool $intact The signature matches the content, whether the certificate is trusted or not
	 * @param string|null $certificate The certificate of the signer in PEM format, when the signature has it
	 * @param string|null $content The MIME entity that was signed, with its Content-* headers
	 * @param string $error The errors of OpenSSL when it isn't valid
	 */
	public function __construct(
		public readonly bool $valid,
		public readonly bool $intact,
		public readonly ?string $certificate,
		public readonly ?string $content,
		public readonly string $error = ''
	) {
	}

	/**
	 * The e-mail addresses of the signer's certificate, in lower case
	 *
	 * @return string[]
	 */
	public function getEmailAddresses(): array
	{
		return isset($this->certificate) ? Smime::certificateEmailAddresses($this->certificate) : [];
	}
}
