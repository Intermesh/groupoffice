<?php

namespace go\modules\community\files\mcp;

use go\core\model\Acl;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FilesService;
use go\core\util\StringUtil;
use go\modules\community\mcp\tool\ToolError;

/**
 * Search files and folders by the words in their name and comment
 *
 * Matches of the whole name come first. Uses the text filter of FileNode, with the permissions of the user, and the
 * ancestorId filter to search in a folder.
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
		return 'Search folders and files by words in their name or comment. A word matches the start of a word, so "inv" finds '
			. '"Invoice 2026.pdf", and all words must match. When the tool files_content is available, words in the content of a file match too. Matches of the whole name come first. With folderId only that '
			. 'folder and its subfolders are searched: search in the folder of a project or contact, from files_entity_folder, '
			. 'to find its files. Returns the folderId or fileId and the path of each match. List a folder with files_list '
			. 'and download a file with files_download.';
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

		$result = [];
		try {
			if ($type !== 'file') {
				$result += $this->search(FileNode::TYPE_DIRECTORY, $text, $in, $limit, 'folders');
			}
			if ($type !== 'folder') {
				$result += $this->search(FileNode::TYPE_FILE, $text, $in, $limit, 'files');
			}
		} catch (ToolError $e) {
			throw $e;
		} catch (\Exception $e) {
			throw new ToolError('Could not search files: ' . $e->getMessage());
		}
		return $result;
	}

	/**
	 * Search one type
	 *
	 * The newest {@see MAX_SCAN} matches are ranked with {@see rank()}, so a folder or file whose name is the search
	 * text comes first. Then they are returned in that order until there are enough.
	 *
	 * @return array{folders?: array, files?: array, moreFolders?: bool, moreFiles?: bool}
	 */
	private function search(string $nodeType, string $text, ?FileNode $in, int $limit, string $key): array
	{
		$filter = ['text' => $text, 'nodeType' => $nodeType];
		if ($in) {
			$filter['ancestorId'] = $in->id;
		}
		$query = FileNode::find()->filter($filter)
			->orderBy(['node.modified' => 'DESC', 'node.id' => 'DESC'])
			->limit(self::MAX_SCAN + 1);
		FileNode::applyAclToQuery($query, Acl::LEVEL_READ);

		$entries = [];
		foreach ($query as $node) {
			/** @var FileNode $node */
			if (self::isTrash($node)) {
				continue;
			}
			$entries[] = ['node' => $node, 'rank' => self::rank($node->name, $text)];
		}
		// Not every match was ranked: there may be more
		$more = count($entries) > self::MAX_SCAN;
		$entries = array_slice($entries, 0, self::MAX_SCAN);
		// Stable, so the newest comes first within a rank
		usort($entries, fn($a, $b) => $a['rank'] <=> $b['rank']);

		if (count($entries) > $limit) {
			$more = true;
			$entries = array_slice($entries, 0, $limit);
		}

		$found = [];
		foreach ($entries as $entry) {
			$node = $entry['node'];
			$found[] = $node->isDirectory() ? self::folderToArray($node) : self::fileToArray($node) + [
				'folderId' => (string) $node->parentId,
				'path' => FilesService::system()->folderPath((int) $node->parentId) . '/' . $node->name
			];
		}

		return [$key => $found, 'more' . ucfirst($key) => $more];
	}

	/**
	 * How well a name matches: 0 when it is the search text, with or without extension, 1 when every word of the search
	 * text starts a word of the name and 2 when the words are only in the comment or the content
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
}
