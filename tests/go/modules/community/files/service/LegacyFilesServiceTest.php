<?php

namespace go\modules\community\files\service;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;

/**
 * What only the implementation on the old files module does. FilesServiceTest has what every implementation does.
 */
class LegacyFilesServiceTest extends TestCase
{
	private $authState;
	private ?NoteBook $noteBook = null;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
	}

	protected function tearDown(): void
	{
		if ($this->noteBook) {
			NoteBook::delete(['id' => $this->noteBook->id]);
		}
		go()->setAuthState($this->authState);
	}

	/**
	 * A file counts for the user who shared the top folder, here the admin who created the note book
	 */
	public function testUsage(): void
	{
		$this->noteBook = new NoteBook();
		$this->noteBook->name = uniqid('legacyfilesservice');
		$this->assertTrue($this->noteBook->save(), $this->noteBook->getValidationErrorsAsString());
		$folder = FilesService::system()->entityFolder($this->noteBook);

		$before = FilesService::system()->usage(User::ID_SUPER_ADMIN);
		FilesService::system()->add($folder->id, str_repeat('x', 1000), 'usage.txt');

		$this->assertSame($before + 1000, FilesService::system()->usage(User::ID_SUPER_ADMIN));
		$this->assertSame(0, FilesService::system()->usage(PHP_INT_MAX), 'a user without files');

		$admin = \GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN, false, true);
		$this->assertEquals($before + 1000, $admin->calculatedDiskUsage()->disk_usage, 'the disk usage of the user is recalculated with it');
	}
}
