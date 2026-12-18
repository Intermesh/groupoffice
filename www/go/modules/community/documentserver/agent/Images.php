<?php

namespace go\modules\community\documentserver\agent;

use go\core\model\Acl;
use go\modules\community\documentserver\model\DocumentInvite;
use go\modules\community\files\service\FilesService;

/**
 * The images that an AI assistant inserts in a document
 *
 * The assistant names an image file in GroupOffice. GroupOffice checks that the user may read it and that it's really
 * an image, and passes it to the editor or the Document Builder as a data URL with its size. The editor and the
 * builder never get a URL to download: the Document Builder would fetch any address it was given.
 */
final class Images
{
	/**
	 * Bytes of one image
	 */
	public const MAX_BYTES = 4 * 1024 * 1024;

	/**
	 * Bytes of all images of a call. The job with the images is stored in the database.
	 */
	public const MAX_TOTAL_BYTES = 8 * 1024 * 1024;

	/**
	 * Pixels of one image, so a small file can't unpack into a huge image in the editor
	 */
	public const MAX_PIXELS = 40000000;

	/**
	 * Width in millimetres of an image without a width: about the width of the text on an A4 page
	 */
	public const MAX_NATURAL_WIDTH = 160;

	/**
	 * The image types that the editor shows, by the type that getimagesize() detects. Not SVG, which can contain
	 * scripts.
	 */
	private const TYPES = [
		IMAGETYPE_PNG => 'image/png',
		IMAGETYPE_JPEG => 'image/jpeg',
		IMAGETYPE_GIF => 'image/gif',
		IMAGETYPE_BMP => 'image/bmp'
	];

	/**
	 * English Metric Units, the unit of sizes in the editor, per millimetre
	 */
	private const EMU_PER_MM = 36000;

	/**
	 * Add the image to the insertImage operations, as a data URL with its size in EMU
	 *
	 * @param array[] $operations Checked by {@see Operations::check()}
	 * @param int $userId The user who must be able to read the images
	 * @return array[] The operations, with "src", "widthEmu" and "heightEmu" for each image
	 * @throws AgentError When an image can't be used
	 */
	public static function resolve(array $operations, int $userId): array
	{
		$total = 0;
		foreach ($operations as $i => $op) {
			if ($op['type'] !== 'insertImage') {
				continue;
			}
			$at = 'Operation ' . $i . ': ';

			try {
				// The permission of the user is checked below
				$file = FilesService::system()->getFile((int) $op['fileId']);
				$inTrash = self::isTrash(FilesService::system()->folderPath($file->folderId));
			} catch (\go\core\exception\NotFound) {
				$file = null;
				$inTrash = false;
			}
			if (!$file || $inTrash || DocumentInvite::filePermissionLevel($file->id, $userId) < Acl::LEVEL_READ) {
				throw new AgentError($at . 'Image file ' . $op['fileId'] . ' wasn\'t found');
			}

			$bytes = $file->size;
			if ($bytes === 0) {
				throw new AgentError($at . '"' . $file->name . '" is empty');
			}
			if ($bytes > self::MAX_BYTES) {
				throw new AgentError($at . '"' . $file->name . '" is larger than ' . (self::MAX_BYTES / 1024 / 1024) . ' MB. Make it smaller first.');
			}
			$total += $bytes;
			if ($total > self::MAX_TOTAL_BYTES) {
				throw new AgentError($at . 'The images of one call can be ' . (self::MAX_TOTAL_BYTES / 1024 / 1024) . ' MB at most. Insert the others in another call.');
			}

			try {
				$data = FilesService::system()->contents($file->id);
			} catch (\go\core\exception\Forbidden) {
				throw new AgentError($at . '"' . $file->name . '" couldn\'t be read');
			}

			$info = @getimagesizefromstring($data);
			if (!$info || !isset(self::TYPES[$info[2]]) || $info[0] < 1 || $info[1] < 1) {
				throw new AgentError($at . '"' . $file->name . '" isn\'t a PNG, JPEG, GIF or BMP image');
			}
			if ($info[0] * $info[1] > self::MAX_PIXELS) {
				throw new AgentError($at . '"' . $file->name . '" has more than ' . (self::MAX_PIXELS / 1000000) . ' million pixels. Make it smaller first.');
			}

			// The size it has on a screen of 96 dots per inch, when no width is given
			$width = $op['width'] ?? min(self::MAX_NATURAL_WIDTH, $info[0] * 25.4 / 96);
			$height = $width * $info[1] / $info[0];

			$operations[$i]['src'] = 'data:' . self::TYPES[$info[2]] . ';base64,' . base64_encode($data);
			$operations[$i]['widthEmu'] = max(1, (int) round($width * self::EMU_PER_MM));
			$operations[$i]['heightEmu'] = max(1, (int) round($height * self::EMU_PER_MM));
		}

		return $operations;
	}

	/**
	 * Whether a folder path is the trash or in it, like the files tools of the MCP server
	 */
	private static function isTrash(string $path): bool
	{
		return $path === 'trash' || str_starts_with($path, 'trash/');
	}
}
