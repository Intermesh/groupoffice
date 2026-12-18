<?php

namespace go\core\jmap;

use go\core\fs\Blob;
use go\core\model\EmailTemplate;
use go\modules\community\comments\model\Comment;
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

	/**
	 * Entities without a files folder with attachments of their own keep them
	 */
	public function testOwnAttachmentsStay(): void
	{
		foreach ([EmailTemplate::class, Comment::class] as $cls) {
			$this->assertContains('attachments', $cls::getWritableProperties(), $cls);
			$this->assertNotContains('tmpFiles', $cls::getWritableProperties(), $cls);
		}
	}

	public function testOwnAttachmentsAreSaved(): void
	{
		$blob = Blob::fromString("attachment " . uniqid());
		$blob->name = "a.txt";
		$blob->type = "text/plain";
		$this->assertTrue($blob->save());

		$template = new EmailTemplate();
		$template->setModule(['package' => 'community', 'name' => 'test']);
		$template->name = "WritablePropertiesTest";
		$template->setValues(['attachments' => [['blobId' => $blob->id, 'name' => 'a.txt', 'attachment' => true]]]);
		$this->assertTrue($template->save(), $template->getValidationErrorsAsString());
		try {
			$this->assertSame([$blob->id], array_column(EmailTemplate::findById($template->id)->toArray()['attachments'], 'blobId'));
		} finally {
			EmailTemplate::delete(['id' => $template->id]);
		}
	}
}
