<?php

namespace go\core\mail;

/**
 * An e-mail account that {@see Mailer} can send through, with its SMTP settings
 *
 * Implemented by the e-mail account of the community/email module. The account of the old e-mail module
 * (GO\Email\Model\Account) is supported by the mailer as well.
 */
interface SendingAccount
{
	/**
	 * The ID in em_accounts, which OAuth2 sign-in is stored for
	 */
	public function getSendingAccountId(): int;

	public function getSmtpHost(): ?string;

	public function getSmtpPort(): int;

	/**
	 * "ssl", "tls" or "starttls" for STARTTLS, or empty for none
	 */
	public function getSmtpEncryption(): ?string;

	public function getSmtpAllowSelfSigned(): bool;

	public function getSmtpUsername(): ?string;

	public function decryptSmtpPassword(): string;

	/**
	 * Whether to send with the IMAP user name and password instead of the SMTP ones
	 */
	public function getForceSmtpLogin(): bool;

	/**
	 * The IMAP user name
	 */
	public function getUsername(): ?string;

	/**
	 * The IMAP password
	 */
	public function decryptPassword(): string;
}
