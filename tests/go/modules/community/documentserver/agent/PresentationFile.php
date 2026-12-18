<?php
namespace go\modules\community\documentserver\agent;

/**
 * A presentation with text in its first slide, split over runs
 */
final class PresentationFile
{
	public static function make(string $text): string
	{
		$path = tempnam(sys_get_temp_dir(), 'pptx');
		$zip = new \ZipArchive();
		$zip->open($path, \ZipArchive::OVERWRITE);
		$runs = implode('', array_map(fn($part) => '<a:r><a:t>' . htmlspecialchars($part, ENT_XML1) . '</a:t></a:r>', str_split($text, 5)));
		$zip->addFromString('ppt/slides/slide1.xml', '<?xml version="1.0" encoding="UTF-8"?><p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
			. 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"><p:cSld><p:spTree><p:sp><p:txBody><a:p>' . $runs . '</a:p></p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
		$zip->close();
		$content = (string) file_get_contents($path);
		unlink($path);
		return $content;
	}
}
