<?php

namespace go\modules\community\email\write;

use go\core\imap\BodyParts;
use go\core\imap\SinglePart;
use go\core\imap\SourceMessage;
use go\core\jmap\exception\InvalidArguments;

/**
 * Makes the source of a message without its attachments, like "Delete all attachments" of the old e-mail module
 *
 * The attachments are the ones that the client shows ("attachments" of RFC 8621 except images in the text, see
 * MessageBody.ts of the GOUI client). Each one is replaced by a short text part saying that it was deleted. All other
 * parts and the headers stay as they are, byte for byte, so the copy is in the same thread: the old module made a new
 * message with only the From, To, Cc, Subject and Date.
 *
 * A signed or encrypted message isn't changed: deleting would break the signature.
 */
final class AttachmentRemover
{
	private const PROTECTED_TYPES = ['multipart/signed', 'multipart/encrypted', 'application/pkcs7-mime', 'application/x-pkcs7-mime'];

	/** @var array<string, string> The note by the part number of the attachment */
	private array $notes = [];
	private string $eol;

	/**
	 * @param string $source The MIME source of the message
	 * @return array{string, int} The new source and the number of attachments that were deleted. The source is the same
	 *   when there were none.
	 * @throws InvalidArguments When the message is signed or encrypted
	 * @throws \Exception When the source can't be read
	 */
	public static function remove(string $source): array
	{
		$remover = new self();
		$parts = BodyParts::fromMessage(new SourceMessage($source));
		if (!$parts) {
			return [$source, 0];
		}
		if (in_array(strtolower($parts->root->getContentType()), self::PROTECTED_TYPES, true)) {
			throw new InvalidArguments(go()->t("Attachments can't be deleted from a signed or encrypted message", "community", "email"));
		}

		foreach ($parts->attachments as $part) {
			// an image in the text, as the client shows it
			if (!empty($part->id) && BodyParts::dispositionType($part) !== 'attachment') {
				continue;
			}
			$remover->notes[$part->partNumber] = str_replace('{name}', self::nameOf($part),
				go()->t('The attachment "{name}" was deleted.', "community", "email"));
		}
		if (!$remover->notes) {
			return [$source, 0];
		}

		$remover->eol = str_contains($source, "\r\n") ? "\r\n" : "\n";
		return [$remover->rewrite($source, '', true), count($remover->notes)];
	}

	private static function nameOf(SinglePart $part): string
	{
		$name = $part->getFilename();
		return $name !== null && $name !== '' ? $name : $part->getContentType();
	}

	/**
	 * A part with the attachments in it replaced
	 *
	 * The part numbers are those of IMAP, as {@see SourceMessage} gives them: the parts of a multipart message are "1",
	 * "2", their parts "2.1" and so on, and a message that isn't multipart is part "1". An attached message is one part.
	 *
	 * @param string $entity The headers and body of the part
	 * @param string $number The part number, "" for the message
	 */
	private function rewrite(string $entity, string $number, bool $isMessage): string
	{
		if (preg_match("/^(.*?)(\r?\n\r?\n)(.*)\z/s", $entity, $match)) {
			[, $headers, $separator, $body] = $match;
		} else {
			[$headers, $separator, $body] = [$entity, '', ''];
		}

		[$type, $boundary] = self::contentType($headers);
		if (!str_starts_with($type, 'multipart/') || $boundary === null) {
			$leafNumber = $isMessage ? '1' : $number;
			return isset($this->notes[$leafNumber]) ? $this->note($headers, $this->notes[$leafNumber]) : $entity;
		}

		return $headers . $separator . $this->rewriteMultipart($body, $boundary, $number);
	}

	/**
	 * The body of a multipart part, with its parts rewritten. The preamble, the delimiters and the epilogue stay.
	 */
	private function rewriteMultipart(string $body, string $boundary, string $number): string
	{
		// a delimiter line, with or without "--" at the end of the last one
		if (!preg_match_all('/^--' . preg_quote($boundary, '/') . '(--)?[ \t]*\r?$/m', $body, $delimiters, PREG_OFFSET_CAPTURE | PREG_SET_ORDER)) {
			return $body;
		}

		$out = substr($body, 0, $delimiters[0][0][1]);
		$i = 0;
		foreach ($delimiters as $k => $delimiter) {
			$start = $delimiter[0][1];
			$end = $start + strlen($delimiter[0][0]);
			$out .= $delimiter[0][0];
			if (!empty($delimiter[1][0])) {
				return $out . substr($body, $end);
			}

			// the line break after the delimiter
			$lineBreak = ($body[$end] ?? '') === "\n" ? "\n" : '';
			$contentStart = $end + strlen($lineBreak);
			$contentEnd = isset($delimiters[$k + 1]) ? $delimiters[$k + 1][0][1] : strlen($body);
			$content = substr($body, $contentStart, $contentEnd - $contentStart);

			// the line break before the next delimiter belongs to the delimiter
			$trailing = '';
			if (isset($delimiters[$k + 1])) {
				$trailing = str_ends_with($content, "\r\n") ? "\r\n" : (str_ends_with($content, "\n") ? "\n" : '');
				$content = substr($content, 0, strlen($content) - strlen($trailing));
			}

			$i++;
			$out .= $lineBreak . $this->rewrite($content, ($number === '' ? '' : $number . '.') . $i, false) . $trailing;
		}
		return $out;
	}

	/**
	 * A text part with the note, instead of an attachment. The headers of the part that aren't about its content stay,
	 * like the From and Subject of a message that is only an attachment.
	 */
	private function note(string $headers, string $note): string
	{
		$fields = $headers === '' ? [] : preg_split("/\r?\n(?![ \t])/", $headers);
		$fields = array_values(array_filter($fields, fn(string $field) => !preg_match('/^content-/i', $field)));
		$fields[] = 'Content-Type: text/plain; charset=UTF-8';
		$fields[] = 'Content-Transfer-Encoding: base64';
		$fields[] = 'Content-Disposition: inline';

		return implode($this->eol, $fields) . $this->eol . $this->eol . rtrim(chunk_split(base64_encode($note), 76, $this->eol));
	}

	/**
	 * @return array{string, ?string} The content type in lower case, "text/plain" when there is none, and the boundary
	 */
	private static function contentType(string $headers): array
	{
		$unfolded = preg_replace("/\r?\n[ \t]+/", ' ', $headers);
		if (!preg_match('/^content-type:[ \t]*([^;\s]+)(.*)$/im', $unfolded, $match)) {
			return ['text/plain', null];
		}
		$boundary = preg_match('/;\s*boundary\s*=\s*(?:"([^"]*)"|([^;\s]+))/i', $match[2], $param)
			? ($param[2] ?? '') !== '' ? $param[2] : $param[1]
			: null;
		return [strtolower($match[1]), $boundary === '' ? null : $boundary];
	}
}
