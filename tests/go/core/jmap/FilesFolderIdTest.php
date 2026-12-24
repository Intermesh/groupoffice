<?php

namespace go\core\jmap;

use GO\Base\Exception\AccessDenied;
use GO\Files\Model\Folder;
use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;

/**
 * The files folder of an item gets the permissions of the item and is deleted with it. So a user who may change an item
 * must not be able to give it the folder of someone else.
 */
class FilesFolderIdTest extends TestCase
{
	private $authState;
	private User $user;
	private ?AddressBook $own = null;
	private ?AddressBook $private = null;
	private bool $disableModelCache;

	protected function setUp(): void
	{
		if (!go()->getModule('legacy', 'files') || !go()->getModule('community', 'addressbook')) {
			$this->markTestSkipped('The files and addressbook modules are required');
		}
		$this->authState = go()->getAuthState();
		$this->disableModelCache = \GO::$disableModelCache;
		\GO::$disableModelCache = true;
		$this->actAs(User::ID_SUPER_ADMIN);
		$name = uniqid('folderid');
		$this->user = new User();
		$this->user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		$this->assertTrue($this->user->save(), $this->user->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		if (!isset($this->user)) {
			return;
		}
		$this->actAs(User::ID_SUPER_ADMIN);
		foreach ([$this->own, $this->private] as $book) {
			if ($book) {
				AddressBook::delete(['id' => $book->id]);
			}
		}
		User::delete(['id' => $this->user->id]);
		go()->setAuthState($this->authState);
		\GO::$disableModelCache = $this->disableModelCache;
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function contact(AddressBook $book): Contact
	{
		$contact = new Contact();
		$contact->addressBookId = $book->id;
		$contact->firstName = 'Test';
		$contact->lastName = uniqid();
		$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
		return $contact;
	}

	private function book(array $acl): AddressBook
	{
		$book = new AddressBook();
		$book->name = uniqid('folderid');
		$book->setAcl($acl);
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	public function testAUserCannotTakeTheFolderOfAnotherItem(): void
	{
		$this->own = $this->book([$this->user->getPersonalGroup()->id => Acl::LEVEL_DELETE]);
		$this->private = $this->book([]);
		$mine = $this->contact($this->own);
		$secret = Folder::model()->findForEntity($this->contact($this->private));
		$folderId = (int) $secret->id;
		$subfolderId = (int) $secret->addFolder('secret')->id;

		$this->actAs($this->user->id);
		$set = (new \go\modules\community\addressbook\controller\Contact())->set([
			'update' => [$mine->id => ['filesFolderId' => $folderId, 'jobTitle' => 'Changed']],
			'create' => ['new' => ['addressBookId' => $this->own->id, 'firstName' => 'New', 'filesFolderId' => $folderId]]
		]);

		// the rest of what the client sends is saved, as with other read-only properties
		$mine = Contact::findById($mine->id);
		$this->assertSame('Changed', $mine->jobTitle);
		$this->assertEmpty($mine->filesFolderId);
		$this->assertEmpty(Contact::findById($set['created']['new']['id'])->filesFolderId);

		$this->assertNotSame($folderId, (int) Folder::model()->findForEntityWithPermission($mine)->id);
		$this->expectException(AccessDenied::class);
		Folder::model()->findByPk($subfolderId);
	}

	public function testNoEntityLetsAClientSetIt(): void
	{
		$checked = 0;
		foreach (EntityType::findAll() as $type) {
			$cls = $type->getClassName();
			if (!is_a($cls, Entity::class, true) || !property_exists($cls, 'filesFolderId')) {
				continue;
			}
			$entity = new $cls();
			$entity->setValues(['filesFolderId' => 5]);
			$this->assertEmpty($entity->filesFolderId ?? null, $cls);
			$this->assertArrayHasKey('filesFolderId', array_flip($cls::getReadableProperties()), $cls);
			$checked++;
		}
		$this->assertGreaterThan(3, $checked);
	}

	public function testNoModelOfTheOldFrameworkEither(): void
	{
		$model = new \GO\Base\Model\User();
		$this->assertArrayHasKey('files_folder_id', $model->getColumns());
		$model->setAttributes(['files_folder_id' => 5, 'username' => 'changed'], true);
		$this->assertSame('changed', $model->username);
		$this->assertEmpty($model->files_folder_id);
	}
}
