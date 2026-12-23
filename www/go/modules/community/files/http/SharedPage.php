<?php

namespace go\modules\community\files\http;

use go\core\fs\Blob;
use go\core\http\Request;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileShareLink;

/**
 * The public page of a share link, at api/page.php/community/files/shared/{token}[/{nodeId}]
 *
 * No login: the token gives access, until the link expires. A file is downloaded; a folder shows what's in it, and
 * {nodeId} is a file or folder in it. Anything else, also a link that expired or a node in the trash, is "not found".
 */
class SharedPage
{
	/**
	 * The node that the link gives, or a node in its folder, null when the link or the node doesn't give access
	 */
	public static function resolve(string $token, ?string $nodeId = null, ?FileShareLink &$link = null): ?FileNode
	{
		$link = FileShareLink::findValid($token);
		if (!$link) {
			return null;
		}
		if ($nodeId === null || $nodeId === '' || $nodeId === $link->nodeId) {
			return FileNode::findById($link->nodeId);
		}
		if (!ctype_digit($nodeId)) {
			return null;
		}
		$inFolder = go()->getDbConnection()->selectSingleValue('nodeId')->from('files_node_tree')
			->where('ancestorId', '=', $link->nodeId)->andWhere('nodeId', '=', $nodeId)->andWhere('depth', '>', 0)->single();
		if (!$inFolder) {
			return null;
		}
		// a node that went to the trash isn't in the folder anymore
		return FileNode::findById($nodeId);
	}

	public static function handle(string $token, ?string $nodeId = null): void
	{
		// the token is in the URL: it shouldn't go to other sites or into search engines
		header('Referrer-Policy: no-referrer');
		header('X-Robots-Tag: noindex, nofollow');

		$method = Request::get()->getMethod();
		$link = null;
		$node = in_array($method, ['GET', 'HEAD'], true) ? self::resolve($token, $nodeId, $link) : null;
		if (!$node) {
			http_response_code(404);
			echo "Not found";
			return;
		}

		if ($node->isDirectory()) {
			header('Content-Type: text/html; charset=utf-8');
			echo self::listing($node, $token);
			return;
		}

		// trusted: the node comes from the link, which the token gave
		$blob = Blob::findById($node->blobId);
		if (!$blob) {
			http_response_code(404);
			echo "Not found";
			return;
		}
		if (!NodeContent::beforeDownload($node, $method, Request::get()->getHeader('Range'), $link)) {
			http_response_code(403);
			return;
		}
		NodeContent::output($node, $blob, !empty($_GET['inline']));
	}

	/**
	 * A page with the folders and files in a shared folder, which link to their page
	 */
	public static function listing(FileNode $folder, string $token): string
	{
		$base = rtrim(go()->getSettings()->URL, '/') . '/api/page.php/community/files/shared/' . rawurlencode($token) . '/';
		$children = FileNode::find(['id', 'name', 'type'])->filter(['isSystemFile' => false])
			->andWhere('parentId', '=', $folder->id)
			->orderBy(['type' => 'ASC', 'name' => 'ASC'])->all();

		$e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
		$items = '';
		foreach ($children as $child) {
			$items .= '<li><a href="' . $e($base . $child->id) . '">' . $e($child->name) . ($child->isDirectory() ? '/' : '') . "</a></li>\n";
		}
		return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width">'
			. '<title>' . $e($folder->name) . '</title></head><body><h1>' . $e($folder->name) . "</h1>\n<ul>\n" . $items . "</ul></body></html>\n";
	}
}
