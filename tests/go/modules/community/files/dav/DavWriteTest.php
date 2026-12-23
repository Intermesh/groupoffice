<?php

namespace go\modules\community\files\dav;

use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileVersion;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/DavTestCase.php';

/**
 * Changing files and folders through WebDAV, with the checks of the web
 */
class DavWriteTest extends DavTestCase
{
	private function send(User $user, string $method, string $path, array $headers = [], string $body = ''): int
	{
		return $this->dav($user->id, $method, $this->shared($path), $headers, $body)['status'];
	}

	/** MOVE or COPY within the test folder */
	private function transfer(User $user, string $method, string $from, string $to, array $headers = []): int
	{
		$destination = '/webdav/' . implode('/', array_map('rawurlencode', explode('/', $this->shared($to))));
		return $this->send($user, $method, $from, ['Destination' => $destination] + $headers);
	}

	private function find(string $name, ?string $parentId = null): ?FileNode
	{
		return FileNode::find()->where('node.name', '=', $name)->andWhere('node.parentId', '=', $parentId ?? $this->root->id)->single() ?: null;
	}


	/** The content of a file in the test folder, null when it isn't there */
	private function contentOf(string $name, ?string $parentId = null): ?string
	{
		$node = $this->find($name, $parentId);
		return $node ? \go\core\fs\Blob::findById($node->blobId)->getFile()->getContents() : null;
	}

	private function versions(string $id): array
	{
		return array_map(fn($v) => \go\core\fs\Blob::findById($v->blobId)->getFile()->getContents(),
			FileVersion::find()->where('nodeId', '=', $id)->orderBy(['version' => 'ASC'])->all());
	}

	public function testUpload(): void
	{
		$response = $this->dav(self::$writer->id, 'PUT', $this->shared('new.txt'), [], 'first');
		$this->assertSame(201, $response['status'], $response['body']);
		$node = $this->find('new.txt');
		$this->assertSame('"' . $node->blobId . '"', $response['headers']['etag']);
		$this->assertSame('text/plain', $node->mediaType);
		$this->assertSame((string) self::$writer->id, (string) $node->createdBy);

		$this->assertSame(204, $this->send(self::$writer, 'PUT', 'new.txt', [], 'second'));
		$this->assertSame('second', $this->contentOf('new.txt'));
		$this->assertSame($node->id, $this->find('new.txt')->id);
		$this->assertSame(['first'], $this->versions($node->id));
	}

	public function testAnEmptyFirstUploadIsNoVersion(): void
	{
		$this->assertSame(201, $this->send(self::$writer, 'PUT', 'new.txt'));
		$response = $this->dav(self::$writer->id, 'PUT', $this->shared('new.txt'), [], 'content');
		$this->assertSame(204, $response['status'], $response['body']);
		$this->assertSame([], $this->versions($this->find('new.txt')->id));
	}

	/**
	 * A connection that breaks must not replace a file with a part of it
	 */
	public function testAPartOfAFileIsRefused(): void
	{
		$this->file('a.txt', $this->root->id);
		$this->assertSame(400, $this->send(self::$writer, 'PUT', 'a.txt', ['Content-Length' => '100'], 'part'));
		$this->assertSame('a.txt', $this->contentOf('a.txt'));
		$this->assertSame(400, $this->send(self::$writer, 'PUT', 'b.txt', ['X-Expected-Entity-Length' => '100'], 'part'));
		$this->assertNull($this->find('b.txt'));
		$this->assertSame(204, $this->send(self::$writer, 'PUT', 'a.txt', ['Content-Length' => '5'], 'whole'));
	}

	public function testNewFolder(): void
	{
		$this->assertSame(201, $this->send(self::$writer, 'MKCOL', 'Folder'));
		$this->assertTrue($this->find('Folder')->isDirectory());
		$this->assertSame(405, $this->send(self::$writer, 'MKCOL', 'Folder'));
		$this->assertSame(409, $this->send(self::$writer, 'MKCOL', 'no/such'));
		$this->assertSame(201, $this->send(self::$writer, 'PUT', 'Folder/a.txt', [], 'x'));
	}

	public function testNames(): void
	{
		$this->assertSame(201, $this->send(self::$writer, 'PUT', \Normalizer::normalize('café.txt', \Normalizer::FORM_D), [], 'x'));
		$this->assertNotNull($this->find('café.txt'), 'stored as one character, as on the web');
		$this->assertSame(403, $this->send(self::$writer, 'PUT', str_repeat('a', 256), [], 'x'));
		$this->assertSame(403, $this->send(self::$writer, 'MKCOL', "a\tb"));
		$this->assertSame(403, $this->transfer(self::$writer, 'MOVE', 'café.txt', str_repeat('a', 256)));
	}

	/**
	 * Who may only read can't change anything
	 */
	public function testAReaderCannotChangeAnything(): void
	{
		$folder = $this->folder('Folder', $this->root->id);
		$this->file('a.txt', $this->root->id);
		$this->file('b.txt', $this->root->id);
		$before = $this->tree();

		$this->assertSame(403, $this->send(self::$reader, 'PUT', 'new.txt', [], 'x'));
		$this->assertSame(403, $this->send(self::$reader, 'PUT', 'a.txt', [], 'x'));
		$this->assertSame(403, $this->send(self::$reader, 'MKCOL', 'New'));
		$this->assertSame(403, $this->send(self::$reader, 'DELETE', 'a.txt'));
		$this->assertSame(403, $this->send(self::$reader, 'DELETE', 'Folder'));
		foreach (['MOVE', 'COPY'] as $method) {
			$this->assertSame(403, $this->transfer(self::$reader, $method, 'a.txt', 'c.txt'), $method);
			$this->assertSame(403, $this->transfer(self::$reader, $method, 'a.txt', 'b.txt'), $method . ' over a file');
			$this->assertSame(403, $this->transfer(self::$reader, $method, 'a.txt', 'Folder'), $method . ' over a folder');
			$this->assertSame(403, $this->transfer(self::$reader, $method, 'a.txt', 'Folder/a.txt'), $method . ' to a folder');
		}
		$this->assertSame(403, $this->dav(self::$reader->id, 'DELETE', $this->shared())['status']);
		$this->assertSame($before, $this->tree());

		$this->assertSame(404, $this->send(self::$stranger, 'DELETE', 'a.txt'));
		$this->assertSame(409, $this->send(self::$stranger, 'PUT', 'new.txt', [], 'x'));
		$this->assertSame($before, $this->tree());
	}

	/** Everything in the test folder, to see that nothing changed */
	private function tree(): array
	{
		return go()->getDbConnection()->select('n.id, n.parentId, n.name, n.blobId')->from('files_node', 'n')
			->join('files_node_tree', 't', 't.nodeId = n.id')->where('t.ancestorId', '=', $this->root->id)->orderBy(['n.id' => 'ASC'])->all();
	}

	/**
	 * Write permission is enough to rename, but not to take something out of its folder, as on the web
	 */
	public function testAWriterRenamesButDoesNotMoveOrDelete(): void
	{
		$folder = $this->folder('Folder', $this->root->id);
		$id = $this->file('a.txt', $this->root->id);
		$this->assertSame(201, $this->transfer(self::$writer, 'MOVE', 'a.txt', 'b.txt'));
		$this->assertSame($id, $this->find('b.txt')->id);
		$this->assertSame(403, $this->transfer(self::$writer, 'MOVE', 'b.txt', 'Folder/b.txt'));
		$this->assertSame(403, $this->send(self::$writer, 'DELETE', 'b.txt'));
		$this->assertSame(201, $this->transfer(self::$writer, 'COPY', 'b.txt', 'Folder/b.txt'));
		$this->assertSame(['b.txt', 'Folder'], [$this->find('b.txt')->name, FileNode::findById($folder)->name]);
	}

	public function testMoveAndCopyFolders(): void
	{
		$a = $this->folder('A', $this->root->id);
		$b = $this->folder('B', $this->root->id);
		$file = $this->file('a.txt', $a);

		$this->assertSame(201, $this->transfer(self::$manager, 'COPY', 'A', 'B/Copy'));
		$this->assertSame('a.txt', $this->contentOf('a.txt', $this->find('Copy', $b)->id));
		$this->assertSame(201, $this->transfer(self::$manager, 'COPY', 'A', 'Shallow', ['Depth' => '0']));
		$this->assertFalse($this->find('Shallow')->hasChildren());

		$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', 'A', 'B/A'));
		$this->assertSame($a, $this->find('A', $b)->id);
		$this->assertSame($a, FileNode::findById($file)->parentId);

		$this->assertSame(409, $this->transfer(self::$manager, 'MOVE', 'B', 'B/A/B'), 'into itself');
		$this->assertSame(409, $this->transfer(self::$manager, 'MOVE', 'B/A', 'B'), 'over the folder it is in');
		$this->assertSame($a, $this->find('A', $b)->id);
	}

	public function testDeleteMovesToTheTrash(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', 'a.txt'));
		$this->assertTrue(FileNode::findById($id)->isInTrash());
	}

	public static function temporaryNames(): array
	{
		return array_map(fn($name) => [$name], ['~$report.docx', '._report.docx', '.DS_Store', '~WRL0001.tmp', '1A2B3C4D.tmp', '.~lock.report.odt#', 'lu70363tubt73.tmp']);
	}

	#[DataProvider('temporaryNames')]
	public function testATemporaryFileSkipsTheTrash(string $name): void
	{
		$id = $this->file($name, $this->root->id);
		$this->assertSame(403, $this->send(self::$writer, 'DELETE', $name));
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', $name));
		$this->assertNull(FileNode::findById($id));
	}

	/**
	 * Finder makes an empty file and deletes it before it copies a file on the server
	 */
	public function testAnEmptyFileThatWasJustMadeSkipsTheTrash(): void
	{
		$this->assertSame(201, $this->send(self::$manager, 'PUT', 'copy.txt', [], ''));
		$id = $this->find('copy.txt')->id;
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', 'copy.txt'));
		$this->assertNull(FileNode::findById($id));

		$this->assertSame(201, $this->send(self::$manager, 'PUT', 'old.txt', [], ''));
		$id = $this->find('old.txt')->id;
		go()->getDbConnection()->update('files_node', ['created' => new \DateTime('-1 day')], ['id' => $id])->execute();
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', 'old.txt'));
		$this->assertTrue(FileNode::findById($id)->isInTrash(), 'made longer ago');

		$this->assertSame(201, $this->send(self::$manager, 'PUT', 'emptied.txt', [], 'text'));
		$id = $this->find('emptied.txt')->id;
		$this->assertSame(204, $this->send(self::$manager, 'PUT', 'emptied.txt', [], ''));
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', 'emptied.txt'));
		$this->assertTrue(FileNode::findById($id)->isInTrash(), 'has a version');
	}

	/**
	 * Programs on macOS empty a file before they save it
	 */
	public function testAnEmptyContentIsNoVersion(): void
	{
		$id = $this->file('report.docx', $this->root->id);
		foreach (['', 'second', '', 'third'] as $content) {
			$this->assertSame(204, $this->send(self::$manager, 'PUT', 'report.docx', [], $content));
		}
		$this->assertEqualsCanonicalizing(['report.docx', 'second'], $this->versions($id));
		$this->assertSame('third', $this->contentOf('report.docx'));
	}

	public function testNamesOfUsersAreNotTemporary(): void
	{
		foreach (['20261222', 'notes.tmp', 'lunch.tmp', 'report~.docx', '.htaccess', 'DS_Store', '~plan.docx'] as $name) {
			$this->assertFalse(TemporaryFile::isTemporary($name), $name);
		}
	}

	/**
	 * A program that writes a new file and moves it over the old one: the old one gets the content
	 */
	public function testMoveOverAFileKeepsTheFile(): void
	{
		$id = $this->file('report.docx', $this->root->id);
		$this->assertSame(201, $this->send(self::$manager, 'PUT', 'new', [], 'new content'));
		$new = $this->find('new')->id;

		$this->assertSame(412, $this->transfer(self::$manager, 'MOVE', 'new', 'report.docx', ['Overwrite' => 'F']));
		$this->assertSame(204, $this->transfer(self::$manager, 'MOVE', 'new', 'report.docx'));
		$this->assertSame($id, $this->find('report.docx')->id);
		$this->assertSame('new content', $this->contentOf('report.docx'));
		$this->assertSame(['report.docx'], $this->versions($id));
		$this->assertNull(FileNode::findById($new), 'not in the trash');
	}

	/**
	 * A file with versions of its own isn't thrown away
	 */
	public function testMoveOfAnOlderFileOverAFile(): void
	{
		$this->file('a.txt', $this->root->id);
		$b = $this->file('b.txt', $this->root->id);
		$this->assertSame(204, $this->send(self::$manager, 'PUT', 'b.txt', [], 'edited'));
		$this->assertSame(204, $this->transfer(self::$manager, 'MOVE', 'b.txt', 'a.txt'));
		$this->assertSame('edited', $this->contentOf('a.txt'));
		$this->assertTrue(FileNode::findById($b)->isInTrash());
	}

	public function testCopyOverAFile(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->file('b.txt', $this->root->id);
		$this->assertSame(204, $this->transfer(self::$writer, 'COPY', 'b.txt', 'a.txt'));
		$this->assertSame('b.txt', $this->contentOf('a.txt'));
		$this->assertSame('b.txt', $this->contentOf('b.txt'));
		$this->assertSame(['a.txt'], $this->versions($id));
	}

	/**
	 * Something else than a file over a file: what was there goes to the trash
	 */
	public function testReplaceAFolder(): void
	{
		$folder = $this->folder('Folder', $this->root->id);
		$this->file('inner.txt', $folder);
		$a = $this->file('a.txt', $this->root->id);
		$this->assertSame(204, $this->transfer(self::$manager, 'MOVE', 'a.txt', 'Folder'));
		$this->assertSame($a, $this->find('Folder')->id);
		$this->assertTrue(FileNode::findById($folder)->isInTrash());
	}

	/**
	 * Nothing is lost when the second half can't be done
	 */
	public function testAFailedReplaceChangesNothing(): void
	{
		$private = $this->folder('Private', $this->root->id, ['acl' => [self::$manager->getPersonalGroup()->id => Acl::LEVEL_READ]]);
		$this->file('a.txt', $private);
		$folder = $this->folder('Folder', $this->root->id);
		$before = $this->tree();
		$this->assertSame(403, $this->transfer(self::$manager, 'MOVE', 'Private/a.txt', 'Folder'));
		$this->assertSame($before, $this->tree());
		$this->assertFalse(FileNode::findById($folder)->isInTrash());
	}

	public static function backupNames(): array
	{
		return ['Word' => ['~WRD0000.tmp', '~WRL0001.tmp'], 'Excel' => ['A1B2C3D4', '5E6F7A8B.tmp']];
	}

	/**
	 * How Office saves on a network drive: the document keeps its ID and versions
	 */
	#[DataProvider('backupNames')]
	public function testSaveOfOffice(string $new, string $backup): void
	{
		$id = $this->file('report.docx', $this->root->id);
		foreach (['second', 'third'] as $content) {
			$this->assertSame(201, $this->send(self::$manager, 'PUT', $new, [], $content));
			$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', 'report.docx', $backup));
			$this->assertNull($this->find('report.docx'));
			$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', $new, 'report.docx'));

			$this->assertSame($id, $this->find('report.docx')->id);
			$this->assertSame($content, $this->contentOf('report.docx'));
			$this->assertNotNull($this->contentOf($backup), 'Office deletes it');
			$this->assertNull($this->find($new));
			$this->assertSame(204, $this->send(self::$manager, 'DELETE', $backup));
			$this->assertNull($this->find($backup));
		}
		$this->assertSame(['report.docx', 'second'], $this->versions($id));
	}

	/**
	 * A user who renames a document and gives another one its name
	 */
	public function testRenamesOfAUserAreNoSave(): void
	{
		$old = $this->file('report.docx', $this->root->id);
		$new = $this->file('concept.docx', $this->root->id);
		$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', 'report.docx', 'report old.docx'));
		$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', 'concept.docx', 'report.docx'));
		$this->assertSame([$old, $new], [$this->find('report old.docx')->id, $this->find('report.docx')->id]);
	}

	public function testALockOfAnotherUser(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->file('b.txt', $this->root->id);
		self::actAs(self::$writer->id);
		FileNode::findById($id)->lock('test-lock');
		self::actAs(User::ID_SUPER_ADMIN);

		$this->assertSame(423, $this->send(self::$manager, 'PUT', 'a.txt', [], 'x'));
		$this->assertSame(423, $this->send(self::$manager, 'DELETE', 'a.txt'));
		$this->assertSame(423, $this->transfer(self::$manager, 'MOVE', 'a.txt', 'c.txt'));
		$this->assertSame(423, $this->transfer(self::$manager, 'MOVE', 'b.txt', 'a.txt'));
		$this->assertSame('a.txt', $this->contentOf('a.txt'));
		$this->assertSame('b.txt', $this->contentOf('b.txt'));
	}

	public function testTheQuota(): void
	{
		$user = User::findById(self::$writer->id);
		$user->disk_quota = 1;
		$this->assertTrue($user->save());
		try {
			$home = self::$writer->username . '/big.bin';
			$this->assertSame(507, $this->dav(self::$writer->id, 'PUT', $home, [], str_repeat('x', 1024 * 1024 + 1))['status']);
			$this->assertSame(404, $this->dav(self::$writer->id, 'GET', $home)['status']);
			$this->assertSame(201, $this->dav(self::$writer->id, 'PUT', $home, [], 'small')['status']);
		} finally {
			$user->disk_quota = null;
			$user->save();
		}
	}

	/**
	 * The home folder, Shared and what's in the root stay where they are
	 */
	public function testTheRootStays(): void
	{
		$this->file('a.txt', $this->root->id);
		$home = self::$manager->username;
		$this->assertSame(403, $this->dav(self::$manager->id, 'DELETE', $home)['status']);
		$this->assertSame(403, $this->dav(self::$manager->id, 'MOVE', $home, ['Destination' => '/webdav/other'])['status']);
		foreach (['MOVE', 'COPY'] as $method) {
			$this->assertSame(403, $this->dav(self::$manager->id, $method, $this->shared('a.txt'), ['Destination' => '/webdav/' . $home])['status']);
			$this->assertSame(403, $this->dav(self::$manager->id, $method, $this->shared('a.txt'), ['Destination' => '/webdav/a.txt'])['status']);
			$this->assertSame(403, $this->dav(self::$manager->id, $method, $home, ['Destination' => '/webdav/' . $this->shared()])['status'], 'over a shared folder');
		}
		$this->assertNotNull($this->find('a.txt'));
		$this->assertFalse(FileNode::findById($this->root->id)->isInTrash());
	}

	/**
	 * A contact without a folder gets one with the first file, when the user may write in the address book
	 */
	public function testTheFolderOfAContact(): void
	{
		$book = new AddressBook();
		$book->name = uniqid('book');
		$book->setAcl([self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE, self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->assertTrue($book->save());
		$contact = new Contact();
		$contact->setValues(['addressBookId' => $book->id, 'firstName' => 'John', 'lastName' => 'Doe', 'isOrganization' => false]);
		$this->assertTrue($contact->save());
		try {
			$path = 'addressbook/' . $book->name . '/contacts/D/Doe, John (' . $contact->id . ')';
			$this->assertSame(403, $this->dav(self::$reader->id, 'PUT', $path . '/a.txt', [], 'x')['status']);
			$this->assertNull(Contact::findById($contact->id)->filesFolderId, 'a reader makes no folder');

			$this->assertSame(201, $this->dav(self::$writer->id, 'PUT', $path . '/a.txt', [], 'x')['status']);
			$this->assertSame(['a.txt'], $this->listing(self::$reader->id, $path));
			$this->assertNotNull(Contact::findById($contact->id)->filesFolderId);

			$this->assertSame(403, $this->dav(self::$writer->id, 'DELETE', $path)['status']);
			$this->assertSame(403, $this->dav(self::$writer->id, 'MOVE', $path, ['Destination' => '/webdav/' . $this->shared('x')])['status']);
			$this->assertSame(403, $this->dav(self::$writer->id, 'PUT', 'addressbook/' . $book->name . '/a.txt', [], 'x')['status']);
		} finally {
			$folder = FilesService::system()->entityFolder($book, false);
			AddressBook::delete(['id' => $book->id]);
			if ($folder) {
				FileNode::delete(['id' => $folder->id]);
			}
		}
	}
}
