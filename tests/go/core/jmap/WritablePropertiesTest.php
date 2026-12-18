<?php

namespace go\core\jmap;

use go\modules\community\notes\model\Note;
use go\modules\community\test\model\A;
use PHPUnit\Framework\TestCase;

class WritablePropertiesTest extends TestCase
{
	public function testAtypicalPropertiesAreNotWritable(): void
	{
		$writable = A::getWritableProperties();

		$this->assertContains('propA', $writable);
		$this->assertContains('hasMany', $writable);
		foreach (['values', 'dontChangeModifiedAt', 'createdAt', 'modifiedAt'] as $name) {
			$this->assertNotContains($name, $writable, $name);
		}
	}

	public function testFilesOnlyForEntityWithFilesFolder(): void
	{
		$this->assertNotContains('tmpFiles', A::getWritableProperties());
		$this->assertNotContains('attachments', A::getWritableProperties());

		$this->assertContains('tmpFiles', Note::getWritableProperties());
		$this->assertContains('attachments', Note::getWritableProperties());
	}
}
