<?php

namespace go\modules\community\email\template;

use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\core\model\EmailTemplateAttachment;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\EmailAddress;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Email;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Email/fillTemplate: an e-mail template filled for a message, with the guards on the template, identity and contact
 */
class TemplateFillerTest extends TestCase
{
	use AccountFixtureTrait;

	private static ?AddressBook $addressBook = null;

	private static ?Contact $contact = null;

	private static ?EmailTemplate $template = null;

	private static ?Blob $image = null;

	private static ?Blob $file = null;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
		try {
			// "user" may read the contact; "changer" may read the template, not the contact
			self::grantModuleRights('community', 'addressbook', self::$users['user'], []);
			self::grantModuleRights('community', 'addressbook', self::$users['changer'], []);

			self::$addressBook = new AddressBook();
			self::$addressBook->name = "TemplateFillerTest " . uniqid();
			self::$addressBook->setAcl([self::$users['user']->getPersonalGroup()->id => Acl::LEVEL_READ]);
			self::save(self::$addressBook);

			self::$contact = new Contact();
			self::$contact->addressBookId = self::$addressBook->id;
			self::$contact->firstName = "Jane";
			self::$contact->lastName = "Roe <&>";
			self::$contact->emailAddresses[0] = $e = new EmailAddress(self::$contact);
			$e->type = EmailAddress::TYPE_WORK;
			$e->email = "jane.roe@example.com";
			self::save(self::$contact);

			self::$image = self::blob("PNG" . uniqid(), "logo.png", "image/png");
			self::$file = self::blob("%PDF" . uniqid(), "terms.pdf", "application/pdf");

			self::$template = new EmailTemplate();
			self::$template->setModule(['package' => 'community', 'name' => 'email']);
			self::$template->name = "Offer";
			self::$template->subject = "Offer for {contact:firstName} & co";
			self::$template->body = '<p>Hi<gotpl if="contact:firstName"> {contact:firstName} {contact:lastName}</gotpl>,</p>{body}' .
				'<p>{alias:name} &lt;{alias:email}&gt;{link}</p><img src="/api/download.php?blob=' . self::$image->id . '" alt="logo">';
			self::$template->attachments[] = (new EmailTemplateAttachment(self::$template))
				->setValues(['blobId' => self::$image->id, 'name' => 'logo.png', 'inline' => true]);
			self::$template->attachments[] = (new EmailTemplateAttachment(self::$template))
				->setValues(['blobId' => self::$file->id, 'name' => 'terms.pdf', 'attachment' => true]);
			self::$template->setAcl([
				self::$users['owner']->getPersonalGroup()->id => Acl::LEVEL_MANAGE,
				self::$users['user']->getPersonalGroup()->id => Acl::LEVEL_READ,
				self::$users['changer']->getPersonalGroup()->id => Acl::LEVEL_READ,
				self::$users['reader']->getPersonalGroup()->id => Acl::LEVEL_READ,
			]);
			self::save(self::$template);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(new \go\core\auth\TemporaryState(\go\core\model\User::ID_SUPER_ADMIN));
		if (isset(self::$template->id)) {
			EmailTemplate::delete(['id' => self::$template->id]);
		}
		if (isset(self::$addressBook->id)) {
			AddressBook::delete(['id' => self::$addressBook->id]);
		}
		foreach (['user', 'changer'] as $role) {
			if (isset(self::$users[$role])) {
				self::revokeModuleRights('community', 'addressbook', self::$users[$role]);
			}
		}
		self::$template = self::$addressBook = self::$contact = self::$image = self::$file = null;
		self::tearDownUsers();
	}

	private static function save(\go\core\orm\Entity $entity): void
	{
		if (!$entity->save()) {
			throw new \Exception($entity->getValidationErrorsAsString());
		}
	}

	private static function blob(string $data, string $name, string $type): Blob
	{
		$blob = Blob::fromString($data);
		$blob->name = $name;
		$blob->type = $type;
		if (!$blob->save()) {
			throw new \Exception("Blob not saved");
		}
		return $blob;
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
	}

	protected function tearDown(): void
	{
		$this->actAs('admin');
		go()->getDbConnection()->delete('email_user_settings', ['userId' => self::$users['user']->id])->execute();
		$this->tearDownAccount();
	}

	private function fill(array $params): array
	{
		return (new Email())->fillTemplate($params + ['identityId' => (string) $this->identity->id])->getArrayCopy();
	}

	public function testATemplateIsFilledForTheContactOfTheAddress(): void
	{
		$this->actAs('user');
		$result = $this->fill(['templateId' => (string) self::$template->id, 'to' => 'jane.roe@example.com']);

		$this->assertEquals(self::$template->id, $result['templateId']);
		$this->assertSame("Offer for Jane & co", $result['subject'], "a subject isn't HTML");
		$this->assertStringContainsString('<p>Hi Jane Roe &lt;&amp;&gt;,</p>{body}', $result['html']);
		$this->assertStringContainsString('<p>Owner &lt;owner@example.com&gt;</p>', $result['html'], "the identity, without {link}");
		$this->assertStringContainsString('<img src="cid:' . self::$image->id . '" alt="logo">', $result['html']);
		$this->assertSame([['blobId' => self::$image->id, 'name' => 'logo.png', 'type' => 'image/png', 'size' => self::$image->size]], $result['inline']);
		$this->assertSame([['blobId' => self::$file->id, 'name' => 'terms.pdf', 'type' => 'application/pdf', 'size' => self::$file->size]], $result['attachments']);

		$byId = $this->fill(['templateId' => (string) self::$template->id, 'contactId' => (string) self::$contact->id]);
		$this->assertStringContainsString('<p>Hi Jane Roe &lt;&amp;&gt;,</p>', $byId['html']);
	}

	public function testAContactThatTheUserMayNotReadIsLeftOut(): void
	{
		$this->actAs('changer');
		foreach ([['to' => 'jane.roe@example.com'], ['contactId' => (string) self::$contact->id]] as $params) {
			$result = $this->fill($params + ['templateId' => (string) self::$template->id]);
			$this->assertStringContainsString('<p>Hi,</p>', $result['html']);
			$this->assertSame("Offer for  & co", $result['subject']);
			$this->assertStringNotContainsString('Jane', $result['html'] . $result['subject']);
			$this->assertStringNotContainsString('{contact:', $result['html'] . $result['subject']);
		}
	}

	public function testATemplateThatTheUserMayNotReadIsNotFound(): void
	{
		$this->actAs('writer');
		$this->expectException(NotFound::class);
		$this->fill(['templateId' => (string) self::$template->id]);
	}

	public function testAnIdentityOfAnAccountTheUserMayNotUseIsNotFound(): void
	{
		$this->actAs('reader');
		$this->expectException(NotFound::class);
		$this->fill(['templateId' => (string) self::$template->id]);
	}

	public function testTheDefaultTemplate(): void
	{
		$this->actAs('user');
		$this->assertSame(['templateId' => null], $this->fill([]), "no default");

		go()->getDbConnection()->insert('email_user_settings', ['userId' => self::$users['user']->id, 'defaultTemplateId' => self::$template->id])->execute();
		$this->assertEquals(self::$template->id, $this->fill([])['templateId'], "the default of the user");

		go()->getDbConnection()->insert('email_account_template', ['accountId' => $this->account->id, 'templateId' => null])->execute();
		$this->assertSame(['templateId' => null], $this->fill([]), "no template for the account");
	}
}
