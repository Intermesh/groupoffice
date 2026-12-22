<?php

namespace go\modules\community\files\dav;

use go\core\util\DateTime;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileVersion;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\ICopyTarget;
use Sabre\DAV\IMoveTarget;
use Sabre\DAV\INode;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\HTTP\RequestInterface;
use Sabre\HTTP\ResponseInterface;
use Sabre\Uri;

/**
 * The changes that Sabre would do in another way than the files module
 *
 * Sabre deletes what's at the destination of a MOVE or COPY before it knows whether the rest will work. Here everything
 * happens or nothing. A file that is moved or copied over another one becomes the new content of that file, so it keeps
 * its versions, links and share links.
 */
class WritePlugin extends ServerPlugin
{
	/**
	 * How long a file counts as the temporary file of a program that saves with it, in seconds
	 */
	private const NEW_FILE_AGE = 3600;

	private Server $server;

	public function initialize(Server $server): void
	{
		$this->server = $server;
		$server->on('beforeMethod:PUT', [$this, 'beforePut']);
		$server->on('beforeUnbind', [$this, 'beforeUnbind'], 10);
		// before the core plugin of Sabre does it
		$server->on('method:MOVE', [$this, 'onMove'], 50);
		$server->on('method:COPY', [$this, 'onCopy'], 50);
	}

	public function getPluginName(): string
	{
		return 'groupoffice-files-write';
	}

	/**
	 * Remember the size, to refuse a part of a file
	 */
	public function beforePut(RequestInterface $request): void
	{
		// macOS sends the size of a chunked upload in another header
		$size = $request->getHeader('Content-Length') ?? $request->getHeader('X-Expected-Entity-Length');
		Writes::$expectedSize = $size !== null && ctype_digit($size) ? (int) $size : null;
	}

	/**
	 * What's in the root stays there, like the home folder and the folders of modules
	 */
	public function beforeUnbind(string $path): void
	{
		if (!str_contains(trim($path, '/'), '/')) {
			throw new Forbidden("This folder can't be changed");
		}
	}

	/**
	 * @return bool|null False when it's done, null to let Sabre do it
	 */
	public function onMove(RequestInterface $request, ResponseInterface $response): ?bool
	{
		$info = $this->server->getCopyAndMoveInfo($request);
		$path = $request->getPath();
		$source = $this->server->tree->getNodeForPath($path);

		if ($info['destinationExists']) {
			return $this->replace($path, $source, $info, true, $response);
		}

		// the save of a program that first gave the document another name
		[$folderPath, $name] = Uri\split($info['destination']);
		$folder = $this->server->tree->getNodeForPath($folderPath);
		if (!$source instanceof File || !$folder instanceof Directory) {
			return null;
		}
		return $this->perform($path, $info, true, $response,
			fn() => TemporaryFile::swap($source->getNode(), $folder->getNode(), Writes::validName($name)));
	}

	/**
	 * @return bool|null False when it's done, null to let Sabre do it
	 */
	public function onCopy(RequestInterface $request, ResponseInterface $response): ?bool
	{
		$info = $this->server->getCopyAndMoveInfo($request);
		if (!$info['destinationExists']) {
			return null;
		}
		$path = $request->getPath();
		return $this->replace($path, $this->server->tree->getNodeForPath($path), $info, false, $response);
	}

	/**
	 * Move or copy to a path that has something already
	 */
	private function replace(string $path, INode $source, array $info, bool $move, ResponseInterface $response): ?bool
	{
		$destination = $info['destinationNode'];
		[$folderPath, $name] = Uri\split($info['destination']);
		$folder = $this->server->tree->getNodeForPath($folderPath);
		if (!$source instanceof Node || !$destination instanceof Node || !$folder instanceof IMoveTarget || !$folder instanceof ICopyTarget) {
			throw new Forbidden("This folder can't be changed");
		}
		if ($source->getNode()->id === $destination->getNode()->id) {
			// the same file through another path, like a shared folder
			throw new Forbidden("Source and destination are the same");
		}
		if ($destination->getNode()->isAncestorOf($source->getNode()->id)) {
			throw new Conflict("The destination has the source in it");
		}

		return $this->perform($path, $info, $move, $response, function () use ($source, $destination, $folder, $name, $path, $info, $move): bool {
			Writes::transaction(function () use ($source, $destination, $folder, $name, $path, $info, $move) {
				if ($source instanceof File && $destination instanceof File) {
					self::replaceContent($source->getNode(), $destination->getNode(), $move);
					return;
				}
				$destination->delete();
				if ($move) {
					$folder->moveInto($name, $path, $source);
				} else {
					$folder->copyInto($name, $path, $source, $info['depth']);
				}
			});
			return true;
		});
	}

	private static function replaceContent(FileNode $source, FileNode $destination, bool $move): void
	{
		if (!$destination->getMyRights()['mayModifyContent'] || ($move && !$source->getMyRights()['mayDelete'])) {
			throw new Forbidden();
		}
		Writes::run(function () use ($source, $destination, $move) {
			$destination->replaceContent((string) $source->blobId);
			if (!$move) {
				return;
			}
			// the content is in the other file now. A program that saves this way made the file for it a moment ago, but
			// one that a user had for longer can have versions and links of its own.
			$isNew = !FileVersion::find()->where('nodeId', '=', $source->id)->single() && $source->created !== null
				&& $source->created > new DateTime('-' . self::NEW_FILE_AGE . ' seconds');
			if ($isNew) {
				FileNode::delete(['id' => $source->id]);
			} else {
				$source->moveToTrash();
				LockPlugin::release($source);
			}
		});
	}

	/**
	 * Do the change with the events of Sabre around it, which other plugins use, like the one for locks
	 *
	 * @param callable(): bool $change False when it did nothing, so Sabre can do it
	 */
	private function perform(string $path, array $info, bool $move, ResponseInterface $response, callable $change): ?bool
	{
		$destination = $info['destination'];
		$allowed = (!$info['destinationExists'] || $this->server->emit('beforeUnbind', [$destination]))
			&& (!$move || $this->server->emit('beforeUnbind', [$path]))
			&& $this->server->emit('beforeBind', [$destination])
			&& ($move ? $this->server->emit('beforeMove', [$path, $destination])
				: $this->server->emit('beforeCopy', [$path, $destination, $info['depth']]));
		if (!$allowed) {
			return false;
		}
		if (!$change()) {
			return null;
		}

		$this->server->tree->markDirty(Uri\split($destination)[0]);
		if ($move) {
			$this->server->tree->markDirty(Uri\split($path)[0]);
			$this->server->emit('afterMove', [$path, $destination]);
			$this->server->emit('afterUnbind', [$path]);
		} else {
			$this->server->emit('afterCopy', [$path, $destination, $info['depth']]);
		}
		$this->server->emit('afterBind', [$destination]);

		$response->setHeader('Content-Length', '0');
		$response->setStatus($info['destinationExists'] ? 204 : 201);
		return false;
	}
}
