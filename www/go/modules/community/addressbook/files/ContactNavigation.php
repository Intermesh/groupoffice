<?php

namespace go\modules\community\addressbook\files;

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
			return array_map(fn(string $type) => new NavigationItem($type, $type), [Contact::FILES_COMPANIES, Contact::FILES_CONTACTS]);
		}
		if (!in_array($path[1], [Contact::FILES_COMPANIES, Contact::FILES_CONTACTS], true) || count($path) > 3) {
			return null;
		}

		$names = self::folderNames($book, $path[1] === Contact::FILES_COMPANIES);
		if (count($path) === 2) {
			// letters can be keys that PHP made integers of
			return array_map(fn($letter) => new NavigationItem((string) $letter, (string) $letter), array_keys($names));
		}
		return isset($names[$path[2]]) ? self::contacts($names[$path[2]]) : null;
	}

	/**
	 * The names of the folders of the contacts, by letter and contact ID, in order
	 *
	 * @return array<string, array<int, string>>
	 */
	private static function folderNames(AddressBook $book, bool $isOrganization): array
	{
		$rows = go()->getDbConnection()->select('id, name, firstName, lastName')->from('addressbook_contact')
			->where('addressBookId', '=', $book->id)->andWhere('isOrganization', '=', $isOrganization);

		$names = [];
		foreach ($rows as $row) {
			[, $letter, $name] = Contact::filesPathParts($isOrganization, $row['name'], $row['firstName'], $row['lastName'], (int) $row['id']);
			// as the files module stores it
			$names[StringUtil::normalize($letter)][(int) $row['id']] = StringUtil::normalize($name);
		}
		ksort($names, SORT_STRING);
		return $names;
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
