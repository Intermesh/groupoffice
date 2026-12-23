<?php

namespace go\core\template;

use go\core\model\Field;
use go\core\model\FieldSet;
use go\core\TemplateParser;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\Date;
use go\modules\community\addressbook\model\EmailAddress;
use go\modules\community\addressbook\model\PhoneNumber;
use go\modules\community\addressbook\model\Url;
use go\core\util\DateTime;
use PHPUnit\Framework\TestCase;

/**
 * The old template syntax, which old e-mail and document templates use, in go\core
 */
class LegacyTemplateParserTest extends TestCase
{
	private static AddressBook $addressBook;
	private static FieldSet $fieldSet;
	private static Field $field;
	private static Contact $organization;
	private static Contact $contact;

	public static function setUpBeforeClass(): void
	{
		try {
			self::$addressBook = new AddressBook();
			self::$addressBook->name = "LegacyTemplateParserTest " . uniqid();
			self::save(self::$addressBook);

			self::$fieldSet = new FieldSet();
			self::$fieldSet->setEntity("Contact");
			self::$fieldSet->name = "LegacyTemplateParserTest " . uniqid();
			self::save(self::$fieldSet);

			self::$field = new Field();
			self::$field->fieldSetId = self::$fieldSet->id;
			self::$field->name = "Membership";
			self::$field->databaseName = "legacyTpl" . uniqid();
			self::$field->type = "Text";
			self::save(self::$field);
			// an earlier test may have read the columns of the custom fields table without it
			\go\core\db\Table::destroyInstances(true);

			$org = new Contact();
			$org->addressBookId = self::$addressBook->id;
			$org->isOrganization = true;
			$org->name = "Acme & Sons";
			$org->vatNo = "NL123";
			$org->addresses[0] = $a = new Address($org);
			$a->type = Address::TYPE_VISIT;
			$a->address = "Visit street 1";
			$a->city = "Den Bosch";
			$a->zipCode = "5222 AE";
			$a->countryCode = "NL";
			$org->addresses[1] = $a = new Address($org);
			$a->type = Address::TYPE_POSTAL;
			$a->address = "PO Box 2";
			$a->city = "Eindhoven";
			$a->countryCode = "NL";
			$org->emailAddresses[0] = $e = new EmailAddress($org);
			$e->type = EmailAddress::TYPE_WORK;
			$e->email = "info@acme.example";
			$org->emailAddresses[1] = $e = new EmailAddress($org);
			$e->type = EmailAddress::TYPE_BILLING;
			$e->email = "invoices@acme.example";
			$org->phoneNumbers[0] = $p = new PhoneNumber($org);
			$p->type = PhoneNumber::TYPE_WORK;
			$p->number = "073 1234567";
			self::save($org);
			self::$organization = Contact::findById($org->id);

			$contact = new Contact();
			$contact->addressBookId = self::$addressBook->id;
			$contact->firstName = "John";
			$contact->lastName = "Doe";
			$contact->prefixes = "Dr.";
			$contact->gender = "M";
			$contact->jobTitle = "Engineer";
			$contact->notes = "Says <hi> & so";
			$contact->addresses[0] = $a = new Address($contact);
			$a->type = Address::TYPE_HOME;
			$a->address = "Home street 3";
			$a->city = "Utrecht";
			$a->countryCode = "NL";
			foreach (["john@doe.example", "john2@doe.example", "john3@doe.example"] as $i => $email) {
				$contact->emailAddresses[$i] = $e = new EmailAddress($contact);
				$e->type = EmailAddress::TYPE_HOME;
				$e->email = $email;
			}
			foreach ([PhoneNumber::TYPE_MOBILE => "06 1111", PhoneNumber::TYPE_WORK => "073 2222", PhoneNumber::TYPE_FAX => "073 3333"] as $type => $number) {
				$contact->phoneNumbers[] = $p = new PhoneNumber($contact);
				$p->type = $type;
				$p->number = $number;
			}
			$contact->urls[0] = $u = new Url($contact);
			$u->type = Url::TYPE_HOMEPAGE;
			$u->url = "https://doe.example";
			$contact->dates[0] = $d = new Date($contact);
			$d->type = Date::TYPE_BIRTHDAY;
			$d->date = new DateTime("1980-04-05");
			$contact->setCustomFields([self::$field->databaseName => "Gold"]);
			self::save($contact);
			$contact->setOrganizationIds([$org->id]);
			self::save($contact);
			self::$contact = Contact::findById($contact->id);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		if (isset(self::$addressBook->id)) {
			Contact::delete(['addressBookId' => self::$addressBook->id]);
			AddressBook::delete(['id' => self::$addressBook->id]);
		}
		if (isset(self::$fieldSet->id)) {
			FieldSet::delete(['id' => self::$fieldSet->id]);
		}
	}

	private static function save(\go\core\orm\Entity $entity): void
	{
		if (!$entity->save()) {
			throw new \Exception("Could not save " . $entity::class . ": " . var_export($entity->getValidationErrors(), true));
		}
	}

	private function contactParser(): LegacyTemplateParser
	{
		return (new LegacyTemplateParser())->addModel('contact', self::$contact);
	}

	/**
	 * The old code is the reference: an old template gives the same text
	 */
	public function testSameAsTheOldTemplates(): void
	{
		$cf = self::$field->databaseName;
		$template = '<p>{contact:salutation}, {contact:sirmadam} {contact:title} {contact:first_name} {contact:last_name}</p>'
			. '<p>{contact:firstName} {CONTACT:LAST_NAME} {contact:' . $cf . '} {contact:sex} {contact:birthday}</p>'
			. '<p>{contact:email} {contact:email2} {contact:email3} {contact:cellular} {contact:work_phone} {contact:fax}</p>'
			. '<p>{contact:address} {contact:city} {contact:formatted_address} {contact:homepage} {contact:function}</p>'
			. '<p>{contact:comment}</p>'
			. '<p>{company:name} {company:vat_no} {company:address} {company:zip} {company:city} {company:post_address} {company:post_city} {company:email} {company:phone}</p>'
			. '<p>{user:name} {user:email} {user:username}</p>'
			. '<p>{salutation}</p><p>%contact:first_name% %contact:middle_name%</p>'
			. '<p>{contact:<span style="color:red">first_name</span>}</p>'
			. '<p>&lt;gotpl if="contact:first_name"&gt;Has a first name&lt;/gotpl&gt;</p>'
			. '<p><br />&lt;gotpl if="contact:middle_name"&gt;Has a middle name&lt;/gotpl&gt;</p>'
			. '<p>{contact:does_not_exist}{contact:middle_name}</p>';

		$old = \GO\Base\Model\Template::model();
		$old->htmlSpecialChars = true;
		$expected = $old->replaceContactTags($template, self::$contact);

		$this->assertSame($expected, $this->contactParser()->parse($template));
		// what the test is about is in it
		$this->assertStringContainsString('Hi John, Sir Dr. John Doe', $expected);
		$this->assertStringContainsString('Gold', $expected);
		$this->assertStringContainsString('Acme &amp; Sons NL123 Visit street 1 5222 AE Den Bosch PO Box 2 Eindhoven', $expected);
		$this->assertStringContainsString('<span style="color:red"></span>John', $expected);
		$this->assertStringContainsString('Has a first name', $expected);
		$this->assertStringNotContainsString('middle name', $expected);
	}

	public function testConditionsInAConditionAndBeforeALineBreak(): void
	{
		$html = '&lt;gotpl if="company:name"&gt;At &lt;gotpl if="company:vat_no"&gt;{company:name}&lt;/gotpl&gt;'
			. '&lt;gotpl if="contact:middle_name"&gt;never&lt;/gotpl&gt;&lt;/gotpl&gt;<br>&lt;gotpl if="contact:nothing"&gt;x&lt;/gotpl&gt;.';
		$this->assertSame('At Acme &amp; Sons.', $this->contactParser()->parse($html));
	}

	public function testAConditionThatIsAnElement(): void
	{
		$html = 'Hi<gotpl if="contact:firstName"> {contact:firstName},</gotpl><GOTPL if="contact:middleName">never</GOTPL>!';
		$this->assertSame('Hi John,!', $this->contactParser()->parse($html));
	}

	public function testTheInvoiceAddressOfACompany(): void
	{
		// The old templates gave the object, which was left out
		$html = (new LegacyTemplateParser())->addModel('company', self::$organization)->parse('{company:invoice_email}');
		$this->assertSame('invoices@acme.example', $html);
	}

	public function testOtherTextInBracesStays(): void
	{
		$html = '<style>p{color:red}</style><p>{foo:bar} {unknown} {} %contact:nothing% %50% %contact:first_name%</p>{contact:nothing}';
		$this->assertSame(
			'<style>p{color:red}</style><p>{foo:bar} {unknown} {} %contact:nothing% %50% John</p>',
			$this->contactParser()->parse($html)
		);
	}

	public function testTheEncoderEncodesTheValues(): void
	{
		$this->assertSame('Acme &amp; Sons', $this->contactParser()->parse('{company:name}'));

		$plain = (new LegacyTemplateParser(fn(string $v) => $v))->addModel('contact', self::$contact);
		$this->assertSame('Acme & Sons', $plain->parse('{company:name}'));
	}

	public function testValuesAndMissingModels(): void
	{
		$parser = (new LegacyTemplateParser())->addValue('body', '<b>x</b>')->addModel('project', null);
		// a contact that isn't there gets the general salutation, as in the old e-mail templates
		$this->assertSame(
			go()->t("Dear sir/madam") . ' &lt;b&gt;x&lt;/b&gt; ',
			$parser->parse('{contact:salutation} {body} {project:name}')
		);
	}

	public function testUserTagsCanBeTurnedOff(): void
	{
		$parser = (new LegacyTemplateParser())->setUserTags(false);
		$this->assertSame('{user:name}', $parser->parse('{user:name}'));
		$this->assertNotSame('', (new LegacyTemplateParser())->parse('{user:username}'));
	}

	public function testCoreParserFillsBothSyntaxes(): void
	{
		$parser = (new TemplateParser())->addModel('contact', self::$contact)->enableLegacyTags();
		$html = $parser->parse('{{contact.firstName}} {contact:last_name} [if {{contact.lastName}}]&lt;gotpl if="contact:first_name"&gt;both&lt;/gotpl&gt;[/if] <style>a{b:c}</style>');
		$this->assertSame('John Doe both <style>a{b:c}</style>', $html);
	}

	public function testValuesAreNotReadAsTheCoreSyntax(): void
	{
		// the old templates filled the tags in a value too
		$contact = ['comment' => 'Says <hi> & {{system.title}} [if 1]evaluated[/if] {user:name} {contact:comment}'];
		$parser = (new TemplateParser())->addModel('contact', $contact)->enableLegacyTags();
		$html = $parser->parse('<p>{contact:comment}</p>[if 1]<p>{contact:comment}</p>[/if]');
		$comment = 'Says &lt;hi&gt; &amp; {{system.title}} [if 1]evaluated[/if] {user:name} {contact:comment}';
		$this->assertSame('<p>' . $comment . '</p><p>' . $comment . '</p>', $html);

		$this->assertSame($comment, (new LegacyTemplateParser())->addModel('contact', $contact)->parse('{contact:comment}'));
	}

	public function testCoreParserLeavesOldTagsWithoutTheOption(): void
	{
		$parser = (new TemplateParser())->addModel('contact', self::$contact);
		$this->assertSame('{contact:last_name} Doe', $parser->parse('{contact:last_name} {{contact.lastName}}'));
	}

	public function testCompanyOfTheTemplateIsNotReplacedByTheOneOfTheContact(): void
	{
		$parser = (new LegacyTemplateParser())->addModel('company', ['name' => 'Other company'])->addModel('contact', self::$contact);
		$this->assertSame('Other company Doe', $parser->parse('{company:name} {contact:last_name}'));
	}

	public function testOrganizationNeedsReadPermission(): void
	{
		$authState = go()->getAuthState();
		$tpl = '{contact:last_name}|{company:name}|';
		try {
			// nobody is logged in, so nothing may be read
			go()->setAuthState(new \go\core\auth\TemporaryState());
			$parser = (new LegacyTemplateParser())->setUserTags(false)->addModel('contact', self::$contact);
			$this->assertSame('Doe|Acme &amp; Sons|', $parser->parse($tpl));
			$this->assertSame('Doe||', $parser->setCheckPermissions(true)->parse($tpl));
		} finally {
			go()->setAuthState($authState);
		}
	}

	public function testHasTags(): void
	{
		$this->assertTrue(LegacyTemplateParser::hasTags('Hi {contact:first_name}'));
		$this->assertTrue(LegacyTemplateParser::hasTags('{salutation},'));
		$this->assertTrue(LegacyTemplateParser::hasTags('&lt;gotpl if="x"&gt;'));
		$this->assertFalse(LegacyTemplateParser::hasTags('Hi {{contact.firstName}} <style>p {color: red}</style>'));
	}
}
