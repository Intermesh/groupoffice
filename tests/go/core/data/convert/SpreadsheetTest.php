<?php

namespace go\core\data\convert;

use go\core\auth\TemporaryState;
use go\core\exception\NotFound;
use go\core\fs\File;
use go\core\model\Acl;
use go\core\model\ImportMapping;
use go\core\model\User;
use go\core\data\Model;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;

/**
 * A CSV import that updates existing items may only change items the user may write. Uses notes because a note is an
 * item of a note book with an ACL.
 */
class SpreadsheetTest extends TestCase
{
	private $authState;
	private string $prefix;
	private User $user;

	/** @var NoteBook[] */
	private array $noteBooks = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->prefix = uniqid('csvtest');
		$this->user = new User();
		$this->user->setValues([
			'username' => $this->prefix,
			'displayName' => $this->prefix,
			'email' => $this->prefix . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), $this->user->getValidationErrorsAsString());

		$groupId = $this->user->getPersonalGroup()->id;
		foreach (['write' => Acl::LEVEL_WRITE, 'create' => Acl::LEVEL_CREATE, 'none' => null] as $name => $level) {
			$noteBook = new NoteBook();
			$noteBook->name = $this->prefix . $name;
			if ($level) {
				$noteBook->setAcl([$groupId => $level]);
			}
			$this->assertTrue($noteBook->save(), $noteBook->getValidationErrorsAsString());
			$this->noteBooks[$name] = $noteBook;
		}
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		NoteBook::delete(['id' => array_map(fn($nb) => $nb->id, $this->noteBooks)]);
		User::delete(['id' => $this->user->id]);
		ImportMapping::delete(['checksum' => $this->checksum()]);
		go()->setAuthState($this->authState);
	}

	private function headers(): array
	{
		// A unique header so the import mapping that the import saves can be deleted
		return ['name', 'content', $this->prefix];
	}

	private function checksum(): string
	{
		return md5(implode(",", $this->headers()));
	}

	private function createNote(string $noteBook, string $name): Note
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$note = new Note();
		$note->noteBookId = $this->noteBooks[$noteBook]->id;
		$note->name = $name;
		$note->content = 'original';
		$this->assertTrue($note->save(), $note->getValidationErrorsAsString());
		return $note;
	}

	private function storedNote(Note $note): array
	{
		return go()->getDbConnection()
			->select(['noteBookId', 'content'])
			->from('notes_note')
			->where('id', '=', $note->id)
			->single();
	}

	private function import(array $row, array $params): array
	{
		$file = File::tempFile('csv');
		$fp = $file->open('w');
		fputcsv($fp, $this->headers(), ',', '"', '');
		fputcsv($fp, $row, ',', '"', '');
		fclose($fp);

		go()->setAuthState(new TemporaryState($this->user->id));
		return Note::findConverter('csv')->importFile($file, array_merge([
			'mapping' => [
				'name' => ['csvIndex' => 0, 'fixed' => null],
				'content' => ['csvIndex' => 1, 'fixed' => null]
			]
		], $params));
	}

	private function noteBookNoteCount(string $noteBook): int
	{
		return (int) go()->getDbConnection()
			->selectSingleValue('count(*)')
			->from('notes_note')
			->where('noteBookId', '=', $this->noteBooks[$noteBook]->id)
			->single();
	}

	public function testExportAnswersMissingAndUnreadableIdsTheSame(): void
	{
		// Contacts, because their e-mail addresses (a has-many relation) widen the headers
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$books = [];
		$convertDates = Model::$convertDatesToString;

		try {
			foreach (['read' => Acl::LEVEL_READ, 'none' => null] as $name => $level) {
				$books[$name] = new AddressBook();
				$books[$name]->name = $this->prefix . $name;
				if ($level) {
					$books[$name]->setAcl([$this->user->getPersonalGroup()->id => $level]);
				}
				$this->assertTrue($books[$name]->save(), $books[$name]->getValidationErrorsAsString());
			}

			$readable = $this->createContact($books['read'], 'readable', 1);
			$unreadable = $this->createContact($books['none'], 'secret', 3);
			$missingId = (int) go()->getDbConnection()->selectSingleValue('max(id)')->from('addressbook_contact')->single() + 1000;

			go()->setAuthState(new TemporaryState($this->user->id));
			$withMissing = $this->exportCsv([$readable->id, $missingId]);
			$withUnreadable = $this->exportCsv([$readable->id, $unreadable->id]);

			$this->assertSame($withMissing, $withUnreadable, "A missing and an unreadable id must give the same file");
			$withMissing = explode("\n", trim($withMissing));
			$this->assertCount(3, $withMissing, "Expected a header, one contact and one error row");
			$this->assertStringContainsString($this->prefix . 'readable1@example.com', $withMissing[1]);
			$this->assertStringContainsString((new NotFound())->getMessage(), $withMissing[2]);
		} finally {
			Model::$convertDatesToString = $convertDates;
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			AddressBook::delete(['id' => array_map(fn($b) => $b->id, $books)]);
		}
	}

	private function createContact(AddressBook $book, string $name, int $emailCount): Contact
	{
		$contact = new Contact();
		$contact->addressBookId = $book->id;
		$contact->name = $name;
		$contact->setValues(['emailAddresses' => array_map(
			fn($i) => ['email' => $this->prefix . $name . $i . '@example.com'], range(1, $emailCount)
		)]);
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		return $contact;
	}

	/** Exports contacts as CSV and returns the file contents */
	private function exportCsv(array $ids): string
	{
		$blob = Contact::findConverter('csv')->exportToBlob($ids, [], false);
		$this->assertNotNull($blob);
		return $blob->getFile()->getContents();
	}

	public function testUpdateByDoesNotMoveNoteOfOtherNoteBook(): void
	{
		$name = $this->prefix . 'victim';
		$victim = $this->createNote('none', $name);

		$this->import([$name, 'changed', ''], [
			'updateBy' => 'name',
			'values' => ['noteBookId' => $this->noteBooks['write']->id]
		]);

		$stored = $this->storedNote($victim);
		$this->assertEquals($this->noteBooks['none']->id, $stored['noteBookId']);
		$this->assertSame('original', $stored['content']);
	}

	public function testUpdateByDoesNotChangeNoteUserMayOnlyCreate(): void
	{
		$name = $this->prefix . 'createonly';
		$note = $this->createNote('create', $name);

		$this->import([$name, 'changed', ''], [
			'updateBy' => 'name',
			'values' => ['noteBookId' => $this->noteBooks['create']->id]
		]);

		$this->assertSame('original', $this->storedNote($note)['content']);
		// A new note was added instead
		$this->assertSame(2, $this->noteBookNoteCount('create'));
	}

	public function testUpdateByIdMayNotMoveToNoteBookWithoutAccess(): void
	{
		$note = $this->createNote('write', $this->prefix . 'mine');

		$result = $this->import([$this->prefix . 'mine', 'changed', ''], [
			'updateBy' => 'id',
			'mapping' => [
				'id' => ['csvIndex' => -1, 'fixed' => $note->id],
				'name' => ['csvIndex' => 0, 'fixed' => null],
				'content' => ['csvIndex' => 1, 'fixed' => null]
			],
			'values' => ['noteBookId' => $this->noteBooks['none']->id]
		]);

		$this->assertSame(0, $result['count']);
		$stored = $this->storedNote($note);
		$this->assertEquals($this->noteBooks['write']->id, $stored['noteBookId']);
		$this->assertSame('original', $stored['content']);
	}

	public function testUpdateByUpdatesWritableNote(): void
	{
		$name = $this->prefix . 'writable';
		$note = $this->createNote('write', $name);

		$result = $this->import([$name, 'changed', ''], [
			'updateBy' => 'name',
			'values' => ['noteBookId' => $this->noteBooks['write']->id]
		]);

		$this->assertSame(1, $result['count'], implode("\n", $result['errors']));
		$this->assertSame('changed', $this->storedNote($note)['content']);
		$this->assertSame(1, $this->noteBookNoteCount('write'));
	}
}
