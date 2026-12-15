<?php

namespace go\core\imap;

use Closure;
use go\core\data\Model;

/**
 * Message body structure
 *
 * Reads the structure and turns it into SinglePart and MultiPart objects
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Structure extends Model {

	/**
	 * The parts of the structure.
	 *
	 * Parts can have sub parts too.
	 *
	 * @var Part[]
	 */
	private array $parts = [];

	/**
	 * @param Message $message The IMAP message it belongs to
	 * @param string $structureString A FETCH response with the BODYSTRUCTURE
	 */
	public function __construct(private Message $message, string $structureString) {
		$startpos = (int) strpos($structureString, "BODYSTRUCTURE");
		$endpos = strpos($structureString, ' BODY[');
		if (!$endpos) {
			$cutString = substr($structureString, $startpos + 14);
		} else {
			$cutString = substr($structureString, $startpos + 14, $endpos - $startpos + 13);
		}
		$struct = $this->parseStructure($cutString);

		$this->parts[] = is_array($struct[0])
			? new MultiPart($message, "", $struct)
			: new SinglePart($message, "1", $struct);
	}

	/**
	 * The parts of the structure.
	 *
	 * Parts can have sub parts too.
	 *
	 * @return Part[]
	 */
	public function getParts(): array {
		return $this->parts;
	}

	public function toArray(?array $properties = null): array
	{
		return array_map(fn(Part $part) => $part->toArray(), $this->parts);
	}

	/**
	 * Parse a parenthesized list of the body structure into nested arrays of strings
	 */
	private function parseStructure(string $structStr): array {

		$structStr = trim($structStr);

		//cut off the outer parenthesis
		$structStr = substr($structStr, 1, -1);

		//makes parsing easier
		$structStr = str_replace(')(', ') (', $structStr);

		//I encountered ""Textual alternative to HTML part""
		//so replace these double quotes
		$structStr = preg_replace('/ ""(\w)/', ' "$1', $structStr);
		$structStr = preg_replace('/(\w)"" /', '$1" ', $structStr);

		$tokens = [];
		$inQuotes = false;
		$subLevel = 0;
		$buffer = '';

		foreach (str_split($structStr) as $char) {
			switch ($char) {
				case '"':
					$inQuotes = !$inQuotes;
					if ($subLevel != 0) {
						$buffer .= $char;
					}
					break;

				case '(':
					if (!$inQuotes) {
						$subLevel++;
					}
					$buffer .= $char;
					break;

				case ')':
					if (!$inQuotes) {
						$subLevel--;
					}
					$buffer .= $char;
					break;

				case ' ':
					if ($subLevel == 0 && !$inQuotes) {
						$tokens[] = $buffer;
						$buffer = "";
					} else {
						$buffer .= $char;
					}
					break;

				default:
					$buffer .= $char;
					break;
			}
		}

		$tokens[] = $buffer;

		foreach ($tokens as $i => $token) {
			if (str_starts_with($token, '(')) {
				$tokens[$i] = $this->parseStructure($token);
			}
		}

		return $tokens;
	}

	/**
	 * Check if the message has an alternative body, like a text and an html version
	 *
	 * @param Part[]|null $parts Used internally for recursion
	 */
	public function hasAlternativeBody(?array $parts = null): bool {
		foreach ($parts ?? $this->parts as $part) {
			if ($part instanceof SinglePart) {
				return false;
			}
			if ($part->subtype == 'alternative') {
				return true;
			}
			return $part instanceof MultiPart && $this->hasAlternativeBody($part->parts);
		}
		return false;
	}

	/**
	 * Get part by number
	 */
	public function getPart(string $partNumber): Part|false {
		return $this->findParts(['partNumber' => $partNumber])[0] ?? false;
	}

	/**
	 * Find parts with the given property values
	 *
	 * @param array $props Key value of part properties that must match
	 * @param Part[]|null $parts Used internally for recursion
	 * @return Part[]
	 */
	public function findParts(array $props, ?array $parts = null): array {
		return $this->findPartsBy(function (Part $part) use ($props) {
			foreach ($props as $name => $value) {
				if (!isset($part->$name) || $part->$name != $value) {
					return false;
				}
			}
			return true;
		}, $parts);
	}

	/**
	 * Find parts for which a function returns true
	 *
	 * @param Closure $fn Function that is called with the part
	 * @param Part[]|null $parts Used internally for recursion
	 * @return Part[]
	 */
	public function findPartsBy(Closure $fn, ?array $parts = null): array {
		$results = [];
		foreach ($parts ?? $this->parts as $part) {
			if ($fn($part)) {
				$results[] = $part;
			}
			if ($part instanceof MultiPart) {
				$results = array_merge($results, $this->findPartsBy($fn, $part->parts));
			}
		}
		return $results;
	}

}
