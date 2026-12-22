<?php

namespace go\modules\community\email\write;

use go\core\util\DateTime;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\Identity;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * A read notification (message disposition notification, RFC 8098) that tells the sender of a message that it was
 * displayed. It's sent only when the user chooses to, see {@see \go\modules\community\email\controller\Email::sendReadNotification()}.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8098.html
 */
final class ReadNotification
{
	/**
	 * The keyword of a message that was answered with a read notification, or that the user chose not to answer (RFC 9007)
	 */
	const KEYWORD = '$mdnsent';

	/**
	 * The most addresses that a notification is sent to: Disposition-Notification-To usually has one
	 */
	const MAX_RECIPIENTS = 5;

	/**
	 * The addresses that a message asks to send its read notification to, from its Disposition-Notification-To header
	 *
	 * @param array{name: ?string, email: string}[]|null $header The header in the form Addresses
	 * @return array{name: ?string, email: string}[] The valid addresses, none when it doesn't ask for one
	 */
	public static function recipients(?array $header): array
	{
		$valid = array_values(array_filter($header ?? [], fn(array $a) => is_string($a['email'] ?? null) && PHPMailer::validateAddress($a['email'])));
		return array_slice($valid, 0, self::MAX_RECIPIENTS);
	}

	/**
	 * The identity that the notification is sent from: the one that the message was sent to, else the default
	 *
	 * @param Identity[] $identities The identities of the account of the message
	 */
	public static function identity(Email $email, array $identities): ?Identity
	{
		$to = array_map(fn(array $a) => strtolower($a['email']), array_merge($email->getTo() ?? [], $email->getCc() ?? []));
		foreach ($identities as $identity) {
			if (in_array(strtolower($identity->getEmail()), $to, true)) {
				return $identity;
			}
		}
		foreach ($identities as $identity) {
			if ($identity->getIsDefault()) {
				return $identity;
			}
		}
		return $identities[0] ?? null;
	}

	/**
	 * The MIME source of the notification: a multipart/report with a text for people and the report for programs
	 *
	 * @param array{name: ?string, email: string}[] $recipients See {@see recipients()}
	 */
	public static function build(Email $email, Identity $identity, array $recipients, ?DateTime $displayedAt = null): string
	{
		$displayedAt ??= new DateTime();
		$subject = $email->subject;
		$text = sprintf(go()->t('Your message with subject "%s" was displayed at %s', 'legacy', 'email'), $subject, $displayedAt->toUserFormat(true));
		$boundary = 'report-' . bin2hex(random_bytes(12));
		$domain = substr(strrchr($identity->getEmail(), '@') ?: '@localhost', 1);
		$originalId = $email->getMessageId()[0] ?? null;

		$headers = [
			'Date: ' . $displayedAt->format(DATE_RFC2822),
			'From: ' . self::address(['name' => $identity->getName(), 'email' => $identity->getEmail()]),
			'To: ' . implode(', ', array_map(fn(array $a) => self::address($a), $recipients)),
			'Subject: ' . self::encode(sprintf(go()->t('Read: %s', 'legacy', 'email'), $subject)),
			'Message-ID: <' . bin2hex(random_bytes(16)) . '@' . $domain . '>',
		];
		if (isset($originalId)) {
			$headers[] = 'In-Reply-To: <' . self::clean($originalId) . '>';
			$headers[] = 'References: <' . self::clean($originalId) . '>';
		}
		$headers[] = 'Auto-Submitted: auto-replied';
		$headers[] = 'MIME-Version: 1.0';
		$headers[] = 'Content-Type: multipart/report; report-type=disposition-notification; boundary="' . $boundary . '"';

		$report = [
			'Reporting-UA: GroupOffice',
			'Final-Recipient: rfc822; ' . self::clean($identity->getEmail()),
		];
		if (isset($originalId)) {
			$report[] = 'Original-Message-ID: <' . self::clean($originalId) . '>';
		}
		$report[] = 'Disposition: manual-action/MDN-sent-manually; displayed';

		return implode("\r\n", $headers) . "\r\n\r\n"
			. "--$boundary\r\n"
			. "Content-Type: text/plain; charset=utf-8\r\n"
			. "Content-Transfer-Encoding: quoted-printable\r\n\r\n"
			. quoted_printable_encode(str_replace("\n", "\r\n", $text)) . "\r\n"
			. "--$boundary\r\n"
			. "Content-Type: message/disposition-notification\r\n\r\n"
			. implode("\r\n", $report) . "\r\n"
			. "--$boundary--\r\n";
	}

	/**
	 * @param array{name: ?string, email: string} $address
	 */
	private static function address(array $address): string
	{
		$email = '<' . self::clean($address['email']) . '>';
		$name = trim(self::clean((string) ($address['name'] ?? '')));
		if ($name === '') {
			return $email;
		}
		return (preg_match('/^[\x20-\x7e]*$/', $name) ? '"' . addcslashes($name, '"\\') . '"' : self::encode($name)) . ' ' . $email;
	}

	private static function encode(string $text): string
	{
		$text = self::clean($text);
		return preg_match('/^[\x20-\x7e]*$/', $text) ? $text : mb_encode_mimeheader($text, 'UTF-8', 'B', "\r\n");
	}

	/**
	 * Without line breaks, so a value can't add a header
	 */
	private static function clean(string $value): string
	{
		return str_replace(["\r", "\n", "\0"], ' ', $value);
	}
}
