<?php

namespace go\modules\community\documentserver\agent;

/**
 * Names the AI assistant as author of the tracked changes it made in a docx file
 *
 * The Document Builder of Euro-Office can't make tracked changes with an author, so the assistant's changes have none.
 * This adds the author to the tracked changes without one that were made after the job started. Changes of people
 * keep their author.
 */
final class RevisionAuthors
{
	private const NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

	/**
	 * Elements of tracked changes that have an author
	 */
	private const ELEMENTS = ['ins', 'del', 'moveFrom', 'moveTo', 'rPrChange', 'pPrChange', 'sectPrChange', 'tblPrChange',
		'tblGridChange', 'trPrChange', 'tcPrChange', 'numberingChange', 'cellIns', 'cellDel', 'cellMerge'];

	/**
	 * Parts of the document that can contain tracked changes
	 */
	private const PARTS = '#^word/(document|header\d+|footer\d+|footnotes|endnotes|comments)\.xml$#';

	/**
	 * Add an author to the tracked changes without one
	 *
	 * @param string $path The docx file, which is changed
	 * @param string $author The name of the assistant
	 * @param \DateTimeInterface $since Only changes made after this time. Changes without a time are included.
	 * @return int The number of changes that got the author
	 * @throws \RuntimeException When the file isn't a docx file that can be read
	 */
	public static function stamp(string $path, string $author, \DateTimeInterface $since): int
	{
		$zip = new \ZipArchive();
		if ($zip->open($path) !== true) {
			throw new \RuntimeException('The document isn\'t a docx file');
		}

		$count = 0;
		try {
			for ($i = 0; $i < $zip->numFiles; $i++) {
				$name = $zip->getNameIndex($i);
				if ($name === false || !preg_match(self::PARTS, $name)) {
					continue;
				}
				$xml = $zip->getFromIndex($i);
				if ($xml === false) {
					throw new \RuntimeException('Part ' . $name . ' of the document can\'t be read');
				}

				$changed = self::stampPart($xml, $author, $since);
				if ($changed) {
					[$xml, $n] = $changed;
					$count += $n;
					$zip->addFromString($name, $xml);
				}
			}
		} finally {
			$zip->close();
		}

		return $count;
	}

	/**
	 * @return array{0: string, 1: int}|null The changed XML and the number of changes, null when nothing changed
	 */
	private static function stampPart(string $xml, string $author, \DateTimeInterface $since): ?array
	{
		if (!str_contains($xml, 'Change') && !str_contains($xml, ':ins') && !str_contains($xml, ':del') && !str_contains($xml, ':move') && !str_contains($xml, ':cell')) {
			return null;
		}

		$dom = new \DOMDocument();
		// Collect the errors instead of the warnings that the error handler turns into exceptions
		$internalErrors = libxml_use_internal_errors(true);
		try {
			// No network access. External entities aren't loaded by PHP 8.
			$loaded = $dom->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE);
			libxml_clear_errors();
		} finally {
			libxml_use_internal_errors($internalErrors);
		}
		if (!$loaded) {
			throw new \RuntimeException('The document contains invalid XML');
		}

		$count = 0;
		foreach (self::ELEMENTS as $element) {
			foreach ($dom->getElementsByTagNameNS(self::NS, $element) as $node) {
				/** @var \DOMElement $node */
				if ($node->getAttributeNS(self::NS, 'author') !== '' || !self::isSince($node->getAttributeNS(self::NS, 'date'), $since)) {
					continue;
				}
				$node->setAttributeNS(self::NS, 'w:author', $author);
				$count++;
			}
		}

		if ($count === 0) {
			return null;
		}
		$result = $dom->saveXML();
		if ($result === false) {
			throw new \RuntimeException('The document can\'t be saved');
		}
		return [$result, $count];
	}

	private static function isSince(string $date, \DateTimeInterface $since): bool
	{
		if ($date === '') {
			return true;
		}
		try {
			return new \DateTimeImmutable($date) >= $since;
		} catch (\Exception $e) {
			return false;
		}
	}
}
