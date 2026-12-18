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

	public function testSetValuesIgnoresAtypicalProperties(): void
	{
		$a = new A();
		$a->setValues(['propA' => 'set', 'dontChangeModifiedAt' => true, 'attachments' => [['blobId' => 'x']]]);
		$this->assertSame('set', $a->propA);
		$this->assertFalse($a->dontChangeModifiedAt);
		$this->assertSame([], (new \ReflectionProperty($a, 'attachments'))->getValue($a));

		$a->setValues(['dontChangeModifiedAt' => true], false);
		$this->assertTrue($a->dontChangeModifiedAt);
	}

	public function testFilesOnlyForEntityWithFilesFolder(): void
	{
		$this->assertNotContains('tmpFiles', A::getWritableProperties());
		$this->assertNotContains('attachments', A::getWritableProperties());

		$this->assertContains('tmpFiles', Note::getWritableProperties());
		$this->assertContains('attachments', Note::getWritableProperties());
	}
}
