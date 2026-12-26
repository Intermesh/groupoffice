<?php
namespace go\core;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\Link;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use GO\Files\Model\File;
use GO\Files\Model\Folder;
use PHPUnit\Framework\TestCase;

/**
 * Users write templates themselves, for example for contact labels. A template may only show what the user can read
 * through the API.
 */
class TemplateParserAclTest extends TestCase
{
	private static $authState;
	private static bool $ignoreAcl;
	private static bool $disableModelCache;
	private static User $owner;
	private static User $other;
	private static Folder $ownerHome;
	/** Folder in the home folder of the owner that the other user may read */
	private static Folder $shared;
	private static File $privateFile;
	private static AddressBook $privateBook;
	private static AddressBook $sharedBook;
	private static Contact $privateContact;
	private static Contact $sharedContact;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		self::$ignoreAcl = \GO::$ignoreAclPermissions;
		// cached models keep the permission level of the user that loaded them
		self::$disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		\GO::$ignoreAclPermissions = false;

		try {
			self::actAs(User::ID_SUPER_ADMIN);
			self::$owner = self::createUser('tplowner');
			self::$other = self::createUser('tplother');
			$otherGroupId = self::$other->getPersonalGroup()->id;

			self::actAs(self::$owner->id);
			self::$ownerHome = Folder::model()->findHomeFolder(\GO\Base\Model\User::model()->findByPk(self::$owner->id));
			file_put_contents(self::$ownerHome->fsFolder->path() . '/private.txt', 'private content');
			self::$privateFile = self::$ownerHome->addFile('private.txt', true);

			self::$shared = self::$ownerHome->addFolder('shared');
			$acl = self::$shared->setNewAcl(self::$owner->id);
			$acl->addGroup(\GO\Base\Model\Group::model()->findSingleByAttribute('isUserGroupFor', self::$other->id)->id, \GO\Base\Model\Acl::READ_PERMISSION);
			self::$shared->save();

			self::$privateBook = new AddressBook();
			self::$privateBook->name = uniqid('private');
			self::$privateBook->setAcl([self::$owner->getPersonalGroup()->id => Acl::LEVEL_MANAGE]);
			self::assertTrue(self::$privateBook->save());

			self::$sharedBook = new AddressBook();
			self::$sharedBook->name = uniqid('shared');
			self::$sharedBook->setAcl([self::$owner->getPersonalGroup()->id => Acl::LEVEL_MANAGE, $otherGroupId => Acl::LEVEL_WRITE]);
			self::assertTrue(self::$sharedBook->save());

			self::$privateContact = self::createContact(self::$privateBook, 'Secret');
			self::$sharedContact = self::createContact(self::$sharedBook, 'Shared');
			Link::create(self::$sharedContact, self::$privateContact);
			// Write the changes for sync now: they refer to the ACLs that are deleted afterwards
			\go\core\orm\EntityType::push();
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;

		try {
			\go\core\orm\EntityType::push();
			if (isset(self::$ownerHome)) {
				self::$ownerHome->delete(true);
			}
			$bookIds = [];
			foreach (['privateBook', 'sharedBook'] as $prop) {
				if (isset(self::$$prop->id)) {
					$bookIds[] = self::$$prop->id;
				}
			}
			if ($bookIds) {
				AddressBook::delete(['id' => $bookIds]);
			}
			$ids = [];
			foreach (['owner', 'other'] as $prop) {
				if (isset(self::$$prop->id)) {
					$ids[] = self::$$prop->id;
				}
			}
			if ($ids) {
				User::delete(['id' => $ids]);
			}
		} finally {
			// What was deleted leaves changes for sync that refer to ACLs that are gone. Writing those fails in this
			// version, and that would break the tests that run after this one.
			$changes = new \ReflectionProperty(\go\core\orm\EntityType::class, 'changes');
			$changes->setAccessible(true);
			$changes->setValue(null, []);

			go()->setAuthState(self::$authState);
			\GO::session()->setCurrentUser(User::ID_SUPER_ADMIN);
			\GO::$ignoreAclPermissions = self::$ignoreAcl;
			\GO::$disableModelCache = self::$disableModelCache;
		}
	}

	protected function setUp(): void
	{
		\GO::$ignoreAclPermissions = false;
		self::actAs(self::$other->id);
	}

	private static function createUser(string $prefix): User
	{
		$name = uniqid($prefix);
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		if (!$user->save()) {
			throw new \Exception(var_export($user->getValidationErrors(), true));
		}
		return $user;
	}

	private static function createContact(AddressBook $book, string $lastName): Contact
	{
		$contact = new Contact();
		$contact->addressBookId = $book->id;
		$contact->firstName = 'Template';
		$contact->lastName = $lastName;
		if (!$contact->save()) {
			throw new \Exception(var_export($contact->getValidationErrors(), true));
		}
		return $contact;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function parse(string $tpl, array $models = []): string
	{
		$parser = new TemplateParser();
		foreach ($models as $name => $model) {
			$parser->addModel($name, $model);
		}
		return $parser->parse($tpl);
	}

	public function testEntityOnlyReturnsItemsTheUserCanRead(): void
	{
		$tpl = '{{id|entity:AddressBook|prop:name}}';

		$this->assertEquals('', $this->parse($tpl, ['id' => self::$privateBook->id]));
		$this->assertEquals(self::$sharedBook->name, $this->parse($tpl, ['id' => self::$sharedBook->id]));

		self::actAs(self::$owner->id);
		$this->assertEquals(self::$privateBook->name, $this->parse($tpl, ['id' => self::$privateBook->id]));
	}

	public function testRelationOfLegacyRecordDoesntGiveRecordsOfOthers(): void
	{
		// The other user can read the shared folder, but not the home folder above it
		$tpl = 'F={{f.name}};P={{f.parent.name}};P2={{f|prop:parent|prop:name}};[each fl in f.parent.files]FILE={{fl.name}};BLOB={{fl.blob.id}};[/each]';

		$this->assertEquals('F=shared;P=;P2=;', $this->parse($tpl, ['f' => Folder::model()->findByPk(self::$shared->id)]));

		self::actAs(self::$owner->id);
		$this->assertStringStartsWith('F=shared;P=' . self::$ownerHome->name . ';P2=' . self::$ownerHome->name . ';FILE=private.txt;BLOB=', $this->parse($tpl, ['f' => Folder::model()->findByPk(self::$shared->id)]));
	}

	public function testLinksOnlyReturnsItemsTheUserCanRead(): void
	{
		$tpl = '[assign contacts = contact | links:Contact][each c in contacts]{{c.name}};[/each]';

		$contact = Contact::findById(self::$sharedContact->id);
		$this->assertTrue($contact->hasPermissionLevel(Acl::LEVEL_READ));
		$this->assertEquals('', $this->parse($tpl, ['contact' => $contact]));

		self::actAs(self::$owner->id);
		$this->assertEquals('Template Secret;', $this->parse($tpl, ['contact' => Contact::findById(self::$sharedContact->id)]));
	}

	public function testDumpDoesntPrintProtectedProperties(): void
	{
		go()->getDbConnection()->update('core_user', ['recoveryHash' => 'recoverysecret123'], ['id' => self::$owner->id])->execute();
		$hash = go()->getDbConnection()->selectSingleValue('password')->from('core_auth_password')->where(['userId' => self::$owner->id])->single();
		$this->assertNotEmpty($hash);

		self::actAs(User::ID_SUPER_ADMIN);
		$out = $this->parse('[assign u = id | entity:User]{{u|dump}}', ['id' => self::$owner->id]);

		$this->assertStringContainsString(self::$owner->username, $out);
		$this->assertStringNotContainsString($hash, $out);
		$this->assertStringNotContainsString('recoverysecret123', $out);
		$this->assertStringNotContainsString(':protected', $out);
		$this->assertStringNotContainsString(':"go\\', $out, 'private properties are not printed');

		$legacy = $this->parse('{{u|dump}}', ['u' => \GO\Base\Model\User::model()->findByPk(self::$owner->id, false, true)]);
		$this->assertStringContainsString(self::$owner->username, $legacy);
		$this->assertStringNotContainsString('recoverysecret123', $legacy);
		$this->assertStringNotContainsString(':protected', $legacy);
	}

	public function testDumpStillPrintsPlainValues(): void
	{
		$this->assertStringContainsString('string(3) "abc"', $this->parse('{{v|dump}}', ['v' => 'abc']));
		$this->assertStringContainsString('"b"', $this->parse('{{v|dump}}', ['v' => ['a' => 'b']]));
	}

	public function testLinkFromItemOfSomebodyElseIsRefused(): void
	{
		$own = self::createContact(self::$sharedBook, 'Own');

		try {
			$link = new Link();
			$link->setValues([
				'fromEntity' => 'Contact',
				'fromId' => self::$privateContact->id,
				'toEntity' => 'Contact',
				'toId' => $own->id
			]);
			$this->assertFalse($link->hasPermissionLevel(Acl::LEVEL_CREATE), 'The user can\'t read the item the link comes from');

			$link = new Link();
			$link->setValues([
				'fromEntity' => 'Contact',
				'fromId' => self::$sharedContact->id,
				'toEntity' => 'Contact',
				'toId' => $own->id
			]);
			$this->assertTrue($link->hasPermissionLevel(Acl::LEVEL_CREATE));
		} finally {
			Contact::delete(['id' => $own->id]);
		}
	}

	public function testLinksOnlyReturnsItemsTheUserCanRead(): void
	{
		$tpl = '[assign contacts = contact | links:Contact][each c in contacts]{{c.name}};[/each]';

		$contact = Contact::findById(self::$sharedContact->id);
		$this->assertTrue($contact->hasPermissionLevel(Acl::LEVEL_READ));
		$this->assertEquals('', $this->parse($tpl, ['contact' => $contact]));

		self::actAs(self::$owner->id);
		$this->assertEquals('Template Secret;', $this->parse($tpl, ['contact' => Contact::findById(self::$sharedContact->id)]));
	}

	public function testLinkFromItemOfSomebodyElseIsRefused(): void
	{
		$own = self::createContact(self::$sharedBook, 'Own');

		try {
			$link = new Link();
			$link->setValues([
				'fromEntity' => 'Contact',
				'fromId' => self::$privateContact->id,
				'toEntity' => 'Contact',
				'toId' => $own->id
			]);
			$this->assertFalse($link->hasPermissionLevel(Acl::LEVEL_CREATE), 'The user can\'t read the item the link comes from');

			$link = new Link();
			$link->setValues([
				'fromEntity' => 'Contact',
				'fromId' => self::$sharedContact->id,
				'toEntity' => 'Contact',
				'toId' => $own->id
			]);
			$this->assertTrue($link->hasPermissionLevel(Acl::LEVEL_CREATE));
		} finally {
			Contact::delete(['id' => $own->id]);
		}
	}
}
