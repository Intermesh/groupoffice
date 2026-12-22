<?php

namespace go\modules\community\addressbook\files;

use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\files\dav\RootDirectory;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\model\FileNodeTestCase;
use go\modules\community\files\navigation\Navigation;
use go\modules\community\files\service\FilesService;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Tree;

require_once __DIR__ . '/../../files/model/FileNodeTestCase.php';

/**
 * Contacts in the files module and WebDAV, in the structure of the paths of their folders
 */
class ContactNavigationTest extends FileNodeTestCase
{
	private AddressBook $book;
	private AddressBook $private;
	/** @var int[] Folders to remove */
	private array $folderIds = [];

	protected function setUp(): void
	{
		parent::setUp();
		$this->book = $this->book([self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
		$this->private = $this->book([]);
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		AddressBook::delete(['id' => [$this->book->id, $this->private->id]]);
		if ($this->folderIds) {
			FileNode::delete(['id' => $this->folderIds]);
		}
		parent::tearDown();
	}

	private function book(array $acl): AddressBook
	{
		$book = new AddressBook();
		$book->name = uniqid('book');
		$book->setAcl($acl);
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	private function contact(AddressBook $book, array $values): Contact
	{
		$contact = new Contact();
		$contact->setValues($values + ['addressBookId' => $book->id, 'isOrganization' => false]);
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		return $contact;
	}

	private function folderOf(AddressBook|Contact $entity): FileNode
	{
		$folder = FileNode::findById((string) FilesService::system()->entityFolder($entity)->id);
		if ($entity instanceof AddressBook) {
			$this->folderIds[] = $folder->id;
		}
		return $folder;
	}

	/** @return string[]|null */
	private function names(int $userId, string $path): ?array
	{
		self::actAs($userId);
		try {
			return array_map(fn($node) => $node->getName(), (new Tree(new RootDirectory()))->getNodeForPath($path)->getChildren());
		} catch (NotFound) {
			return null;
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}

	/**
	 * Every contact is at the path that its folder has or will get
	 */
	public function testTheStructureIsThatOfThePaths(): void
	{
		$contacts = [
			$this->contact($this->book, ['firstName' => 'John', 'lastName' => 'doe']),
			$this->contact($this->book, ['firstName' => 'Éva', 'lastName' => 'Émile']),
			$this->contact($this->book, ['firstName' => 'Only']),
			$this->contact($this->book, ['firstName' => '1', 'lastName' => '2 / three']),
			$this->contact($this->book, ['firstName' => 'Dot', 'lastName' => '.dotted']),
			$this->contact($this->book, ['firstName' => 'Quote', 'lastName' => '"Quoted"']),
			$this->contact($this->book, ['firstName' => 'Zero', 'lastName' => '0zero']),
			$this->contact($this->book, ['name' => 'Acme: "Inc"', 'isOrganization' => true]),
			$this->contact($this->book, ['name' => '"apple"', 'isOrganization' => true]),
		];
		$paths = [];
		foreach ($contacts as $contact) {
			// before it has a folder
			$parts = Contact::filesPathParts($contact->isOrganization, $contact->name, $contact->firstName, $contact->lastName, $contact->id);
			$path = 'addressbook/' . $this->book->name . '/' . implode('/', $parts);
			$this->assertSame([], $this->names(self::$reader->id, $path), $path);
			$paths[] = [$path, $contact];
		}
		$this->folderOf($this->book);
		foreach ($paths as [$path, $contact]) {
			$folder = $this->folderOf($contact);
			$this->assertSame($path, FilesService::system()->folderPath((int) $folder->id));
			$this->file('file.txt', $folder->id);
			$this->assertSame(['file.txt'], $this->names(self::$reader->id, $path), $path);
		}

		$book = 'addressbook/' . $this->book->name;
		$this->assertSame(['companies', 'contacts'], $this->names(self::$reader->id, $book));
		$this->assertSame(['A'], $this->names(self::$reader->id, $book . '/companies'));
		$letters = array_values(array_unique(array_map(fn($p) => explode('/', $p[0])[3], array_filter($paths, fn($p) => !$p[1]->isOrganization))));
		$this->assertEqualsCanonicalizing($letters, $this->names(self::$reader->id, $book . '/contacts'));
		$this->assertCount(2, $this->names(self::$reader->id, $book . '/contacts/D'), 'every folder is there once');
	}

	/**
	 * Characters that a folder name can't start with, so the letter is the one after it
	 */
	public function testManyNamesThatStartWithOtherCharacters(): void
	{
		$characters = ['.', '/', ':', '*', '?', '"', '<', '>', '|', '\\', '0'];
		foreach ($characters as $i => $character) {
			$this->contact($this->book, ['name' => $character . 'x' . $i, 'isOrganization' => true]);
		}
		$companies = 'addressbook/' . $this->book->name . '/companies';
		$this->assertSame(['0 no last name', 'X'], $this->names(self::$reader->id, $companies));
		$this->assertCount(count($characters) - 1, $this->names(self::$reader->id, $companies . '/X'));
		$this->assertCount(1, $this->names(self::$reader->id, $companies . '/0 no last name'));
	}

	/**
	 * What users put in the folders of the levels stays visible
	 */
	public function testOtherFilesInTheFolders(): void
	{
		$contact = $this->contact($this->book, ['firstName' => 'John', 'lastName' => 'Doe']);
		$folder = $this->folderOf($this->book);
		$letter = FileNode::findById($this->folderOf($contact)->parentId);
		$this->file('book.txt', $folder->id);
		$this->file('letter.txt', $letter->id);

		$book = 'addressbook/' . $this->book->name;
		$this->assertSame(['companies', 'contacts', 'book.txt'], $this->names(self::$reader->id, $book));
		$this->assertSame(['Doe, John (' . $contact->id . ')', 'letter.txt'], $this->names(self::$reader->id, $book . '/contacts/D'));
	}

	public function testOnlyWhatTheUserMayRead(): void
	{
		$secret = $this->contact($this->private, ['firstName' => 'Jane', 'lastName' => 'Secret']);
		$this->folderOf($this->private);
		$this->folderOf($secret);

		$this->assertContains($this->book->name, $this->names(self::$reader->id, 'addressbook'));
		$this->assertNotContains($this->private->name, $this->names(self::$reader->id, 'addressbook'));
		$this->assertNotContains($this->book->name, $this->names(self::$stranger->id, 'addressbook'));
		$this->assertNull($this->names(self::$reader->id, 'addressbook/' . $this->private->name));

		self::actAs(self::$reader->id);
		$id = 'addressbook/' . $this->private->id;
		foreach ([$id, $id . '/contacts', $id . '/contacts/S', 'addressbook/x', 'addressbook/' . $this->book->id . '/other',
			'addressbook/' . $this->book->id . '/contacts/Q'] as $path) {
			$this->assertNull(Navigation::children($path), $path);
		}
	}

	/**
	 * The web shows the same levels, and a contact leads to its folder
	 */
	public function testNavigationOfTheWeb(): void
	{
		$contact = $this->contact($this->book, ['firstName' => 'John', 'lastName' => 'Doe']);
		$level = 'addressbook/' . $this->book->id . '/contacts/D';

		$item = $this->call(self::$reader->id, 'FileNode/navigation', ['id' => $level])['list'][0];
		$this->assertSame(['Doe, John (' . $contact->id . ')', 'Contact', (string) $contact->id, null],
			[$item['name'], $item['entity'], $item['entityId'], $item['folderId']]);

		$this->folderOf($this->book);
		$folder = $this->folderOf($contact);
		$item = $this->call(self::$reader->id, 'FileNode/navigation', ['id' => $level])['list'][0];
		$this->assertSame($folder->id, $item['folderId']);
	}

	public function testATypeWithoutContactsHasNoChildren(): void
	{
		$this->contact($this->book, ['name' => 'Acme', 'isOrganization' => true]);
		$types = array_map(fn($item) => $item->hasChildren, (new ContactNavigation())->children([(string) $this->book->id]));
		$this->assertSame([true, false], $types);
	}
}
