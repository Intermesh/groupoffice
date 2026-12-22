<?php

namespace go\modules\community\addressbook\files;

use go\core\fs\File;
use go\core\model\Acl;
use go\core\model\Module;
use go\core\util\StringUtil;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\files\navigation\NavigationItem;
use go\modules\community\files\navigation\NavigationProvider;

/**
 * Contacts in the files module and WebDAV: address book → companies or contacts → first letter → contact
 *
 * The levels are those of the path of the folder of a contact, see {@see Contact::filesPathParts()}. A contact has the
 * permissions of its address book, so who may read an address book may read what's in it.
 */
class ContactNavigation extends NavigationProvider
{
	public function id(): string
	{
		return 'addressbook';
	}

	public function name(): string
	{
		return go()->t("Address book", "community", "addressbook");
	}

	public function webDavName(): string
	{
		return $this->folderName();
	}

	public function folderName(): string
	{
		return AddressBook::FILES_FOLDER;
	}

	public function isAvailable(): bool
	{
		return Module::isAvailableFor('community', 'addressbook');
	}

	public function children(array $path): ?array
	{
		if ($path === []) {
			$books = AddressBook::find()->filter(['permissionLevel' => Acl::LEVEL_READ])->orderBy(['name' => 'ASC', 'id' => 'ASC'])->all();
			return array_map(fn(AddressBook $book) => new NavigationItem((string) $book->id, $book->filesFolderName()), $books);
		}

		$book = ctype_digit($path[0]) ? AddressBook::findById($path[0]) : null;
		if (!$book || !$book->hasPermissionLevel(Acl::LEVEL_READ)) {
			return null;
		}
		if (count($path) === 1) {
			return array_map(fn(string $type) => new NavigationItem($type, $type, null, self::hasContacts($book, $type === Contact::FILES_COMPANIES)),
				[Contact::FILES_COMPANIES, Contact::FILES_CONTACTS]);
		}
		if (!in_array($path[1], [Contact::FILES_COMPANIES, Contact::FILES_CONTACTS], true) || count($path) > 3) {
			return null;
		}

		$isOrganization = $path[1] === Contact::FILES_COMPANIES;
		if (count($path) === 2) {
			return array_map(fn(string $letter) => new NavigationItem($letter, $letter), self::letters($book, $isOrganization));
		}
		$names = self::folderNames($book, $isOrganization, $path[2]);
		return $names === [] ? null : self::contacts($names);
	}

	private static function hasContacts(AddressBook $book, bool $isOrganization): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from('addressbook_contact')
			->where('addressBookId', '=', $book->id)->andWhere('isOrganization', '=', $isOrganization)
			->limit(1)->single();
	}

	/**
	 * The first letters of the folders of the contacts, in order
	 *
	 * The database gives the different first characters of the names, so not every contact is read.
	 *
	 * @return string[]
	 */
	private static function letters(AddressBook $book, bool $isOrganization): array
	{
		[$letters, $other] = self::firstCharacters($book, $isOrganization);
		if ($other) {
			foreach (self::rows($book, $isOrganization, $other) as $row) {
				$letters[] = self::pathParts($isOrganization, $row)[1];
			}
		}
		$letters = array_unique($letters);
		sort($letters, SORT_STRING);
		return $letters;
	}

	/**
	 * The names of the folders of the contacts with a letter, by contact ID
	 *
	 * @return array<int, string>
	 */
	private static function folderNames(AddressBook $book, bool $isOrganization, string $letter): array
	{
		[$letters, $characters] = self::firstCharacters($book, $isOrganization);
		foreach ($letters as $character => $characterLetter) {
			if ($characterLetter === $letter) {
				$characters[] = (string) $character;
			}
		}

		$names = [];
		foreach ($characters ? self::rows($book, $isOrganization, $characters) : [] as $row) {
			[, $rowLetter, $name] = self::pathParts($isOrganization, $row);
			if ($rowLetter === $letter) {
				$names[(int) $row['id']] = $name;
			}
		}
		return $names;
	}

	/**
	 * The parts of the path of a contact, as the files module stores them
	 *
	 * @return string[]
	 */
	private static function pathParts(bool $isOrganization, array $row): array
	{
		return array_map(StringUtil::normalize(...),
			Contact::filesPathParts($isOrganization, $row['name'], $row['firstName'], $row['lastName'], (int) $row['id']));
	}

	/**
	 * The first character of what the folder name is made of, see {@see Contact::filesPathParts()}. It's empty for a
	 * contact without a name.
	 */
	private static function firstCharacterSql(bool $isOrganization): string
	{
		$source = $isOrganization ? "name" : "CONCAT(COALESCE(lastName, ''), ', ')";
		return "IF(name IN ('', '0'), '', LEFT($source, 1)) COLLATE utf8mb4_bin";
	}

	/**
	 * The different first characters of the names
	 *
	 * @return array{0: array<string, string>, 1: string[]} The letters by character, and the characters that can be left
	 *   out of the folder name, like a dot or a space, so the letter depends on the rest of the name
	 */
	private static function firstCharacters(AddressBook $book, bool $isOrganization): array
	{
		$characters = go()->getDbConnection()
			->selectSingleValue('DISTINCT ' . self::firstCharacterSql($isOrganization) . ' AS firstCharacter')
			->from('addressbook_contact')
			->where('addressBookId', '=', $book->id)->andWhere('isOrganization', '=', $isOrganization)
			->all();

		$letters = $other = [];
		foreach ($characters as $character) {
			$character = (string) $character;
			if ($character !== '' && File::stripInvalidChars($character) === $character) {
				// a name of one character, for the rules of the path
				$letters[$character] = self::pathParts($isOrganization,
					['id' => 0, 'name' => $character, 'firstName' => '', 'lastName' => $character])[1];
			} else {
				$other[] = $character;
			}
		}
		return [$letters, $other];
	}

	/**
	 * The contacts with a name that starts with one of the characters
	 *
	 * @param string[] $characters
	 * @return iterable<array{id: int|string, name: ?string, firstName: ?string, lastName: ?string}>
	 */
	private static function rows(AddressBook $book, bool $isOrganization, array $characters): iterable
	{
		$tags = [];
		foreach (array_values($characters) as $i => $character) {
			// all as long: the query builder would find ":char1" in ":char10"
			$tags[sprintf(':char%06d', $i)] = $character;
		}
		return go()->getDbConnection()->select('id, name, firstName, lastName')->from('addressbook_contact')
			->where('addressBookId', '=', $book->id)->andWhere('isOrganization', '=', $isOrganization)
			->andWhere(self::firstCharacterSql($isOrganization) . ' IN (' . implode(', ', array_keys($tags)) . ')')
			->bind($tags);
	}

	/**
	 * @param array<int, string> $names The folder names by contact ID
	 * @return NavigationItem[]
	 */
	private static function contacts(array $names): array
	{
		asort($names, SORT_NATURAL | SORT_FLAG_CASE);
		$contacts = [];
		foreach (Contact::find(['id', 'name', 'addressBookId'], true)->where('id', 'IN', array_keys($names)) as $contact) {
			$contacts[$contact->id] = $contact;
		}
		$items = [];
		foreach ($names as $id => $name) {
			if (isset($contacts[$id])) {
				$items[] = new NavigationItem((string) $id, $name, $contacts[$id]);
			}
		}
		return $items;
	}
}
