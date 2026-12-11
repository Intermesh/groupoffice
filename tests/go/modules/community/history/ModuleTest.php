<?php

namespace go\modules\community\history;

use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\history\model\LogEntry;
use PHPUnit\Framework\TestCase;

class ModuleTest extends TestCase
{
	private AddressBook $addressBook;

	protected function setUp(): void
	{
		$this->addressBook = new AddressBook();
		$this->addressBook->name = "History test";
		$this->assertTrue($this->addressBook->save());
	}

	protected function tearDown(): void
	{
		AddressBook::delete(['id' => $this->addressBook->id]);
		LogEntry::delete(LogEntry::find()
			->where('entityTypeId', '=', AddressBook::entityType()->getId())
			->andWhere('entityId', '=', $this->addressBook->id));
	}

	/**
	 * @return string[] The actions logged for the address book, oldest first
	 */
	private function loggedActions(): array
	{
		$entries = LogEntry::find()
			->where('entityTypeId', '=', AddressBook::entityType()->getId())
			->andWhere('entityId', '=', $this->addressBook->id)
			->orderBy(['id' => 'ASC'])
			->all();

		return array_map(fn(LogEntry $e) => $e->getAction(), $entries);
	}

	public function testSaveWithoutChangesIsNotLogged()
	{
		$addressBook = AddressBook::findById($this->addressBook->id);
		$this->assertTrue($addressBook->save());

		$this->assertEquals(['create'], $this->loggedActions());
	}

	public function testChangeIsLogged()
	{
		$addressBook = AddressBook::findById($this->addressBook->id);
		$addressBook->name = "History test changed";
		$this->assertTrue($addressBook->save());

		$this->assertEquals(['create', 'update'], $this->loggedActions());
	}

	public function testSharingChangeIsLogged()
	{
		$addressBook = AddressBook::findById($this->addressBook->id);
		$addressBook->setAcl([Group::ID_INTERNAL => Acl::LEVEL_READ]);
		$this->assertTrue($addressBook->save());

		$this->assertEquals(['create', 'update'], $this->loggedActions());
	}

	public function testOwnershipChangeIsLogged()
	{
		$addressBook = AddressBook::findById($this->addressBook->id);
		$oldOwner = $addressBook->createdBy;
		$newOwner = User::find()->where('id', '!=', $oldOwner)->selectSingleValue('id')->single();
		$addressBook->createdBy = $newOwner;
		$this->assertTrue($addressBook->save());

		$this->assertEquals(['create', 'update'], $this->loggedActions());

		$entry = LogEntry::find()
			->where('entityTypeId', '=', AddressBook::entityType()->getId())
			->andWhere('entityId', '=', $this->addressBook->id)
			->orderBy(['id' => 'DESC'])
			->single();
		$this->assertEquals(['createdBy' => [$newOwner, $oldOwner]], json_decode($entry->changes, true));
	}
}
