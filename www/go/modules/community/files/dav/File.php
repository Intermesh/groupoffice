<?php

namespace go\modules\community\files\dav;

use go\core\fs\Blob;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\IFile;

/**
 * A file of the files module in WebDAV
 */
class File extends Node implements IFile
{
	public function put($data): ?string
	{
		throw new Forbidden("Changing files isn't possible");
	}

	/**
	 * The content. {@see DownloadPlugin} fires the download event and logs the download.
	 *
	 * @return resource
	 * @throws NotFound
	 */
	public function get()
	{
		// the user may read the file, so its content too
		$blob = $this->node->blobId === null ? null : Blob::findById($this->node->blobId);
		$handle = $blob && $blob->getFile()->exists() ? fopen($blob->getFile()->getPath(), 'rb') : false;
		if ($handle === false) {
			throw new NotFound("The content of file " . $this->node->id . " is missing");
		}
		return $handle;
	}

	public function getContentType(): string
	{
		return $this->node->mediaType ?? 'application/octet-stream';
	}

	/**
	 * The ID of the content, as in the download of the files module
	 */
	public function getETag(): ?string
	{
		return $this->node->blobId === null ? null : '"' . $this->node->blobId . '"';
	}

	public function getSize(): int
	{
		return $this->node->getSize();
	}
}
