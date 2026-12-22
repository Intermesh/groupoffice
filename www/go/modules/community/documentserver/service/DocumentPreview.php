<?php

namespace go\modules\community\documentserver\service;

use go\core\fs\Blob;
use go\core\fs\File;
use go\modules\community\documentserver\model\Document;
use go\modules\community\documentserver\Module;

/**
 * Makes an image of the first page of a document with the document server
 */
class DocumentPreview
{
	/** Larger documents take the document server too long */
	const MAX_SIZE = 20 * 1024 * 1024;

	/** The size in pixels that the page fits in */
	const WIDTH = 1000;
	const HEIGHT = 1400;

	/** Shorter than the hour that the user may download the image and that the blob is kept */
	const CACHE_TTL = 1800;

	public function __construct(private readonly DocumentService $service = new DocumentService())
	{
	}

	private static function extension(string $name): string
	{
		return strtolower(pathinfo($name, PATHINFO_EXTENSION));
	}

	/**
	 * Whether there can be a preview of a document
	 */
	public static function supports(Blob $source, string $name): bool
	{
		return $source->size <= self::MAX_SIZE && Document::documentTypeForExtension(self::extension($name)) !== '';
	}

	/**
	 * The image of the first page, a PNG that the current user may download for an hour
	 *
	 * @param Blob $source The document, which the caller checked access to
	 * @param string $name The file name, whose extension decides how the content is read
	 * @throws \Exception When the document server can't make it
	 */
	public function create(Blob $source, string $name): Blob
	{
		$extension = self::extension($name);
		// for each user, as only the user that the image is made for may download it
		$cacheKey = 'documentserver-preview-' . $source->id . '-' . $extension . '-' . go()->getUserId();
		$cached = go()->getCache()->get($cacheKey);
		$blob = $cached ? Blob::findReadable($cached) : null;
		if ($blob) {
			return $blob;
		}

		// The document server keeps the result by this key, so it must differ for other content. It's at most 20
		// characters: a longer key would be shortened to a checksum, that two documents could share.
		$key = substr(sha1($source->id . '.' . $extension . '.preview'), 0, 20);
		$url = '';
		$percent = $this->service->GetConvertedUri(Module::blobDownloadUrl($source->id, (int) go()->getUserId()),
			$extension, 'png', $key, false, $url,
			// 1 keeps the aspect ratio
			['thumbnail' => ['aspect' => 1, 'first' => true, 'width' => self::WIDTH, 'height' => self::HEIGHT]]);
		if ($percent != 100 || empty($url)) {
			throw new \RuntimeException('The document server did not finish the preview');
		}

		$output = File::tempFile('png');
		try {
			$this->download($url, $output);
			$blob = Blob::fromTmp($output);
			$blob->name = pathinfo($name, PATHINFO_FILENAME) . '.png';
			$blob->type = 'image/png';
			if (!$blob->save()) {
				throw new \RuntimeException('Could not save the preview: ' . $blob->getValidationErrorsAsString());
			}
		} finally {
			if ($output->exists()) {
				$output->delete();
			}
		}
		go()->getCache()->set($cacheKey, $blob->id, true, self::CACHE_TTL);
		return $blob;
	}

	protected function download(string $url, File $output): void
	{
		DocumentService::download($url, $output);
	}
}
