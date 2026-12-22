<?php

namespace go\modules\community\files\dav;

use go\core\model\Acl;
use go\core\model\Module;
use go\core\model\User;
use go\core\util\ArrayObject;
use go\modules\community\files\model\FileNode;

require_once __DIR__ . '/DavTestCase.php';

/**
 * Browsing and downloading through WebDAV, with the permissions of the user
 */
class DavReadTest extends DavTestCase
{
	private static ?string $refuse = null;
	private static bool $listening = false;

	public static function onDownload(FileNode $node): ?bool
	{
		return $node->id === self::$refuse ? false : null;
	}

	protected function tearDown(): void
	{
		self::$refuse = null;
		parent::tearDown();
	}

	private function downloads(string $id): int
	{
		return (int) go()->getDbConnection()->selectSingleValue('COUNT(*)')->from('history_log_entry')
			->where('entityTypeId', '=', FileNode::entityType()->getId())->andWhere('entityId', '=', $id)
			->andWhere('action', '=', 7)->single();
	}

	public function testTheRootHasTheHomeFolderAndShared(): void
	{
		$names = $this->listing(self::$reader->id, '');
		$this->assertSame([self::$reader->username, 'Shared'], array_slice($names, 0, 2));
		$this->assertNotContains('trash', $names);

		$this->assertSame(404, $this->dav(self::$reader->id, 'PROPFIND', self::$writer->username, ['Depth' => '0'])['status'],
			'The home folder of someone else');
		$this->assertSame(404, $this->dav(self::$reader->id, 'PROPFIND', 'users', ['Depth' => '0'])['status']);
	}

	public function testFoldersAndFilesAreListed(): void
	{
		$sub = $this->folder('Sub', $this->root->id);
		$this->file('b.txt', $this->root->id);
		$this->file('a & é.txt', $this->root->id);
		$this->file('deep.txt', $sub);

		$this->assertContains($this->root->name, $this->listing(self::$reader->id, 'Shared'));
		$this->assertSame(['Sub', 'a & é.txt', 'b.txt'], $this->listing(self::$reader->id, $this->shared()));
		$this->assertSame(['deep.txt'], $this->listing(self::$reader->id, $this->shared('Sub')));
	}

	public function testWhatTheUserCannotReadIsNotThere(): void
	{
		$private = $this->folder('Private', $this->root->id, ['acl' => [self::$writer->getPersonalGroup()->id => Acl::LEVEL_READ,
			self::$reader->getPersonalGroup()->id => null]]);
		$this->file('secret.txt', $private);

		$this->assertSame(['Private'], $this->listing(self::$writer->id, $this->shared()));
		$this->assertSame([], $this->listing(self::$reader->id, $this->shared()));
		foreach (['Private', 'Private/secret.txt'] as $path) {
			$this->assertSame(404, $this->dav(self::$reader->id, 'PROPFIND', $this->shared($path), ['Depth' => '0'])['status'], $path);
			$this->assertSame(404, $this->dav(self::$reader->id, 'GET', $this->shared($path))['status'], $path);
		}

		$this->assertNotContains($this->root->name, $this->listing(self::$stranger->id, 'Shared'));
		$this->assertSame(404, $this->dav(self::$stranger->id, 'PROPFIND', $this->shared(), ['Depth' => '0'])['status']);
	}

	/**
	 * A folder that is shared inside a private one is in Shared itself
	 */
	public function testASharedFolderInAPrivateFolder(): void
	{
		$private = $this->folder('Private', $this->root->id, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
		$name = uniqid('inner');
		$inner = $this->folder($name, $private, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$this->file('x.txt', $inner);

		$this->assertSame(['x.txt'], $this->listing(self::$reader->id, 'Shared/' . $name));
	}

	public function testSharedFoldersWithTheSameName(): void
	{
		$name = uniqid('same');
		$ids = [];
		foreach (['A', 'B'] as $parent) {
			$private = $this->folder($parent, $this->root->id, ['acl' => [self::$reader->getPersonalGroup()->id => null]]);
			$ids[$parent] = $this->folder($name, $private, ['acl' => [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]]);
			$this->file($parent . '.txt', $ids[$parent]);
		}

		$this->assertSame(['A.txt'], $this->listing(self::$reader->id, 'Shared/' . $name));
		$this->assertSame(['B.txt'], $this->listing(self::$reader->id, 'Shared/' . $name . ' (' . $ids['B'] . ')'));
	}

	public function testDownload(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$path = $this->shared('a.txt');

		$get = $this->dav(self::$reader->id, 'GET', $path);
		$this->assertSame([200, 'a.txt'], [$get['status'], $get['body']]);
		$this->assertSame('5', $get['headers']['content-length']);
		$this->assertStringStartsWith('text/plain', $get['headers']['content-type']);
		$this->assertSame('nosniff', $get['headers']['x-content-type-options']);
		$this->assertSame(1, $this->downloads($id));

		$head = $this->dav(self::$reader->id, 'HEAD', $path);
		$this->assertSame([200, ''], [$head['status'], $head['body']]);
		$this->assertSame(304, $this->dav(self::$reader->id, 'GET', $path, ['If-None-Match' => $get['headers']['etag']])['status']);
		$this->assertSame(1, $this->downloads($id), 'Not a HEAD, or a download of content that the client has');

		$range = $this->dav(self::$reader->id, 'GET', $path, ['Range' => 'bytes=2-3']);
		$this->assertSame([206, 'tx'], [$range['status'], $range['body']]);

		$this->assertSame(404, $this->dav(self::$stranger->id, 'GET', $path)['status']);
	}

	/**
	 * The address has the origin of GroupOffice, so a page with a script must not open in the browser
	 */
	public function testAnHtmlFileIsDownloaded(): void
	{
		$id = $this->file('page.html', $this->root->id);
		$node = FileNode::findById($id);
		$node->mediaType = 'text/html';
		$this->assertTrue($node->save());

		$this->assertStringStartsWith('attachment', $this->dav(self::$reader->id, 'GET', $this->shared('page.html'))['headers']['content-disposition']);
	}

	public function testAListenerCanRefuseADownload(): void
	{
		if (!self::$listening) {
			// only for this request; it only acts while $refuse is set
			FileNode::on(FileNode::EVENT_DOWNLOAD, static::class, 'onDownload');
			self::$listening = true;
		}
		self::$refuse = $this->file('a.txt', $this->root->id);
		$this->assertSame(403, $this->dav(self::$reader->id, 'GET', $this->shared('a.txt'))['status']);
	}

	/**
	 * macOS sends the accents of a name as separate characters
	 */
	public function testNamesOfMacOs(): void
	{
		$this->file('café.txt', $this->root->id);
		$path = \Normalizer::normalize($this->shared('café.txt'), \Normalizer::FORM_D);
		$this->assertSame('café.txt', $this->dav(self::$reader->id, 'GET', $path)['body']);
	}

	/**
	 * The number of queries must not depend on the number of files
	 */
	public function testAListingTakesAFixedNumberOfQueries(): void
	{
		$count = function (): int {
			$before = $this->queries();
			$this->listing(self::$reader->id, $this->shared());
			return $this->queries() - $before;
		};
		$this->file('0.txt', $this->root->id);
		$count();
		$few = $count();
		for ($i = 1; $i <= 10; $i++) {
			$this->file($i . '.txt', $this->root->id);
			$this->folder('folder ' . $i, $this->root->id);
		}
		$this->assertLessThanOrEqual($few + 2, $count());
	}

	private function queries(): int
	{
		return (int) go()->getDbConnection()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(\PDO::FETCH_ASSOC)['Value'];
	}

	public static function virtualFolders(): array
	{
		return ['root' => [''], 'shared' => ['Shared']];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('virtualFolders')]
	public function testVirtualFoldersCannotBeChanged(string $path): void
	{
		$prefix = $path === '' ? '' : $path . '/';
		$this->assertSame(403, $this->dav(self::$reader->id, 'PUT', $prefix . 'new.txt', [], 'x')['status']);
		$this->assertSame(403, $this->dav(self::$reader->id, 'MKCOL', $prefix . 'new')['status']);
		if ($path !== '') {
			$this->assertSame(403, $this->dav(self::$reader->id, 'DELETE', $path)['status']);
			$this->assertSame(403, $this->dav(self::$reader->id, 'MOVE', $path, ['Destination' => '/webdav/Other'])['status']);
		}
	}

	/**
	 * A module adds its folder with an event. It's there for who may use the module and read the folder.
	 */
	public function testAModuleAddsItsFolder(): void
	{
		$folders = function (int $userId, string $module): array {
			self::actAs($userId);
			$folders = new ArrayObject();
			RootDirectory::addModuleFolder($folders, 'community', $module);
			return array_map(fn($folder) => $folder->getName(), $folders->getArray());
		};
		// a module that the users may use and that has no folder yet, so the test folder can have its name
		self::actAs(self::$stranger->id);
		$free = array_filter(['comments', 'bookmarks', 'history', 'tasks', 'notes'], fn($name) =>
			Module::isAvailableFor('community', $name) && !FileNode::find()->where(['name' => $name, 'parentId' => null])->single());
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertNotEmpty($free);
		$module = reset($free);
		$this->root->name = $module;
		$this->assertTrue($this->root->save(), $this->root->getValidationErrorsAsString());

		$this->assertSame([$module], $folders(self::$reader->id, $module));
		$this->assertSame([], $folders(self::$stranger->id, $module), 'may not read the folder');
		$this->assertSame([], $folders(self::$reader->id, 'nosuchmodule'));
	}

	public function testTheEventAddsFoldersToTheRoot(): void
	{
		// only for this request; it only acts while $folder is set
		RootDirectory::on(RootDirectory::EVENT_FOLDERS, static::class, 'onFolders');
		$this->file('a.txt', $this->root->id);
		self::$folder = $this->root;
		try {
			$this->assertContains($this->root->name, $this->listing(self::$reader->id, ''));
			$this->assertSame(['a.txt'], $this->listing(self::$reader->id, $this->root->name));
		} finally {
			self::$folder = null;
		}
	}

	private static ?FileNode $folder = null;

	public static function onFolders(ArrayObject $folders): void
	{
		if (self::$folder) {
			$folders[] = new Directory(self::$folder);
		}
	}
}
