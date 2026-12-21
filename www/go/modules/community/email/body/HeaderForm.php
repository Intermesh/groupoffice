<?php

namespace go\modules\community\email\body;

use go\core\imap\Message;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\AddressList;
use go\core\mail\Util;

/**
 * The properties header:{name}[:{form}][:all] of Email/get (RFC 8621 section 4.1.3), read from the message on the
 * IMAP server
 *
 * The forms Raw, Text and Addresses are supported. The form asMessageIds of the headers in the index is read from the
 * index instead, see {@see \go\modules\community\email\model\Email::idHeaderType()}.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-4.1.3
 */
final class HeaderForm
{
	const FORMS = ['asRaw', 'asText', 'asAddresses'];

	private function __construct(public readonly string $name, public readonly string $form, public readonly bool $all)
	{
	}

	/**
	 * The header form of a property
	 *
	 * @return self|null Null for another property, or for the form asMessageIds
	 * @throws InvalidArguments For a header property with an unknown form
	 */
	public static function parse(string $property): ?self
	{
		if (!str_starts_with($property, 'header:')) {
			return null;
		}
		$parts = explode(':', substr($property, 7));
		$name = array_shift($parts);
		$all = end($parts) === 'all';
		if ($all) {
			array_pop($parts);
		}
		$form = $parts ? array_shift($parts) : 'asRaw';
		if ($form === 'asMessageIds' && !$parts) {
			return null;
		}
		// a field name is printable ASCII without the colon (RFC 5322)
		if ($parts || !preg_match('/^[!-9;-~]+$/', $name) || !in_array($form, self::FORMS, true)) {
			throw new InvalidArguments("Unsupported header property " . $property . ": the forms are " . implode(", ", self::FORMS) .
				" and asMessageIds of the headers in the index");
		}
		return new self($name, $form, $all);
	}

	/**
	 * The value of the header in a message: of the last field with the name, or of all of them with :all
	 *
	 * @return mixed Null when the message doesn't have the field, or an empty array with :all
	 * @throws \Exception
	 */
	public function read(Message $message): mixed
	{
		$values = array_map(fn(string $raw) => $this->format($raw), $message->getHeaderValues($this->name));
		if ($this->all) {
			return $values;
		}
		return $values ? end($values) : null;
	}

	/**
	 * A raw value in the form
	 */
	public function format(string $raw): mixed
	{
		if ($this->form === 'asRaw') {
			return $raw;
		}
		// unfold the lines
		$unfolded = preg_replace('/\r?\n(?=[ \t])/', '', $raw);
		if ($this->form === 'asText') {
			return trim(Util::mimeHeaderDecode($unfolded));
		}

		$addresses = [];
		try {
			foreach ((new AddressList($unfolded))->toArray() as $address) {
				$name = $address->getName();
				$addresses[] = ['name' => isset($name) && $name !== '' ? $name : null, 'email' => $address->getEmail()];
			}
		} catch (\Exception) {
			// what can't be parsed has no addresses
		}
		return $addresses;
	}
}
