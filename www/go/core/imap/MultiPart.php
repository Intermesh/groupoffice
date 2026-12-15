<?php

namespace go\core\imap;


/**
 * MultiPart class
 *
 * A multipart contains a text and html part for example
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class MultiPart extends Part {
	/**
	 * The sub parts of this part
	 *
	 * @var Part[]
	 */
	public array $parts = [];

	/**
	 * @param string $partNumber Part number of this part, eg. "" for the message or "2" for its second part
	 * @param array $struct The parsed body structure of this part, see {@see Structure}
	 */
	public function __construct(Message $message, string $partNumber, array $struct) {
		$this->message = $message;

		// the sub parts are numbered from this part's number, eg. 2.1 and 2.2
		$this->partNumber = $partNumber === "" ? "" : $partNumber . ".0";
		$subPartNumber = $partNumber === "" ? "0" : $this->partNumber;

		$part = null;
		while (($part = array_shift($struct)) !== null && is_array($part)) {
			$subPartNumber = $this->incrementPartNumber($subPartNumber);

			$this->parts[] = is_array($part[0])
				? new MultiPart($message, $subPartNumber, $part)
				: new SinglePart($message, $subPartNumber, $part);
		}

		$this->subtype = isset($part) ? strtolower($part) : null;
		$params = array_shift($struct);
		$this->params = is_array($params) ? self::parseParams($params) : null;
	}

	/**
	 * Turn a parameter list like ["boundary", "abc"] into ['boundary' => 'abc']
	 */
	private static function parseParams(array $list): array {
		$params = [];
		for ($i = 0, $c = count($list); $i + 1 < $c; $i += 2) {
			if (is_string($list[$i])) {
				$params[strtolower($list[$i])] = $list[$i + 1] === 'NIL' ? null : $list[$i + 1];
			}
		}
		return $params;
	}

}
