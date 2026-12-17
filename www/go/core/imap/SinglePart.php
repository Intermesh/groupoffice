<?php
namespace go\core\imap;

use go\core\util\StringUtil;
use Html2Text\Html2Text;


/**
 * SinglePart class
 *
 * A single part can be the html body or an attachment part
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class SinglePart extends Part {

	/**
	 * The fields of a part in the body structure, in their order
	 *
	 * eg. ("application" "pdf" NIL NIL NIL "base64" 7682 NIL ("attachment" ("filename" "order.pdf")) NIL NIL)
	 */
	private const FIELDS = [
		'type',
		'subtype',
		'params',
		'id',
		'description',
		'encoding',
		'size',
		'lines', // only if type = 'text'
		'md5',
		'disposition',
		'language',
		'location'
	];

	/**
	 * @param string $partNumber eg. "1" or "2.1"
	 * @param array $struct The parsed body structure of this part, see {@see Structure}
	 */
	public function __construct(Message $message, string $partNumber, array $struct) {
		$this->message = $message;
		$this->partNumber = $partNumber;

		$fields = self::FIELDS;
		$c = min(count($struct), count($fields));

		for ($i = 0; $i < $c; $i++) {
			$field = $fields[$i];

			switch ($field) {
				case 'size':
					$struct[$i] = (int) $struct[$i];

					//lines is only present if type = text
					if ($this->type !== 'text') {
						array_splice($fields, 7, 1);
						$c--;
					}
					break;

				case 'type':
				case 'subtype':
				case 'encoding':
					$struct[$i] = is_string($struct[$i]) ? strtolower($struct[$i]) : null;
					break;
			}

			if ($field == 'subtype' && $struct[$i] == 'rfc822') {
				// a message/rfc822 part also has the envelope and structure of the attached message. They are ignored.
				$c = 6;
			}

			$value = $this->parseValue($struct[$i]);
			if (($field == 'params' || $field == 'disposition') && !is_array($value)) {
				$value = null;
			}
			$this->$field = $value;
		}

		if (isset($this->id)) {
			$this->id = trim($this->id, '<> ');
		}
	}

	/**
	 * Turn a parameter list like ["charset", "utf-8"] into ['charset' => 'utf-8']
	 */
	private function parseValue(mixed $v): mixed {
		if (!is_array($v)) {
			return $v;
		}

		$value = [];
		for ($n = 0, $c = count($v); $n < $c; $n++) {
			$key = $v[$n++];

			if (is_array($key)) {
				$value = array_merge($value, $this->parseValue($key));
			} else if (is_string($key)) {
				$value[strtolower($key)] = isset($v[$n]) ? $this->parseValue($v[$n]) : null;
			}
		}

		return $value;
	}

	/**
	 * Get the data decoded
	 */
	public function getDataDecoded(): string {
		$data = (string) $this->getData();
		return match (strtolower((string) $this->encoding)) {
			'base64' => base64_decode($data),
			'quoted-printable' => quoted_printable_decode($data),
			default => $data
		};
	}

	/**
	 * Get the text in UTF-8 with LF line breaks, decoded and converted from the charset of the part
	 */
	public function getText(): string {
		$body = StringUtil::cleanUtf8($this->getDataDecoded(), $this->params['charset'] ?? null);
		return (string) StringUtil::normalizeCrlf($body, "\n");
	}

	/**
	 * Get the part as HTML
	 *
	 * @return string|false False when the part isn't text or an image
	 */
	public function toHtml(): string|false {
		if ($this->type == 'text') {
			$body = $this->getText();
			if ($this->subtype == 'plain') {
				$body = StringUtil::textToHtml($body);
			}
		} else if ($this->type == 'image') {
			$body = '<img src="cid:' . $this->id . '" />';
		} else {
			return false;
		}
		return '<div class="part part-' . $this->partNumber . '">' . $body . '</div>';
	}

	/**
	 * Get the part as plain text
	 *
	 * @return string|false False when the part isn't text
	 */
	public function toText(): string|false {
		if ($this->type != 'text') {
			return false;
		}
		$body = $this->getText();
		if ($this->subtype == 'plain') {
			return $body;
		}
		return (new Html2Text($body))->getText();
	}
}
