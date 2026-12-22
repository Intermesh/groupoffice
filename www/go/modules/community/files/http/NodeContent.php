<?php

namespace go\modules\community\files\http;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\http\Request;
use go\core\http\Response;
use go\core\util\DateTime;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileShareLink;
use go\modules\community\files\model\FileVersion;
use go\modules\community\files\service\FileLocked;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\QuotaExceeded;

/**
 * Reads and writes the content of a file through HTTP, at api/download.php?blob=community/files/node/{id}
 *
 * GET and HEAD download the file with its name and media type, with ranges, or with the parameter "version" an earlier
 * content of it, see {@see FileVersion}. PUT replaces the content, as the Direct
 * HTTP Write of JMAP FileNode: the body is the new content, Content-Type sets the media type, and If-Match with the
 * blob ID as entity tag only writes when the content is still the one the client has. The old content becomes a version.
 * PATCH isn't supported, as the capability lists no patch types.
 *
 * A file the user can't read is "not found", so the response doesn't tell whether it exists. Writing needs
 * mayModifyContent, and gets 423 Locked while another user holds a lock on the file, or 507 when the content doesn't fit
 * in the quota.
 *
 * @link https://datatracker.ietf.org/doc/draft-ietf-jmap-filenode/
 */
class NodeContent
{
	/**
	 * The digest algorithms of Repr-Digest and Content-Digest that a write can be checked with, by their HTTP name
	 */
	const DIGEST_ALGORITHMS = ['sha-256' => 'sha256', 'sha-512' => 'sha512'];

	/**
	 * The URL of the content of a node, as URI template with the variable "id"
	 */
	public static function urlTemplate(): string
	{
		return rtrim(go()->getSettings()->URL, '/') . '/api/download.php?blob=community/files/node/{id}';
	}

	/**
	 * The status of the last response, for tests: the CLI doesn't keep the status code
	 */
	public static ?int $lastStatus = null;

	/**
	 * The request headers, lower case, or null for those of the request
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $headers = null;

	private static string $input = 'php://input';

	/**
	 * Handle the request for the content of a node
	 *
	 * @param string|null $method The HTTP method, or null for the one of the request. Tests give it with $headers and $input.
	 * @param array<string, string>|null $headers
	 * @param string $input Where the body is read from
	 */
	public static function handle(string $id, ?string $method = null, ?array $headers = null, string $input = 'php://input'): void
	{
		self::$lastStatus = null;
		self::$headers = $headers === null ? null : array_change_key_case($headers);
		self::$input = $input;
		$method ??= Request::get()->getMethod();

		$node = ctype_digit($id) ? FileNode::findById($id) : null;
		if (!$node || $node->isDirectory() || !$node->getMyRights()['mayRead']) {
			self::status(404);
			return;
		}

		switch ($method) {
			case 'GET':
			case 'HEAD':
				self::download($node, $method, !empty($_GET['inline']), isset($_GET['version']) ? (int) $_GET['version'] : null);
				break;
			case 'PUT':
				self::write($node);
				break;
			case 'PATCH':
				self::status(415);
				break;
			default:
				if (!headers_sent()) {
					header('Allow: GET, HEAD, PUT');
				}
				self::status(405);
		}
	}

	/**
	 * Download a file by its path, like "users/john/report.pdf"
	 *
	 * This is the address of the old files module, index.php?r=files/file/download&path=..., which the installed
	 * GroupOffice Assistants use. A file that the user may not read is "not found" here too.
	 *
	 * @param bool $inline Whether the browser may show the file, instead of saving it
	 */
	public static function downloadByPath(string $path, bool $inline = true): void
	{
		self::$lastStatus = null;
		self::$headers = null;

		if (!go()->getUserId()) {
			self::status(403);
			return;
		}
		try {
			$node = FileNode::findById((string) FilesService::get()->findFileByPath($path)->id);
		} catch (NotFound | Forbidden) {
			$node = null;
		}
		if (!$node) {
			self::status(404);
			return;
		}
		self::download($node, 'GET', $inline);
	}

	private static function header(string $name): ?string
	{
		return self::$headers === null ? Request::get()->getHeader($name) : (self::$headers[strtolower($name)] ?? null);
	}

	private static function status(int $code, ?array $json = null): void
	{
		self::$lastStatus = $code;
		if (!headers_sent()) {
			http_response_code($code);
			if ($json !== null) {
				header('Content-Type: application/json; charset=utf-8');
			}
		}
		if ($json !== null) {
			echo json_encode($json);
		}
	}

	private static function etag(string $blobId): string
	{
		return '"' . $blobId . '"';
	}

	/**
	 * @param int|null $versionNumber An earlier content of the file, null for the current content
	 */
	private static function download(FileNode $node, string $method, bool $inline, ?int $versionNumber = null): void
	{
		$version = null;
		if ($versionNumber !== null) {
			// who may read the file may read its versions
			$version = FileVersion::find()->where(['nodeId' => $node->id, 'version' => $versionNumber])->single();
			if (!$version) {
				self::status(404);
				return;
			}
		}
		$blob = Blob::findReadable($version ? $version->blobId : $node->blobId);
		if (!$blob) {
			self::status(404);
			return;
		}
		if (!self::beforeDownload($node, $method, self::header('Range'))) {
			self::status(403);
			return;
		}
		self::output($node, $blob, $inline, $version);
	}

	/**
	 * Fire {@see FileNode::EVENT_DOWNLOAD} and log the download in the history
	 *
	 * Only a GET is logged, and of the ranges only the one from the start, so a video that plays in parts or a PDF viewer
	 * that reads pages is one download.
	 *
	 * @return bool False when a listener refuses the download
	 */
	public static function beforeDownload(FileNode $node, string $method, ?string $range, ?FileShareLink $link = null): bool
	{
		if (FileNode::fireEvent(FileNode::EVENT_DOWNLOAD, $node, $link) === false) {
			return false;
		}
		if ($method === 'GET' && ($range === null || $range === '' || preg_match('/^\s*bytes\s*=\s*0-/i', $range))
			&& \go\core\model\Module::isInstalled('community', 'history')) {
			// a share link is used without logging in: the download is of the user who made the link
			\go\modules\community\history\Module::logDownload($node, $link ? ['shareLink' => $link->id] : null, $link?->createdBy);
		}
		return true;
	}

	/**
	 * Send the content of a file, with its name and media type, and ranges
	 *
	 * @param Blob $blob The content of the node or the version, which the caller checked access to
	 * @param FileVersion|null $version The version that the content is of, null for the current content
	 */
	public static function output(FileNode $node, Blob $blob, bool $inline = false, ?FileVersion $version = null): void
	{
		// the name and type of the node, not those the blob was first saved with
		$blob->name = $node->name;
		$blob->type = ($version ? $version->mediaType : $node->mediaType) ?? 'application/octet-stream';
		$headers = $blob->getOutputHeaders($inline);
		$headers['ETag'] = self::etag($blob->id);
		// the same URL has other content after a write
		unset($headers['Expires']);
		$headers['Cache-Control'] = 'private, no-cache';

		$blob->getFile()->output(true, true, $headers);
	}

	private static function write(FileNode $node): void
	{
		if (!$node->getMyRights()['mayModifyContent']) {
			self::status(403);
			return;
		}

		$contentType = self::header('Content-Type');
		$mediaType = $contentType === null || $contentType === '' ? 'application/octet-stream' : FileNode::normalizeMediaType($contentType);
		if ($mediaType === null) {
			self::status(400);
			return;
		}

		$ifMatch = self::parseIfMatch((string) self::header('If-Match'), $node->blobId);
		if ($ifMatch === false) {
			self::status(412);
			return;
		}

		$tmp = File::tempFile('upload');
		$in = fopen(self::$input, 'rb');
		$out = fopen($tmp->getPath(), 'wb');
		stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);

		try {
			if (!self::digestsMatch($tmp)) {
				self::status(400);
				return;
			}

			$blob = Blob::fromUpload($tmp, $node->name, new DateTime());
			$blob->type = $mediaType;
			if (!$blob->save()) {
				self::status(500);
				return;
			}
		} finally {
			if ($tmp->exists()) {
				$tmp->delete();
			}
		}

		try {
			$replaced = $node->replaceContent($blob->id, $mediaType, $ifMatch);
		} catch (FileLocked) {
			// WebDAV's status; JMAP FileNode doesn't lock
			self::status(423);
			return;
		} catch (QuotaExceeded) {
			self::status(507);
			return;
		}
		if (!$replaced) {
			self::status(412);
			return;
		}

		if (!headers_sent()) {
			header('ETag: ' . self::etag($node->blobId));
		}
		self::status(200, ['blobId' => $node->blobId, 'size' => $node->getSize(), 'mediaType' => $node->mediaType]);
	}

	/**
	 * The blob ID that the content must still have, null when any content will do, or false when none of the entity tags
	 * matches the current content
	 */
	private static function parseIfMatch(string $header, ?string $current): string|null|false
	{
		$header = trim($header);
		if ($header === '' || $header === '*') {
			return null;
		}
		foreach (explode(',', $header) as $tag) {
			// a weak tag, W/"...", never matches: a write needs a strong one
			if (trim(trim($tag), '"') === $current) {
				return $current;
			}
		}
		return false;
	}

	/**
	 * Check Repr-Digest and Content-Digest (RFC 9530). Without a digest that's fine; a digest that doesn't match, or only
	 * digests with algorithms that aren't supported, aren't.
	 */
	private static function digestsMatch(File $file): bool
	{
		foreach (['Repr-Digest', 'Content-Digest'] as $name) {
			$header = self::header($name);
			if ($header === null || $header === '') {
				continue;
			}
			$checked = false;
			foreach (explode(',', $header) as $item) {
				if (!preg_match('/^\s*([a-z0-9-]+)\s*=\s*:([A-Za-z0-9+\/=]*):\s*$/i', $item, $m)) {
					return false;
				}
				$algorithm = self::DIGEST_ALGORITHMS[strtolower($m[1])] ?? null;
				if ($algorithm === null) {
					continue;
				}
				if (!hash_equals(base64_encode(hash_file($algorithm, $file->getPath(), true)), $m[2])) {
					return false;
				}
				$checked = true;
			}
			if (!$checked) {
				return false;
			}
		}
		return true;
	}
}
