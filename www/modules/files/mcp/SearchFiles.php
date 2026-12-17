<?php

namespace GO\Files\Mcp;

use GO\Files\Model\File;
use GO\Files\Model\Folder;
use go\core\model\Acl;
use go\core\util\StringUtil;
use go\modules\community\mcp\tool\ToolError;

/**
 * Search files and folders by the words in their name and path
 *
 * Matches in the name come first. Temporary files, in "tmp/", aren't searched.
 *
 * Uses the search index, like the search of the file browser. The index is only a cache, so every result is checked
 * again with the permissions of the user on the folder or file, see {@see FilesTool::folder()} and
 * {@see FilesTool::file()}.
 */
class SearchFiles extends FilesTool
{
	const MAX_LIMIT = 100;

	/**
	 * At most this many entries of the index are ranked and checked per type: the newest
	 */
	const MAX_SCAN = 1000;

	public function getName(): string
	{
		return 'files_search';
	}

	public function getTitle(): string
	{
		return 'Search files';
	}

	public function getDescription(): string
	{
		return 'Search folders and files by words in their name or path. A word matches the start of a word, so "inv" finds '
			. '"Invoice 2026.pdf", and all words must match. Matches in the name come before matches in the path. Searching for the name of a project or contact finds its folder '
			. 'and the files in it. With folderId only that folder and its subfolders are searched. Returns the folderId or '
			. 'fileId and the path of each match. List a folder with files_list and download a file with files_download. '
			. 'Files that were added outside GroupOffice, like on a network drive, are only found after their folder was '
			. 'listed.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'query' => ['type' => 'string', 'description' => 'Words to search for'],
				'folderId' => ['type' => 'string', 'description' => 'Only search in this folder and its subfolders'],
				'type' => ['type' => 'string', 'enum' => ['folder', 'file'], 'description' => 'Only search folders or files. Default: both.'],
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Folders and files to return of each. Default 25.']
			],
			'required' => ['query'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$this->checkKey();

		$text = $arguments['query'] ?? null;
		if (!is_string($text) || empty(StringUtil::splitTextKeywords($text, false))) {
			throw new ToolError('"query" must contain a word to search for');
		}
		$type = $arguments['type'] ?? null;
		if (isset($type) && !in_array($type, ['folder', 'file'], true)) {
			throw new ToolError('"type" must be "folder" or "file"');
		}
		$limit = min(self::MAX_LIMIT, max(1, (int) ($arguments['limit'] ?? 25)));

		$in = null;
		if (isset($arguments['folderId']) && $arguments['folderId'] !== '') {
			$in = self::folder($arguments['folderId']);
		}
		// Path of the folder IDs, to check that a result is in the folder. Index entries of files have it in "filter".
		$inIdPath = $in ? $in->getIdPath() . '/' : null;

		$result = [];
		try {
			if ($type !== 'file') {
				$result += $this->search(Folder::entityType()->getId(), $text, $inIdPath, $limit, 'folders',
					fn(int $id) => $this->checkFolder($id, $inIdPath));
			}
			if ($type !== 'folder') {
				$result += $this->search(File::entityType()->getId(), $text, $inIdPath, $limit, 'files',
					fn(int $id) => $this->checkFile($id));
			}
		} catch (ToolError $e) {
			throw $e;
		} catch (\Exception $e) {
			throw new ToolError('Could not search files: ' . $e->getMessage());
		}
		return $result;
	}

	/**
	 * Search the index for one type
	 *
	 * The newest {@see MAX_SCAN} entries are ranked with {@see rank()}, so a folder or file with the words in its name
	 * comes before one that only has them in its path. Then they are checked in that order until there are enough.
	 *
	 * @param callable(int): ?array $check Returns the result for the model, or null when it may not be returned
	 * @return array{folders?: array, files?: array, moreFolders?: bool, moreFiles?: bool}
	 */
	private function search(int $entityTypeId, string $text, ?string $inIdPath, int $limit, string $key, callable $check): array
	{
		$query = \go\core\model\Search::find(['id', 'entityId', 'name'])
			->where(['entityTypeId' => $entityTypeId])
			// Temporary files, like uploads and attachments, aren't documents of the user
			->andWhere('description', 'NOT LIKE', 'tmp/%')
			->filter(['text' => $text, 'permissionLevel' => Acl::LEVEL_READ])
			->orderBy(['modifiedAt' => 'DESC', 'id' => 'DESC'])
			->limit(self::MAX_SCAN + 1);
		if (isset($inIdPath) && $entityTypeId === File::entityType()->getId()) {
			// Only digits and slashes, so no wildcards to escape
			$query->andWhere('filter', 'LIKE', $inIdPath . '%');
		}

		$entries = [];
		foreach ($query as $entry) {
			$entries[] = ['entityId' => (int) $entry->entityId, 'rank' => self::rank((string) $entry->name, $text)];
		}
		// Not every entry was ranked: there may be more
		$more = count($entries) > self::MAX_SCAN;
		$entries = array_slice($entries, 0, self::MAX_SCAN);
		// Stable, so the newest comes first within a rank
		usort($entries, fn($a, $b) => $a['rank'] <=> $b['rank']);

		$found = [];
		foreach ($entries as $entry) {
			$item = $check($entry['entityId']);
			if (!$item) {
				continue;
			}
			if (count($found) === $limit) {
				$more = true;
				break;
			}
			$found[] = $item;
		}

		return [$key => $found, 'more' . ucfirst($key) => $more];
	}

	/**
	 * How well a name matches: 0 when it is the search text, with or without extension, 1 when every word of the search
	 * text starts a word of the name and 2 when the words are only in the path
	 */
	private static function rank(string $name, string $text): int
	{
		$name = mb_strtolower(trim($name));
		$text = mb_strtolower(trim($text));
		if ($name === $text || pathinfo($name, PATHINFO_FILENAME) === $text) {
			return 0;
		}
		$nameWords = StringUtil::splitTextKeywords($name);
		foreach (StringUtil::splitTextKeywords($text, false) as $word) {
			$match = false;
			foreach ($nameWords as $nameWord) {
				if (str_starts_with($nameWord, $word)) {
					$match = true;
					break;
				}
			}
			if (!$match) {
				return 2;
			}
		}
		return 1;
	}

	/**
	 * A folder of the index, when the user may read it and it's in the folder that is searched
	 */
	private function checkFolder(int $id, ?string $inIdPath): ?array
	{
		try {
			$folder = self::folder($id);
		} catch (ToolError $e) {
			return null;
		}
		if ($folder->path === 'tmp' || str_starts_with($folder->path, 'tmp/')) {
			return null;
		}
		if (isset($inIdPath)) {
			// Only the subfolders, not the folder itself
			$idPath = $folder->getIdPath() . '/';
			if ($idPath === $inIdPath || !str_starts_with($idPath, $inIdPath)) {
				return null;
			}
		}
		return self::folderToArray($folder);
	}

	/**
	 * A file of the index, when the user may read it
	 */
	private function checkFile(int $id): ?array
	{
		try {
			$file = self::file($id);
		} catch (ToolError $e) {
			return null;
		}
		if ($file->isTempFile()) {
			return null;
		}
		return self::fileToArray($file) + [
			'folderId' => (string) $file->folder_id,
			'path' => $file->folder->getVirtualPath() . '/' . $file->name
		];
	}
}
