<?php

namespace go\modules\legacy\files;

use go\core\auth\TemporaryState;
use go\core\model\User;
use GO\Base\Exception\NotFound;
use GO\Files\Controller\FolderController;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

class FolderListTest extends TestCase
{
	/**
	 * Listing a folder that doesn't exist must give a "not found" error instead of a PHP error about reading a
	 * property of false (#38403)
	 */
	public function testListMissingFolderThrowsNotFound(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);

		try {
			$controller = new FolderController();
			$method = new \ReflectionMethod($controller, 'actionList');

			$this->expectException(NotFound::class);
			$method->invoke($controller, ['folder_id' => 2147483647]);
		} finally {
			go()->setAuthState($authState);
		}
	}

	/**
	 * A WebDAV lock that expired, like when Office didn't unlock the file after closing it, must not show as locked in
	 * the file list. An active lock must (#38430)
	 */
	public function testExpiredLockIsNotListedAsLocked(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		$homeFolder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN));
		$folder = $homeFolder->addFolder(uniqid('locktest'));

		try {
			file_put_contents($folder->fsFolder->path() . '/expired.docx', 'content');
			$expired = $folder->addFile('expired.docx');
			$expired->lock('expired-dav-token');
			$expired->lock_expires_at = time() - 60;
			$this->assertTrue($expired->save(true));

			file_put_contents($folder->fsFolder->path() . '/active.docx', 'content');
			$active = $folder->addFile('active.docx');
			$active->lock('active-dav-token');
			$this->assertTrue($active->save(true));

			$controller = new FolderController();
			$method = new \ReflectionMethod($controller, 'actionList');
			$response = $method->invoke($controller, ['folder_id' => $folder->id]);

			$lockedUserIds = [];
			foreach ($response['results'] as $record) {
				$lockedUserIds[$record['name']] = $record['locked_user_id'];
			}

			$this->assertEquals(0, $lockedUserIds['expired.docx']);
			$this->assertEquals(User::ID_SUPER_ADMIN, $lockedUserIds['active.docx']);
		} finally {
			$folder->delete(true);
			\GO::$disableModelCache = $disableModelCache;
			go()->setAuthState($authState);
		}
	}

	/**
	 * The grid saves its sort per user. Sorting on a column without a database column, like Path, Creator or Modifier,
	 * must not break the listing (#38477)
	 */
	public function testSortOnColumnWithoutDatabaseColumnListsFiles(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
		$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;

		$homeFolder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN));
		$folder = $homeFolder->addFolder(uniqid('sorttest'));

		try {
			$folder->addFolder('sub');
			file_put_contents($folder->fsFolder->path() . '/file.txt', 'content');
			$folder->addFile('file.txt');

			$controller = new FolderController();
			$method = new \ReflectionMethod($controller, 'actionList');

			foreach (['path', 'username', 'musername'] as $sort) {
				$response = $method->invoke($controller, ['folder_id' => $folder->id, 'sort' => $sort, 'dir' => 'ASC', 'limit' => 50]);
				$names = array_column($response['results'], 'name');
				sort($names);
				$this->assertEquals(['file.txt', 'sub'], $names, 'Sort on ' . $sort);
			}
		} finally {
			$folder->delete(true);
			\GO::$disableModelCache = $disableModelCache;
			go()->setAuthState($authState);
		}
	}

	/**
	 * The tree shows the text of a node as HTML, so names of folders and files are encoded
	 */
	public function testNamesInTreeAreEncoded(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);

		$homeFolder = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(User::ID_SUPER_ADMIN));
		$folder = $homeFolder->addFolder(uniqid('treetest'));

		try {
			$name = '<img src=x onerror=alert(1)>';
			$folder->addFolder($name);
			file_put_contents($folder->fsFolder->path() . '/' . $name . '.txt', 'content');
			$folder->addFile($name . '.txt');

			$method = new \ReflectionMethod(FolderController::class, '_folderToNode');
			$node = $method->invoke(new FolderController(), Folder::model()->findByPk($folder->id), [], true, true);

			$this->assertCount(2, $node['children']);
			foreach ($node['children'] as $child) {
				$this->assertStringNotContainsString('<img', $child['text']);
				$this->assertStringStartsWith('&lt;img src=x onerror=alert(1)&gt;', $child['text']);
			}
		} finally {
			$folder->delete(true);
			go()->setAuthState($authState);
		}
	}
}
