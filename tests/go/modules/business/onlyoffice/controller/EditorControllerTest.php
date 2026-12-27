<?php

namespace go\modules\business\onlyoffice\controller;

use PHPUnit\Framework\TestCase;

class EditorControllerTest extends TestCase
{
	public static function setUpBeforeClass(): void
	{
		if (!class_exists(\go\modules\business\onlyoffice\Module::class)) {
			self::markTestSkipped('The onlyoffice module is required');
		}
	}

	/**
	 * A user who may only read a file gets nothing that changes the document: no comments, tracked changes or forms
	 */
	public function testReadOnlyUserOpensInViewMode(): void
	{
		$mode = EditorController::editorsMode(false, false);
		$this->assertSame('view', $mode);
		$permissions = EditorController::filePermissions(false, $mode);
		foreach (['edit', 'comment', 'review', 'fillForms'] as $name) {
			$this->assertFalse($permissions[$name], $name);
		}

		// Somebody else locked it
		$mode = EditorController::editorsMode(true, true);
		$this->assertSame('view', $mode);
		$permissions = EditorController::filePermissions(true, $mode);
		foreach (['comment', 'review', 'fillForms'] as $name) {
			$this->assertFalse($permissions[$name], $name);
		}

		$mode = EditorController::editorsMode(true, false);
		$this->assertSame('edit', $mode);
		$permissions = EditorController::filePermissions(true, $mode);
		foreach (['edit', 'comment', 'review', 'fillForms'] as $name) {
			$this->assertTrue($permissions[$name], $name);
		}
	}
}
