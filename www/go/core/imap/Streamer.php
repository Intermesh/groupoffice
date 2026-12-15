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
	 * Base64 data of the last put() that didn't make a complete group of 4 characters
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
			'quoted-printable' => quoted_printable_decode($data),
			default => $data
		};

		return $this->write($decoded);
	}

	/**
	 * Decode base64 data, which may be cut off at any point, like in lines of any length
	 */
	private function decodeBase64(string $data): string {
		$data = $this->leftOver . trim($data);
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
	 * Write the base64 data that was left over
	 *
	 * @return string The decoded data when there is no file pointer, otherwise an empty string
	 */
	public function finish(): string {
		if ($this->leftOver === "") {
			return "";
		}
		$data = base64_decode($this->leftOver);
		$this->leftOver = "";
		return $this->write($data);
	}
}
