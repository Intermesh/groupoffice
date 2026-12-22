<?php

namespace go\modules\community\files\dav;

use go\core\model\User;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\service\FileLock;
use Sabre\DAV\Exception\BadRequest;
use Sabre\DAV\Exception\ConflictingLock;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\Locked;
use Sabre\DAV\Exception\LockTokenMatchesRequestUri;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\INode;
use Sabre\DAV\Locks\LockInfo;
use Sabre\DAV\Locks\Plugin;
use Sabre\DAV\PropFind;
use Sabre\DAV\Server;
use Sabre\DAV\UUIDUtil;
use Sabre\DAV\Xml\Property\LockDiscovery;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;

/**
 * Locks files for the programs that use WebDAV, with the one lock that a file has in the files module
 *
 * So a document that's open in Word can't be changed in an editor of GroupOffice at the same time, and the other way
 * around. The lock is on the file, not on its path, so it counts for every path of the file.
 *
 * Whoever has the ID of a lock holds it. A program only gets the token of a WebDAV lock of the user that it works for:
 * the locks of others and of the editors are shown without one.
 *
 * Only files can be locked, and only exclusively.
 */
class LockPlugin extends Plugin
{
	/** The lock ID of a WebDAV lock is this with the token */
	private const ID_PREFIX = 'webdav-';

	/** @var array<int, string> The names of the users who hold a lock */
	private array $userNames = [];

	/**
	 * Without the backend of Sabre, which stores locks by path
	 */
	public function __construct()
	{
	}

	public function initialize(Server $server): void
	{
		parent::initialize($server);
		$server->on('afterMove', [$this, 'afterMove']);
	}

	public function propFind(PropFind $propFind, INode $node): void
	{
		if (!$node instanceof File) {
			return;
		}
		$propFind->handle('{DAV:}supportedlock', fn() => ['{DAV:}lockentry' => [
			'{DAV:}lockscope' => ['{DAV:}exclusive' => null],
			'{DAV:}locktype' => ['{DAV:}write' => null],
		]]);
		$propFind->handle('{DAV:}lockdiscovery', function () use ($propFind, $node) {
			$lock = $node->getNode()->activeLock();
			if (!$lock || (!self::isOwnWebDavLock($lock) && !self::blocks($lock))) {
				return new LockDiscovery([]);
			}
			$info = $this->lockInfo($lock, $propFind->getPath());
			if (!self::isOwnWebDavLock($lock)) {
				$info->token = '';
			}
			return new LockDiscovery([$info]);
		});
	}

	/**
	 * The locks that the request must have the token of. The token of a lock that isn't a WebDAV lock of the current user
	 * is one that nobody has.
	 *
	 * @param string $uri
	 * @param bool $returnChildLocks Also the locks of the files in the folder
	 * @return LockInfo[]
	 */
	public function getLocks($uri, $returnChildLocks = false): array
	{
		$node = $this->findNode($uri);
		if (!$node) {
			return [];
		}
		$nodes = $returnChildLocks && $node->isDirectory() ? $node->findLockedFiles() : [$node];

		$locks = [];
		foreach ($nodes as $file) {
			$lock = $file->activeLock();
			if ($lock && self::blocks($lock)) {
				// the path of the request, as the user may not know that a file in the folder exists
				$locks[] = $this->lockInfo($lock, $uri);
			}
		}
		return $locks;
	}

	/**
	 * Sabre checks the locks that block. A WebDAV lock on a file that the user locked with "Lock" in the menu doesn't
	 * block, but its token is valid.
	 */
	public function validateTokens(RequestInterface $request, &$conditions): void
	{
		parent::validateTokens($request, $conditions);

		foreach ($conditions as $i => $condition) {
			foreach ($condition['tokens'] as $j => $token) {
				if (!$token['validToken'] && $token['token']) {
					$conditions[$i]['tokens'][$j]['validToken'] =
						self::hasToken($this->findNode($condition['uri']), $token['token']);
				}
			}
		}
	}

	/**
	 * Lock a file, or refresh the lock when there's no body. A file that doesn't exist is made, as WebDAV requires.
	 */
	public function httpLock(RequestInterface $request, ResponseInterface $response): bool
	{
		$path = $request->getPath();
		$node = $this->findNode($path);
		$body = $request->getBodyAsString();

		if ($body === '') {
			$owner = null;
			$token = $this->tokenToRefresh($request, $node);
			if ($token === null) {
				$locks = $this->getLocks($path);
				throw $locks ? new Locked($locks[0]) : new BadRequest("There's no lock to refresh");
			}
		} else {
			$info = $this->parseLockRequest($body);
			if ($info->scope !== LockInfo::EXCLUSIVE) {
				throw new Forbidden("Only exclusive locks are supported");
			}
			$owner = $info->owner;
			$token = $info->token;
		}

		$isNew = false;
		if (!$node && !$this->server->tree->nodeExists($path)) {
			if (!$this->server->createFile($path, '')) {
				return false;
			}
			$isNew = true;
			$node = $this->findNode($path);
		}
		if (!$node || $node->isDirectory()) {
			throw new Forbidden("Only files can be locked");
		}

		if (!$node->getMyRights()['mayModifyContent']) {
			throw new Forbidden(go()->t("Permission denied"));
		}
		$locks = $body === '' ? [] : $this->getLocks($path);
		if ($locks) {
			throw new ConflictingLock($locks[0]);
		}
		Writes::run(fn() => $node->lock(self::ID_PREFIX . $token));

		$info = $this->lockInfo($node->activeLock(), $path);
		if ($owner) {
			// what the program said, which it can compare
			$info->owner = $owner;
		}
		$response->setHeader('Content-Type', 'application/xml; charset=utf-8');
		$response->setHeader('Lock-Token', '<opaquelocktoken:' . $token . '>');
		$response->setStatus($isNew ? 201 : 200);
		$response->setBody($this->generateLockResponse($info));
		return false;
	}

	/**
	 * Unlock a file. It's fine when the file isn't locked: programs also unlock after a lock expired, or after moving the
	 * file, which ends the lock too.
	 */
	public function httpUnlock(RequestInterface $request, ResponseInterface $response): bool
	{
		// Windows sometimes forgets < and >
		$token = trim((string) $request->getHeader('Lock-Token'), " \t<>");
		if ($token === '') {
			throw new BadRequest('No lock token was supplied');
		}
		$path = $request->getPath();
		$node = $this->findNode($path);
		if (self::hasToken($node, $token)) {
			self::release($node);
		} else if ($this->getLocks($path)) {
			throw new LockTokenMatchesRequestUri();
		}
		$response->setHeader('Content-Length', '0');
		$response->setStatus(204);
		return false;
	}

	/**
	 * A lock doesn't move with the file. A file that was at the destination loses its lock too, as in WebDAV that file is
	 * deleted.
	 */
	public function afterMove(string $path, string $destination): void
	{
		$node = $this->findNode($destination);
		if ($node) {
			self::release($node);
		}
	}

	/**
	 * Nothing's left at the path to unlock, {@see release()} did that
	 */
	public function afterUnbind($path): void
	{
	}

	/**
	 * End the WebDAV locks of the current user on a file, or on the files in a folder
	 */
	public static function release(FileNode $node): void
	{
		foreach ($node->isDirectory() ? $node->findLockedFiles() : [$node] as $file) {
			$lock = $file->activeLock();
			if ($lock && self::isOwnWebDavLock($lock)) {
				Writes::run(fn() => $file->unlock($lock->id));
			}
		}
	}

	private function findNode(string $path): ?FileNode
	{
		try {
			$node = $this->server->tree->getNodeForPath($path);
		} catch (NotFound) {
			return null;
		}
		return $node instanceof Node ? $node->getNode() : null;
	}

	private static function isOwn(FileLock $lock): bool
	{
		return $lock->userId === (int) go()->getUserId();
	}

	private static function isOwnWebDavLock(FileLock $lock): bool
	{
		return self::isOwn($lock) && str_starts_with($lock->id, self::ID_PREFIX);
	}

	/**
	 * Whether a program of the current user needs the token of the lock
	 *
	 * What the user locked with "Lock" in the menu is still theirs to change, unless it's open in an editor. A WebDAV lock
	 * on it doesn't block either: it never expires, so it would block forever after a program crashed.
	 */
	private static function blocks(FileLock $lock): bool
	{
		return !self::isOwn($lock) || !$lock->isUserLock() || ($lock->isUsedByEditor() && !self::isOwnWebDavLock($lock));
	}

	/**
	 * Whether this is the token of the WebDAV lock of the current user on the file
	 *
	 * @param string $token As the program sends it, with "opaquelocktoken:"
	 */
	private static function hasToken(?FileNode $node, string $token): bool
	{
		$lock = $node?->activeLock();
		return $lock && self::isOwnWebDavLock($lock) && hash_equals('opaquelocktoken:' . self::tokenOf($lock), $token);
	}

	private static function tokenOf(FileLock $lock): string
	{
		return substr($lock->id, strlen(self::ID_PREFIX));
	}

	private function tokenToRefresh(RequestInterface $request, ?FileNode $node): ?string
	{
		foreach ($this->server->getIfConditions($request) as $condition) {
			foreach ($condition['tokens'] as $token) {
				if (self::hasToken($node, (string) $token['token'])) {
					return self::tokenOf($node->activeLock());
				}
			}
		}
		return null;
	}

	private function lockInfo(FileLock $lock, string $path): LockInfo
	{
		$info = new LockInfo();
		$info->token = self::isOwnWebDavLock($lock) ? self::tokenOf($lock) : UUIDUtil::getUUID();
		$info->uri = $path;
		$info->created = time();
		$info->timeout = $lock->expiresAt === null ? LockInfo::TIMEOUT_INFINITE : max(1, $lock->expiresAt->getTimestamp() - time());
		// it's XML
		$info->owner = htmlspecialchars($this->userName($lock->userId), ENT_XML1 | ENT_SUBSTITUTE);
		return $info;
	}

	private function userName(int $userId): string
	{
		return $this->userNames[$userId] ??= User::findById($userId, ['displayName'])?->displayName ?? '';
	}
}
