<?php

namespace go\core;

use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Counts the lines of code in GroupOffice that match a pattern, for tests that list the remaining uses of an old
 * API and may only shrink, like {@see \go\core\fs\BlobFindByIdTest}
 */
class SourceScanner
{
	/**
	 * Not scanned: other people's code, Z-Push, which isn't analysed, and built code
	 */
	const SKIP = ['/vendor/', '/node_modules/', '/z-push/', '/activesync/', '/dist/'];

	/**
	 * The "www" folder
	 */
	public static function www(): string
	{
		return dirname(__DIR__, 3) . '/www';
	}

	/**
	 * Count the lines of code, not comments, that match a pattern
	 *
	 * "modules" holds symbolic links to "promodules", which aren't followed: promodules is scanned itself.
	 *
	 * @param string $pattern Regular expression without delimiters, matched against one line
	 * @param string[] $skip Parts of paths relative to "www" to leave out, like "modules/files/"
	 * @param string[] $extensions The extensions of the files to scan
	 * @param string[] $dirs The folders in "www" to scan
	 * @return array<string, int> Path relative to "www" => number of lines
	 */
	public static function count(string $pattern, array $skip = [], array $extensions = ['php'], array $dirs = ['api', 'go', 'modules', 'promodules']): array
	{
		$www = self::www();
		$skip = array_merge(self::SKIP, array_map(fn($s) => '/' . $s, $skip));
		$found = [];
		foreach ($dirs as $dir) {
			if (!is_dir($www . '/' . $dir)) {
				continue;
			}
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($www . '/' . $dir, RecursiveDirectoryIterator::SKIP_DOTS));
			foreach ($files as $file) {
				/** @var \SplFileInfo $file */
				$path = substr($file->getPathname(), strlen($www) + 1);
				if (!in_array($file->getExtension(), $extensions) || self::skip('/' . $path, $skip)) {
					continue;
				}
				$count = preg_match_all('#^(?!\s*(//|\*|/\*)).*' . str_replace('#', '\#', $pattern) . '#m', file_get_contents($file->getPathname()));
				if ($count) {
					$found[$path] = $count;
				}
			}
		}
		ksort($found);

		return $found;
	}

	/**
	 * The lines that are new compared with a list
	 *
	 * @param array<string, int> $found See {@see count()}
	 * @param array<string, array{0: int, 1?: string}> $allowed Path => [number of lines, reason]
	 * @return string[] One message per file with more lines than allowed
	 */
	public static function more(array $found, array $allowed): array
	{
		$more = [];
		foreach ($found as $path => $count) {
			$max = $allowed[$path][0] ?? 0;
			if ($count > $max) {
				$more[] = "$path: $count, $max allowed";
			}
		}
		return $more;
	}

	/**
	 * The entries of a list that allow more lines than were found, so the list can shrink. Entries of folders that
	 * aren't there, like a module of another repository that isn't checked out, are left out.
	 *
	 * @param array<string, int> $found See {@see count()}
	 * @param array<string, array{0: int, 1?: string}> $allowed Path => [number of lines, reason]
	 * @return string[]
	 */
	public static function fewer(array $found, array $allowed): array
	{
		$fewer = [];
		foreach ($allowed as $path => [$max]) {
			$count = $found[$path] ?? 0;
			if ($count < $max && is_dir(self::www() . '/' . dirname($path))) {
				$fewer[] = "$path: $count, $max allowed";
			}
		}
		return $fewer;
	}

	private static function skip(string $path, array $skip): bool
	{
		foreach ($skip as $s) {
			if (str_contains($path, $s)) {
				return true;
			}
		}
		return false;
	}
}
