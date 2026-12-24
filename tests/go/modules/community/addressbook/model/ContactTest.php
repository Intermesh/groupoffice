<?php

namespace go\modules\community\addressbook\model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;

class ContactTest extends TestCase {	

  private function getAddressBook() {
    $addressBook = AddressBook::find()->where(['name' => 'Test'])->single();
    if(!$addressBook) {
      $addressBook = new AddressBook();
      $addressBook->name = "Test";
      $success = $addressBook->save();

      $this->assertEquals(true, $success);
    }
    return $addressBook;
  }

  public function testContact() {
    $addressBook = $this->getAddressBook();

    $contact = new Contact();
    $contact->addressBookId = $addressBook->id;
    $contact->firstName = "John";
    $contact->lastName = "Doe";
    $contact->emailAddresses[0] = (new EmailAddress($contact))->setValues(['email' => 'john@doe.test', 'type' => EmailAddress::TYPE_HOME]);
		$contact->addresses[0] = $a = new Address($contact);

    $a->address =	"Street 1";
    $a->city = "Den Bosch";    
    $a->zipCode = "5222 AE";					
    $a->countryCode = "NL";
    
    $success = $contact->save();

    $this->assertEquals(true, $success);

    $contact = Contact::findById($contact->id);

    $email = $contact->findEmailByType(EmailAddress::TYPE_HOME);
    $email->type = EmailAddress::TYPE_WORK;

    $address = $contact->findAddressByType(Address::TYPE_POSTAL);
    $address->countryCode = "DE";

    $success = $contact->save();

    $this->assertEquals(true, $success);

    $contact = Contact::findById($contact->id);

    $this->assertEquals(EmailAddress::TYPE_WORK, $contact->emailAddresses[0]->type);
    $this->assertEquals("DE", $contact->addresses[0]->countryCode);

    
    $this->assertEquals(true, $success);

		return $contact;

  }

  public function testDoubleSave() {

    $addressBook = $this->getAddressBook();
    
    $contact = new Contact();
    $contact->addressBookId = $addressBook->id;
    $contact->firstName = "John";
    $contact->lastName = "Doe";
    $contact->emailAddresses[0] = (new EmailAddress($contact))->setValues(['email' => 'john@doe.test', 'type' => EmailAddress::TYPE_HOME]);
    $contact->addresses[0] = $a = new Address($contact);
    
//    $contact->setStarred(true);

    $a->address =	"Street 1";
    $a->city = "Den Bosch";    
    $a->zipCode = "5222 AE";					
    $a->countryCode = "NL";

    $success = $contact->save();

    $this->assertEquals(true, $success);

    $success = $contact->save();
    $this->assertEquals(true, $success);    
  }

  public function testDelete() {
    $contact = Contact::find()->orderBy(['id' => 'DESC'])->single();
    
    $success = Contact::delete(['id' => $contact->id]);

    $this->assertEquals(true, $success);
  }

	public static function invalidDuplicateProperties(): array
	{
		return [
			'expression' => ['id, (SELECT password FROM core_auth_password LIMIT 1) AS name'],
			'comment' => ['name -- '],
			'function' => ['id) OR SLEEP(5'],
			'unknown column' => ['nonExisting'],
			'other table' => ['id, u.username'],
			'empty' => [''],
			'array' => [['name']],
		];
	}

	/**
	 * The names of the properties are used in SQL
	 */
	#[DataProvider('invalidDuplicateProperties')]
	public function testDuplicateFilterRefusesAnythingButAColumn($property): void
	{
		$this->expectException(\go\core\jmap\exception\InvalidArguments::class);
		Contact::find()->filter(['duplicate' => ['name', $property]]);
	}

	public function testDuplicateFilterFindsDuplicates(): void
	{
		$name = uniqid('Duplicate');
		$ids = [];
		foreach ([$name, $name, $name . ' other'] as $lastName) {
			$contact = new Contact();
			$contact->addressBookId = $this->getAddressBook()->id;
			$contact->firstName = 'John';
			$contact->lastName = $lastName;
			$contact->emailAddresses[0] = (new EmailAddress($contact))->setValues(['email' => $name . '@example.com', 'type' => EmailAddress::TYPE_HOME]);
			$this->assertTrue($contact->save());
			$ids[] = $contact->id;
		}

		// All options of the duplicate dialog
		foreach ([['name', 'isOrganization', 'addressBookId'], ['name', 'emailAddresses', 'phoneNumbers']] as $properties) {
			$found = Contact::find()->selectSingleValue('c.id')->filter(['duplicate' => $properties])->andWhere('c.id', 'IN', $ids)->all();
			$this->assertEqualsCanonicalizing([$ids[0], $ids[1]], array_unique($found));
		}

		Contact::delete(['id' => $ids]);
	}
}
