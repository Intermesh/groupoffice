<?php
namespace go\modules\community\test;

use go\core\App;
use go\core;
use go\core\fs\Blob;
use go\core\orm\Mapping;
use go\core\orm\Property;
use go\modules\community\test\model\A;
use go\modules\community\test\model\ADynamic;
use go\modules\community\test\model\B;

class Module extends core\Module {	

	public function getAuthor(): string
	{
		return "Intermesh BV";
	}	
	
	/**
	 * Tests set it for e-mail templates with permissions of their own, see {@see emailTemplatesHaveAcl()}
	 */
	public static bool $emailTemplatesHaveAcl = false;

	public function emailTemplatesHaveAcl(): bool
	{
		return self::$emailTemplatesHaveAcl;
	}

	public function defineListeners() {
		A::on(Property::EVENT_MAPPING, static::class, 'onMap');

		//Mapping event doesn't bubble. Is this right?
		B::on(Property::EVENT_MAPPING, static::class, 'onMap');
	}
	
	/**
	 * A blob with the text, for the tests of routed blob IDs like "community-test-echo-hello", see
	 * {@see Blob::findById()}. "none" gives no blob.
	 */
	public function blobEcho(string $text): ?Blob
	{
		if ($text === 'none') {
			return null;
		}
		$blob = Blob::fromString("echo " . $text);
		$blob->name = 'echo.txt';
		$blob->type = 'text/plain';
		return $blob->save() ? $blob : null;
	}

	/**
	 * Not callable as a route, see {@see Blob::findById()}
	 */
	private function blobPrivate(): ?Blob
	{
		throw new \LogicException("A private method must not be called by a route");
	}

	public static function onMap(Mapping $mapping) {		
		$mapping->addHasOne("dynamic", ADynamic::class, ['id' => 'aId']);		
		$mapping->addTable('test_d', 'd', ['id' => 'id'], ['propD']);
		return true;
	}
}
