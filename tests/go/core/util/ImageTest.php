<?php

namespace go\core\util;

use go\core\fs\File;
use PHPUnit\Framework\TestCase;

class ImageTest extends TestCase
{
	/**
	 * @var File[]
	 */
	private array $files = [];

	protected function tearDown(): void
	{
		foreach ($this->files as $file) {
			$file->delete();
		}
		$this->files = [];
	}

	private function file(string $contents): string
	{
		// blobs have no extension either
		go()->getTmpFolder()->create();
		$file = File::tempFile('dat');
		$file->putContents($contents);
		$this->files[] = $file;

		return $file->getPath();
	}

	private function gd(int $width, int $height, string $function): string
	{
		$image = imagecreatetruecolor($width, $height);
		imagefill($image, 0, 0, imagecolorallocate($image, 200, 30, 30));
		ob_start();
		$function($image);

		return ob_get_clean();
	}

	/**
	 * Only the header of a PNG: it tells the size, without the pixels
	 */
	private function pngHeader(int $width, int $height): string
	{
		$chunk = 'IHDR' . pack('NNC5', $width, $height, 8, 6, 0, 0, 0);

		return "\x89PNG\r\n\x1a\n" . pack('N', 13) . $chunk . pack('N', crc32($chunk));
	}

	/**
	 * A JPEG photo of a phone that was held upright. The header has another size than the image, so it stays small.
	 */
	private function rotatedJpegHeader(int $width, int $height): string
	{
		$tiff = "MM\x00\x2a" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, 6, 0) . pack('N', 0);
		$exif = "Exif\0\0" . $tiff;

		$jpeg = $this->gd(16, 16, 'imagejpeg');
		$size = strpos($jpeg, "\xff\xc0") + 5;
		$jpeg = substr_replace($jpeg, pack('nn', $height, $width), $size, 4);

		return "\xff\xd8\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
	}

	public function testCrops()
	{
		foreach (['imagejpeg', 'imagepng', 'imagegif'] as $function) {
			$image = new Image($this->file($this->gd(300, 200, $function)));
			$this->assertTrue($image->canResize(), $function);
			$image->zoomcrop(64, 64);
			$target = $this->file('');
			$this->assertTrue($image->save($target));
			$this->assertSame([64, 64], array_slice(getimagesize($target), 0, 2), $function);
		}
	}

	public function testWebp()
	{
		if (!extension_loaded('imagick') || !\Imagick::queryFormats('WEBP')) {
			$this->markTestSkipped('ImageMagick without WebP');
		}
		$webp = new \Imagick();
		$webp->newImage(300, 200, 'rgb(200,30,30)');
		$webp->setImageFormat('webp');

		$image = new Image($this->file($webp->getImageBlob()));
		$this->assertTrue($image->canResize());
		$image->zoomcrop(64, 64);
		$target = $this->file('');
		$this->assertTrue($image->save($target));

		$info = getimagesize($target);
		$this->assertSame([64, 64, IMAGETYPE_PNG], array_slice($info, 0, 3));
		$color = imagecolorsforindex($saved = imagecreatefrompng($target), imagecolorat($saved, 32, 32));
		$this->assertEqualsWithDelta(200, $color['red'], 8);
		$this->assertEqualsWithDelta(30, $color['green'], 8);
	}

	public function testRefusesOtherFiles()
	{
		foreach (['', 'hello', '<svg xmlns="http://www.w3.org/2000/svg"/>', '%PDF-1.7', "BM" . str_repeat("\0", 60)] as $contents) {
			$this->assertFalse((new Image($this->file($contents)))->canResize(), $contents);
		}
	}

	public function testRefusesTooManyPixels()
	{
		$limit = ini_get('memory_limit');
		try {
			ini_set('memory_limit', '-1');
			$this->assertTrue((new Image($this->file($this->pngHeader(10000, 10000))))->canResize());
			$this->assertFalse((new Image($this->file($this->pngHeader(20000, 20000))))->canResize());

			// 50 megapixels take 200 MB, and twice that when the photo must be rotated
			ini_set('memory_limit', (string) (memory_get_usage() + 300 * 1024 * 1024));
			$this->assertTrue((new Image($this->file($this->pngHeader(8000, 6250))))->canResize());
			$this->assertFalse((new Image($this->file($this->pngHeader(10000, 10000))))->canResize());
			$this->assertTrue((new Image($this->file($this->rotatedJpegHeader(4000, 3000))))->canResize());
			$this->assertFalse((new Image($this->file($this->rotatedJpegHeader(8000, 6250))))->canResize());
		} finally {
			ini_set('memory_limit', $limit);
		}
	}
}
