<?php

namespace GO\Files\Mcp;

use GO\Files\Model\File;
use GO\Files\Model\Folder;
use go\core\model\Acl;
use go\core\util\StringUtil;
use go\modules\business\mcp\tool\ToolError;

/**
 * Search files and folders by the words in their name and path
 *
 * Uses the search index, like the search of the file browser. The index is only a cache, so every result is checked
 * again with the permissions of the user on the folder or file, see {@see FilesTool::folder()} and
 * {@see FilesTool::file()}.
 */
class SearchFiles extends FilesTool
{
	const MAX_LIMIT = 100;

	/**
	 * At most this many entries of the index are checked per type, so a search in a folder with few matches stays fast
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
			. '"Invoice 2026.pdf", and all words must match. Searching for the name of a project or contact finds its folder '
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
	 * @param callable(int): ?array $check Returns the result for the model, or null when it may not be returned
	 * @return array{folders?: array, files?: array, moreFolders?: bool, moreFiles?: bool}
	 */
	private function search(int $entityTypeId, string $text, ?string $inIdPath, int $limit, string $key, callable $check): array
	{
		$found = [];
		$more = false;
		$offset = 0;
		$batch = self::MAX_LIMIT;
		while (true) {
			$query = \go\core\model\Search::find(['id', 'entityId'])
				->where(['entityTypeId' => $entityTypeId])
				->filter(['text' => $text, 'permissionLevel' => Acl::LEVEL_READ])
				->orderBy(['modifiedAt' => 'DESC', 'id' => 'DESC'])
				->offset($offset)
				->limit($batch);
			if (isset($inIdPath) && $entityTypeId === File::entityType()->getId()) {
				// Only digits and slashes, so no wildcards to escape
				$query->andWhere('filter', 'LIKE', $inIdPath . '%');
			}

			$count = 0;
			foreach ($query as $entry) {
				$count++;
				$item = $check((int) $entry->entityId);
				if (!$item) {
					continue;
				}
				if (count($found) === $limit) {
					$more = true;
					break 2;
				}
				$found[] = $item;
			}

			$offset += $count;
			if ($count < $batch || $offset >= self::MAX_SCAN) {
				// Not every entry was checked: there may be more
				$more = $count === $batch;
				break;
			}
		}

		return [$key => $found, 'more' . ucfirst($key) => $more];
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
		return self::fileToArray($file) + [
			'folderId' => (string) $file->folder_id,
			'path' => $file->folder->getVirtualPath() . '/' . $file->name
		];
	}
}
