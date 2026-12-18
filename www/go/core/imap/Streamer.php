<?php
namespace go\core\imap;

/**
 * IMAP Data streamer
 *
 * Can be used to stream attachments straight to the browser or a file in a
 * memory efficient way.
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Streamer {

	private string $encoding;

	/**
	 * Data of the last put() that can't be decoded yet: base64 that doesn't make a complete group of 4 characters, or
	 * quoted-printable after the last line break
	 */
	private string $leftOver = "";

	/**
	 * @param resource|null $filePointer Writable stream, or null to return the decoded data from {@see put()}
	 * @param string|null $encoding "base64", "quoted-printable" or null for data that isn't encoded
	 */
	public function __construct(private $filePointer, ?string $encoding = null) {
		$this->encoding = strtolower((string) $encoding);
	}

	/**
	 * Decode data and write it to the file pointer
	 *
	 * @return string The decoded data when there is no file pointer, otherwise an empty string
	 */
	public function put(string $data): string {
		$decoded = match ($this->encoding) {
			'base64' => $this->decodeBase64($data),
			'quoted-printable' => $this->decodeQuotedPrintable($data),
			default => $data
		};

		return $this->write($decoded);
	}

	/**
	 * Decode quoted-printable data up to the last line break, because an escape like =C3 or a soft line break may be
	 * cut off at the end
	 */
	private function decodeQuotedPrintable(string $data): string {
		$data = $this->leftOver . $data;
		$end = strrpos($data, "\n");
		if ($end === false) {
			$this->leftOver = $data;
			return "";
		}
		$this->leftOver = substr($data, $end + 1);
		return quoted_printable_decode(substr($data, 0, $end + 1));
	}

	/**
	 * Decode base64 data, which may be cut off at any point and contain line breaks
	 */
	private function decodeBase64(string $data): string {
		$data = $this->leftOver . preg_replace('/\s+/', '', $data);
		$cutPoint = strlen($data) - strlen($data) % 4;
		$this->leftOver = substr($data, $cutPoint);
		return base64_decode(substr($data, 0, $cutPoint));
	}

	private function write(string $data): string {
		if (!$this->filePointer) {
			return $data;
		}
		fputs($this->filePointer, $data);
		return "";
	}

	/**
	 * Write the data that was left over
	 *
	 * @return string The decoded data when there is no file pointer, otherwise an empty string
	 */
	public function finish(): string {
		if ($this->leftOver === "") {
			return "";
		}
		$data = $this->encoding === 'base64' ? base64_decode($this->leftOver) : quoted_printable_decode($this->leftOver);
		$this->leftOver = "";
		return $this->write($data);
	}
}
