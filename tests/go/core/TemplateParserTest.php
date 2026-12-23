<?php
namespace go\core;

use go\core\model\Link;
use go\core\model\User;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\EmailAddress;

class TemplateParserTest extends \PHPUnit\Framework\TestCase
{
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

	public function testLinks()
	{
		$addressBook = $this->getAddressBook();

		$contact1 = new Contact();
		$contact1->addressBookId = $addressBook->id;
		$contact1->firstName = "John";
		$contact1->lastName = "Doe";

		$contact1->addresses[0] = $a = new Address($contact1);

		$a->type = Address::TYPE_POSTAL;
		$a->address =	"Street 1";
		$a->city = "Den Bosch";
		$a->zipCode = "5222 AE";
		$a->countryCode = "NL";


		$contact1->emailAddresses[] = (new EmailAddress($contact1))
			->setValues(["type" => EmailAddress::TYPE_WORK, 'email' => 'work@intermesh.localhost']);

		$contact1->emailAddresses[] = (new EmailAddress($contact1))
			->setValues(["type" => EmailAddress::TYPE_HOME, 'email' => 'home@intermesh.localhost']);

		$contact1->emailAddresses[] = (new EmailAddress($contact1))
			->setValues(["type" => EmailAddress::TYPE_HOME, 'email' => 'aaa@intermesh.localhost']);

		$success = $contact1->save();
		$this->assertEquals(true, $success);


		$contact2 = new Contact();
		$contact2->addressBookId = $addressBook->id;
		$contact2->firstName = "Linda";
		$contact2->lastName = "Smith";
		$success = $contact2->save();
		$this->assertEquals(true, $success);

		Link::create($contact1, $contact2);

		$tplParser = new TemplateParser();
		$tplParser->addModel('contact', $contact1);

		$tpl = '[assign firstContactLink = contact | links:Contact | first]{{firstContactLink.name}}';

		$str = $tplParser->parse($tpl);

		$this->assertEquals($contact2->name, $str);

		$tpl = '[assign address = contact.addresses | filter:type:"postal" | first]{{address.zipCode}}';

		$str = $tplParser->parse($tpl);

		$this->assertEquals($a->zipCode, $str);

		$tpl = '[assign address1 = contact.addresses | filter:type:"postal" | first]{{address1.zipCode}}[assign address = contact]{{address.addresses[0].zipCode}}';

		$str = $tplParser->parse($tpl);

		$this->assertEquals($a->zipCode.$a->zipCode, $str);


		$tpl = '{{contact.addresses |  filter:type:"postal" | first | prop:"zipCode"}}';
		$zipCode = $tplParser->parse($tpl);
		$this->assertEquals($a->zipCode, $zipCode);

		$tpl = '{{contact.addresses |  filter:type:"notexisting" | first | prop:"zipCode"}}';
		$notexistingType = $tplParser->parse($tpl);
		$this->assertEquals(null, $notexistingType);

		$tpl = '{{contact.addresses |  filter:type:"postal" | first | prop:"notexisting"}}';
		$notexistingProp = $tplParser->parse($tpl);
		$this->assertEquals(null, $notexistingProp);


		$tpl =  '{{contact.id | Entity:Contact | prop:emailAddresses | first | prop:email}}';
		$firstEmail = $tplParser->parse($tpl);
		$this->assertEquals($contact1->emailAddresses[0]->email, $firstEmail);


		$tpl =  '{{contact.id | Entity:Contact | prop:emailAddresses | sort:email | first | prop:email}}';
		$firstSortedEmail = $tplParser->parse($tpl);
		$this->assertEquals($contact1->emailAddresses[2]->email, $firstSortedEmail);

		$tpl =  '{{contact.id | Entity:Contact | prop:emailAddresses | rsort:type:home | first | prop:type}}';
		$home = $tplParser->parse($tpl);
		$this->assertEquals(EmailAddress::TYPE_HOME, $home);




	}


	public function testIf() {

		$tplParser = new TemplateParser();
		$tplParser->addModel('contact', ['firstName' => 'Linda', 'lastName' => 'Smith']);

		$tpl = '[if {{contact.firstName}} == "Linda"]yes[else]no[/if]';

		$if = $tplParser->parse($tpl);
		$this->assertEquals("yes", $if);


		$tpl = '[if {{contact.firstName}} == "Linda" && {{contact.lastName}} == "Smith"]yes[else]no[/if]';

		$if = $tplParser->parse($tpl);
		$this->assertEquals("yes", $if);

		$tpl = '[if {{contact.firstName}} == "not" && {{contact.lastName}} == "Smith"]yes[else]no[/if]';

		$if = $tplParser->parse($tpl);
		$this->assertEquals("no", $if);

		$tpl = '[if !{{contact.firstName}} || !{{contact.lastName2}}]yes[else]no[/if]';

		$if = $tplParser->parse($tpl);
		$this->assertEquals("yes", $if);

		$tplParser->parse('[assign foo = "bar"]');
		$tpl = '[if {{foo}} != "bar"]no[else]yes[/if]';
		$if = $tplParser->parse($tpl);
		$this->assertEquals("yes", $if);
	}

	public function testMath() {

		$tplParser = new TemplateParser();
		$tplParser->addModel('mathVar1', 5);
		$tplParser->addModel('mathVar2', 2);

		$tplParser->parse('[assign mathVar2 = 2]');

		$tpl = '[assign sum = ((5*2) + 15) / ({{mathVar1}} * {{mathVar2}})]{{sum}}';

		$result = $tplParser->parse($tpl);
		$this->assertEquals("2.5", $result);

		$result = $tplParser->parse('[if {{sum}} > 2]yes[/if]');
		$this->assertEquals("yes", $result);

		$result = $tplParser->parse('[if {{sum}} &gt; 2]yes[/if]');
		$this->assertEquals("yes", $result);

		$result = $tplParser->parse('[if {{sum}} >= 2.5]yes[/if]');
		$this->assertEquals("yes", $result);

		$result = $tplParser->parse('[if {{sum}} > 2.5]yes[/if]');
		$this->assertEquals("", $result);
	}



	public function testSalutation() {
		$tpl = 'Dear [if {{contact.prefixes}}]{{contact.prefixes}}[else][if !{{contact.gender}}]Ms./Mr.[else][if {{contact.gender}}=="M"]Mr.[else]Ms.[/if][/if][/if] {{contact.lastName}}';


		$tplParser = new TemplateParser();

		$contact = new Contact();
		$contact->gender = "M";
		$contact->lastName = "Smith";

		$contact->firstName = "John";
		$tplParser->addModel('contact', $contact);

		$result = $tplParser->parse($tpl);
		$this->assertEquals("Dear Mr. Smith", $result);

		$contact->gender = "F";
		$result = $tplParser->parse($tpl);
		$this->assertEquals("Dear Ms. Smith", $result);

		$contact->prefixes = "Dr.";
		$result = $tplParser->parse($tpl);
		$this->assertEquals("Dear Dr. Smith", $result);
	}


	public function testLiteral() {

		$str = <<<ID
<!--StartFragment-->

<p class="MsoNormal"><span style="mso-ansi-language:#2000">Podia RAI EMC3<o:p></o:p></span></p>

<p class="MsoNormal"><span style="mso-ansi-language:#2000"><o:p>&nbsp;</o:p></span></p>

<p class="MsoNormal"><span style="mso-ansi-language:#2000">RGBWW ledstrip met DMX
drivers (18W/m RGB+2700K)<o:p></o:p></span></p>

<p class="MsoNormal"><span style="mso-ansi-language:#2000"><o:p>&nbsp;</o:p></span></p>

<p class="MsoNormal"><span style="mso-ansi-language:#2000">Sponning platen worden
op het podium geschroefd!<o:p></o:p></span></p>

<p class="MsoNormal"><span style="mso-ansi-language:#2000"><o:p>&nbsp;</o:p></span></p>

<p class="MsoNormal"><b><span style="mso-ansi-language:#2000">Ronde tredes</span></b><span style="mso-ansi-language:#2000"><o:p></o:p></span></p>

<ul style="margin-top:0cm" type="disc">
 <li class="MsoNormal" style="mso-list:l4 level1 lfo1;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">4x 2x10m led<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l4 level1 lfo1;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">8x 3m sponning plaat (24m, 10 stuks)<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l4 level1 lfo1;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">4x 8 ronde segmenten met sponning (1.25m
     lang; 32 stuks) (ong 40m lengte)<o:p></o:p></span></li>
</ul>

<p class="MsoNormal"><span style="mso-ansi-language:#2000">.<o:p></o:p></span></p>

<p class="MsoNormal"><b><span style="mso-ansi-language:#2000">Bovenrand podium</span></b><span style="mso-ansi-language:#2000"><o:p></o:p></span></p>

<ul style="margin-top:0cm" type="disc">
 <li class="MsoNormal" style="mso-list:l3 level1 lfo2;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">22m led<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l3 level1 lfo2;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">22m sponning plaat (10 stuks)<o:p></o:p></span></li>
</ul>

<p class="MsoNormal"><span style="mso-ansi-language:#2000">Totaal led meters: 86m<o:p></o:p></span></p>

<p class="MsoNormal"><span style="mso-ansi-language:#2000">.<o:p></o:p></span></p>

<p class="MsoNormal"><b><span style="mso-ansi-language:#2000">Afwerking</span></b><span style="mso-ansi-language:#2000"><o:p></o:p></span></p>

<ul style="margin-top:0cm" type="disc">
 <li class="MsoNormal" style="mso-list:l0 level1 lfo3;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">63m met&nbsp;195mm&nbsp;hoogte;<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l0 level1 lfo3;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">27x mdf zwart afdekplaat 2400x195mm,
     vastgetacked aan de sponningplaten<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l0 level1 lfo3;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">12m voorkant podium 1000mm hoog, af te
     rokken (flanel geen onderdeel van de offerte)<o:p></o:p></span></li>
</ul>

<p class="MsoNormal"><span style="mso-ansi-language:#2000">.<o:p></o:p></span></p>

<p class="MsoNormal"><b><span style="mso-ansi-language:#2000">Podium delen</span></b><span style="mso-ansi-language:#2000"><o:p></o:p></span></p>

<ul style="margin-top:0cm" type="disc">
 <li class="MsoNormal" style="mso-list:l2 level1 lfo4;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">4 delen van 22mm Hardwood met frame en
     voorzien poten voor 1000mm dekhoogte<o:p></o:p></span></li>
</ul>

<p class="MsoNormal"><span style="mso-ansi-language:#2000"><o:p>&nbsp;</o:p></span></p>

<p class="MsoNormal"><b><span style="mso-ansi-language:#2000">Dek halve cirkel</span></b><span style="mso-ansi-language:#2000"><o:p></o:p></span></p>

<ul style="margin-top:0cm" type="disc">
 <li class="MsoNormal" style="mso-list:l5 level1 lfo5;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">7000mm diameter (halve cirkel) uit 5 delen<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l5 level1 lfo5;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">uit 21mm hardwood<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l5 level1 lfo5;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">pootjes op 200mm<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l5 level1 lfo5;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">diepte 500+30mm sponning<o:p></o:p></span></li>
</ul>

<p class="MsoNormal"><span style="mso-ansi-language:#2000">.<o:p></o:p></span></p>

<p class="MsoNormal"><b><span style="mso-ansi-language:#2000">Installatie op
locatie</span></b><span style="mso-ansi-language:#2000"><o:p></o:p></span></p>

<ul style="margin-top:0cm" type="disc">
 <li class="MsoNormal" style="mso-list:l1 level1 lfo6;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">Transport met bus&nbsp;Maacken&nbsp;Inhuur<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l1 level1 lfo6;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">2 pax op 30 mei vanaf 12:00<o:p></o:p></span></li>
 <li class="MsoNormal" style="mso-list:l1 level1 lfo6;tab-stops:list 36.0pt"><span style="mso-ansi-language:#2000">1 pax op 31 mei vanaf 8:00-12:00<o:p></o:p></span></li>
</ul>

<p class="MsoNormal"><span lang="en-NL"><o:p>&nbsp;</o:p></span></p>

<!--EndFragment--><br>
ID;


		$tplParser = new TemplateParser();
		$tplParser->addModel('literal', $str);

		$tpl = '[if {{literal}}]{{literal}}[/if]';
		$result = $tplParser->parse($tpl);
		$this->assertEquals($str, $result);

	}


	public function testAssign() {
		$tplParser = new TemplateParser();

		$this->assertEquals("bar", $tplParser->parse('[assign foo = "bar"]{{foo}}'));

		$this->assertEquals("3", $tplParser->parse('[assign foo = 3]{{foo}}'));

		$this->assertEquals("3", $tplParser->parse('[assign foo = 1 + 2]{{foo}}'));

		$this->assertEquals("5", $tplParser->parse('[assign bar = {{foo}} + 2]{{bar}}'));
	}


	public function testParentInEachLoop()
	{

		$tplParser = new TemplateParser();
		$tplParser->addModel('invoices', [
			['price' => 1.55],
			['price' => 2.01],
			['price' => 3.45],
		]);

		$tpl = <<<ID
[assign total = 0]
[each invoice in invoices]
[assign parent.total = {{parent.total}} + {{invoice.price}}]
[/each]
{{total}}
ID;

		$this->assertEquals("7.01", trim($tplParser->parse($tpl)));
	}



	public function testFind() {
		$tplParser = new TemplateParser();

		$firstUser = User::find(['username'])->single();

		$str = "{{|find:User:username|first|prop:username}}";

		$username = $tplParser->parse($str);

		$this->assertEquals($firstUser->username, $username);
	}


	/**
	 * Templates can be written by users, so they may not read database tables directly
	 */
	public function testSelectTableIsNotAvailable() {
		$tplParser = new TemplateParser();

		try {
			$result = $tplParser->parse('{{|selectTable:core_auth_password:password|column:password|implode}}');
		} catch (\Exception $e) {
			$result = '';
		}

		$this->assertEquals('', trim($result));
	}

	public function testFindAndEntityOnlyReturnReadableEntities() {
		$authState = go()->getAuthState();

		$addressBook = new AddressBook();
		$addressBook->name = uniqid("private");
		$this->assertTrue($addressBook->save());

		$name = uniqid('tplparser');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($user->save());

		$findTpl = '{{|find:AddressBook:name|column:name|implode}}';
		$entityTpl = '{{id|entity:AddressBook|prop:name}}';

		try {
			$tplParser = new TemplateParser();
			$tplParser->addModel('id', $addressBook->id);
			$this->assertStringContainsString($addressBook->name, $tplParser->parse($findTpl));
			$this->assertEquals($addressBook->name, $tplParser->parse($entityTpl));

			go()->setAuthState(new \go\core\auth\TemporaryState($user->id));
			$this->assertFalse(AddressBook::findById($addressBook->id)->hasPermissionLevel(), 'The user may not read the address book');

			$tplParser = new TemplateParser();
			$tplParser->addModel('id', $addressBook->id);
			$this->assertStringNotContainsString($addressBook->name, $tplParser->parse($findTpl));
			$this->assertEquals('', $tplParser->parse($entityTpl));
		} finally {
			go()->setAuthState($authState);
			AddressBook::delete(['id' => $addressBook->id]);
			User::delete(['id' => $user->id]);
		}
	}

	/**
	 * A document is XML, so its values are encoded, but not what's compared or assigned
	 */
	public function testValueEncoder()
	{
		$parser = (new TemplateParser())->addModel('contact', ['name' => 'Smith & {{contact.secret}}', 'secret' => 'hidden']);
		$parser->setValueEncoder(fn(string $value): string => str_replace('{', '(', htmlspecialchars($value)));

		$this->assertSame('<a>Smith &amp; ((contact.secret}}</a>', $parser->parse('<a>{{contact.name}}</a>'));
		$this->assertSame('<b>yes</b>', $parser->parse('[assign x = "a & b"][if {{x}} == "a & b"]<b>yes</b>[/if]'));
		$this->assertSame('a &amp; b', $parser->parse('[assign x = "a & b"]{{x}}'));
		$this->assertSame('', $parser->parse('{{contact.missing}}'));
	}

	/**
	 * A link to an item doesn't give access to it
	 */
	public function testCheckPermissionsOfLinks()
	{
		$authState = go()->getAuthState();
		$public = new AddressBook();
		$public->name = uniqid('public');
		$private = new AddressBook();
		$private->name = uniqid('private');
		$name = uniqid('tplparser');
		$user = new User();
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		try {
			$this->assertTrue($user->save());
			$public->setAcl([$user->getPersonalGroup()->id => \go\core\model\Acl::LEVEL_READ]);
			$private->setAcl([]);
			$this->assertTrue($public->save() && $private->save());
			$contacts = [];
			foreach (['Main' => $public, 'Visible' => $public, 'Hidden' => $private] as $lastName => $book) {
				$contacts[$lastName] = $c = new Contact();
				$c->addressBookId = $book->id;
				$c->firstName = 'Test';
				$c->lastName = $lastName;
				$this->assertTrue($c->save());
			}
			Link::create($contacts['Main'], $contacts['Visible']);
			Link::create($contacts['Main'], $contacts['Hidden']);

			go()->setAuthState(new \go\core\auth\TemporaryState($user->id));
			$tpl = '[each c in contact | links:Contact]{{c.lastName}};[/each]{{list.0.lastName}}{{holder.item.lastName}}{{user.displayName}}';
			$make = fn() => (new TemplateParser())->addModel('contact', Contact::findById($contacts['Main']->id))
				->addModel('holder', ['item' => Contact::findById($contacts['Hidden']->id)]);

			$this->assertStringContainsString('Hidden', $make()->parse($tpl));
			$this->assertSame('Visible;' . $name, $make()->setCheckPermissions(true)->parse($tpl));
		} finally {
			go()->setAuthState($authState);
			foreach ([$public, $private] as $book) {
				if (!$book->isNew()) {
					AddressBook::delete(['id' => $book->id]);
				}
			}
			if (!$user->isNew()) {
				User::delete(['id' => $user->id]);
			}
		}
	}
}
