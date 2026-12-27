<?php

namespace go\core\imap;

use go\core\data\Model;
use go\core\http\Response;
use go\core\mail\Util;
use InvalidArgumentException;

/**
 * Abstract Part class
 *
 * Base class for a single and multipart of a MIME message
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
abstract class Part extends Model {

	/**
	 * IMAP part number.
	 *
	 * eg. "1" in a single part or "1.1" in multipart messages
	 */
	public string $partNumber = "";

	/**
	 * Type of the part.
	 *
	 * eg. "text", "image", "multipart"
	 */
	public string $type = 'multipart';

	/**
	 * Content ID
	 */
	public ?string $id = null;

	/**
	 * Subtype
	 *
	 * eg. "plain", "html", "jpeg", "mixed"
	 */
	public ?string $subtype = null;

	/**
	 * Extra parameters, eg. ['charset' => 'utf-8']
	 */
	public ?array $params = null;

	public ?string $description = null;

	/**
	 * Encoding type
	 *
	 * eg. base64 or quoted-printable
	 */
	public ?string $encoding = null;

	/**
	 * Size in bytes
	 */
	public ?int $size = null;

	public ?string $lines = null;

	public ?string $md5 = null;

	/**
	 * Disposition
	 *
	 * eg. ['attachment' => ['filename' => 'Doc.pdf']]
	 */
	public ?array $disposition = null;

	public string|array|null $language = null;

	public ?string $location = null;

	/**
	 * The message this part belongs to
	 */
	public Message $message;

	/**
	 * Increments the last number of a part number
	 *
	 * eg. 1.1 becomes 1.2 and "" becomes 1
	 */
	protected function incrementPartNumber(string $partNumber): string {
		$parts = explode('.', $partNumber);
		$last = count($parts) - 1;
		$parts[$last] = (string) ((int) $parts[$last] + 1);
		return implode('.', $parts);
	}

	/**
	 * Get the data of this part
	 *
	 * @param bool $peek Don't mark message as read
	 * @return string|bool|null The data, true if a streamer is given, or null when the server returned no data
	 */
	public function getData(bool $peek = true, ?Streamer $streamer = null): string|bool|null {
		return $this->message->fetchPartData($this->partNumber, $peek, $streamer);
	}

	/**
	 * Get the filename from the content disposition or the name parameter
	 */
	public function getFilename(): ?string {

		if (is_array($this->disposition)) {
			$dispositionType = key($this->disposition);

			if ($dispositionType && !empty($this->disposition[$dispositionType]['filename'])) {
				return Util::mimeHeaderDecode($this->disposition[$dispositionType]['filename']);
			}
		}

		if (!empty($this->params['name'])) {
			return Util::mimeHeaderDecode($this->params['name']);
		}

		return null;
	}

	public function getContentType(): string {
		return $this->type . '/' . $this->subtype;
	}

	/**
	 * Stream the decoded data to a file pointer
	 *
	 * @param resource|null $filePointer When none is given the data is sent to the browser with headers
	 */
	public function output($filePointer = null): void {
		$sendHeaders = !isset($filePointer);
		if ($sendHeaders) {
			$filePointer = fopen("php://output", 'w');
		}

		if (!is_resource($filePointer)) {
			throw new InvalidArgumentException("Invalid file pointer given");
		}

		if ($sendHeaders) {
			header('Content-Type: ' . $this->getContentType());
			header('Content-Disposition: ' . Response::contentDisposition('inline', (string) $this->getFilename()));
			// The content type comes from the sender. Without these an HTML or SVG part would run scripts in the
			// session of the user.
			foreach (Response::fileSecurityHeaders($this->getContentType(), true) as $name => $value) {
				header($name . ': ' . $value);
			}
		}

		$this->getData(true, new Streamer($filePointer, $this->encoding));
	}
}
