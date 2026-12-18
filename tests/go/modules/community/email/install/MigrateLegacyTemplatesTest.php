<?php

namespace go\modules\community\email\install;

use go\core\db\Query;
use go\core\fs\Blob;
use go\core\mail\Attachment;
use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\template\Templates;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * The e-mail templates of the old module become templates of the new one, with their permissions and defaults
 */
class MigrateLegacyTemplatesTest extends TestCase
{
	use AccountFixtureTrait;

	/**
	 * @var int[] The legacy templates this test made
	 */
	private array $legacyIds = [];

	/**
	 * @var int[] The ACLs of the legacy templates
	 */
	private array $legacyAclIds = [];

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
		// the templates of other tests and of the installation count as copied, so only those of this test are copied
		go()->getDbConnection()->exec("INSERT IGNORE INTO email_legacy_template (legacyTemplateId, templateId) SELECT id, NULL FROM go_templates");
	}

	protected function tearDown(): void
	{
		$this->actAs('admin');
		if ($this->legacyIds) {
			$templateIds = (new Query())->selectSingleValue('templateId')->from('email_legacy_template')
				->where('legacyTemplateId', 'IN', $this->legacyIds)->andWhere('templateId', '!=', null)->all();
			if ($templateIds) {
				EmailTemplate::delete(['id' => $templateIds]);
			}
			go()->getDbConnection()->delete('email_default_email_templates', ['template_id' => $this->legacyIds])->execute();
			go()->getDbConnection()->delete('go_templates', ['id' => $this->legacyIds])->execute();
		}
		go()->getDbConnection()->exec("DELETE FROM email_legacy_template");
		go()->getDbConnection()->delete('email_default_email_account_templates', ['account_id' => $this->account->id])->execute();
		if ($this->legacyAclIds) {
			go()->getDbConnection()->delete('core_acl', ['id' => $this->legacyAclIds])->execute();
		}
		$this->legacyIds = [];
		$this->legacyAclIds = [];
		$this->tearDownAccount();
	}

	/**
	 * An old template, as the old module stored it: a MIME message
	 */
	private function legacyTemplate(string $name, string $mime, int $type = 0): int
	{
		$acl = new Acl();
		$acl->ownedBy = self::$users['owner']->id;
		$acl->addGroup(self::$users['reader']->getPersonalGroup()->id, Acl::LEVEL_READ);
		$this->assertTrue($acl->save());
		$this->legacyAclIds[] = $acl->id;

		go()->getDbConnection()->insert('go_templates', [
			'user_id' => self::$users['owner']->id,
			'type' => $type,
			'name' => $name,
			'acl_id' => $acl->id,
			'content' => $mime
		])->execute();
		$id = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		$this->legacyIds[] = $id;
		return $id;
	}

	private function mime(): string
	{
		$message = go()->getMailer()->compose();
		$message->setSubject("Your offer");
		$cid = $message->embed(Attachment::fromString("PNGDATA" . uniqid(), "logo.png", "image/png"));
		$message->setBody('<p>Hi<gotpl if="contact:first_name"> {contact:first_name}</gotpl>,</p>{body}<img src="' . $cid . '">', 'text/html');
		$message->attach(Attachment::fromString("%PDF-terms" . uniqid(), "terms.pdf", "application/pdf"));
		return $message->toString();
	}

	private function copyOf(int $legacyId): ?EmailTemplate
	{
		$id = (new Query())->selectSingleValue('templateId')->from('email_legacy_template')
			->where('legacyTemplateId', '=', $legacyId)->single();
		return $id ? EmailTemplate::findById($id) : null;
	}

	public function testATemplateIsCopiedWithItsImagesAttachmentsAndPermissions(): void
	{
		$legacyId = $this->legacyTemplate("Offer", $this->mime());
		$this->assertSame(1, MigrateLegacyTemplates::run());

		$this->actAs('admin');
		$template = $this->copyOf($legacyId);
		$this->assertNotNull($template);
		$this->assertSame((string) Templates::moduleId(), (string) $template->moduleId);
		$this->assertSame("Offer", $template->name);
		$this->assertSame("Your offer", $template->subject);
		$this->assertStringContainsString('<gotpl if="contact:first_name"> {contact:first_name}</gotpl>', $template->body);
		$this->assertStringNotContainsString('cid:', $template->body);

		$inline = array_values(array_filter($template->attachments, fn($a) => $a->inline));
		$attached = array_values(array_filter($template->attachments, fn($a) => $a->attachment));
		$this->assertCount(1, $inline);
		$this->assertStringContainsString(Blob::url($inline[0]->blobId), $template->body);
		$this->assertCount(1, $attached);
		$this->assertSame("terms.pdf", $attached[0]->name);
		$this->assertStringStartsWith("%PDF-terms", Blob::findById($attached[0]->blobId)->getFile()->getContents());

		// its own ACL, with the groups and owner of the old one
		$aclId = $template->findAclId();
		$this->assertNotNull($aclId);
		$this->assertNotContains($aclId, $this->legacyAclIds);
		$acl = Acl::findById($aclId);
		$this->assertEquals(self::$users['owner']->id, $acl->ownedBy);
		$this->assertSame(Acl::LEVEL_MANAGE, $acl->hasGroup(self::$users['owner']->getPersonalGroup()->id));
		$this->assertSame(Acl::LEVEL_READ, $acl->hasGroup(self::$users['reader']->getPersonalGroup()->id));

		$this->actAs('reader');
		$this->assertNotNull(Templates::findReadable($template->id));
		$this->actAs('stranger');
		$this->assertNull(Templates::findReadable($template->id));
	}

	public function testItRunsOnce(): void
	{
		$legacyId = $this->legacyTemplate("Once", $this->mime());
		$this->assertSame(1, MigrateLegacyTemplates::run());
		$this->assertSame(0, MigrateLegacyTemplates::run());

		$this->actAs('admin');
		$this->assertSame(1, (int) EmailTemplate::find()->selectSingleValue('count(*)')
			->where(['moduleId' => Templates::moduleId(), 'name' => 'Once'])->single());
		$this->assertNotNull($this->copyOf($legacyId));
	}

	public function testOnlyEmailTemplatesAndOnesThatCanBeRead(): void
	{
		$document = $this->legacyTemplate("Document", "PK\x03\x04 not an e-mail", 1);
		$broken = $this->legacyTemplate("Broken", "");

		$this->assertSame(1, MigrateLegacyTemplates::run());
		$this->assertEmpty((new Query())->select('*')->from('email_legacy_template')->where('legacyTemplateId', '=', $document)->single());
		$this->assertNull($this->copyOf($broken) ?: null);
	}

	public function testTheDefaultTemplateOfAUserMustBeReadable(): void
	{
		$legacyId = $this->legacyTemplate("Private", $this->mime());
		MigrateLegacyTemplates::run();
		$this->actAs('admin');
		$templateId = $this->copyOf($legacyId)->id;

		foreach (['stranger' => false, 'reader' => true] as $role => $allowed) {
			$this->actAs($role);
			$user = \go\core\model\User::findById(self::$users[$role]->id);
			$user->setValues(['mailSettings' => ['defaultTemplateId' => $templateId]]);
			$this->assertSame($allowed, $user->save(), $role . ': ' . $user->getValidationErrorsAsString());
		}
		$this->actAs('admin');
		go()->getDbConnection()->update('email_user_settings', ['defaultTemplateId' => null], ['userId' => self::$users['reader']->id])->execute();
	}

	public function testTheDefaultsOfUsersAndAccounts(): void
	{
		$legacyId = $this->legacyTemplate("Default", $this->mime());
		$ownerId = self::$users['owner']->id;
		go()->getDbConnection()->delete('email_default_email_templates', ['user_id' => $ownerId])->execute();
		go()->getDbConnection()->insert('email_default_email_templates', ['user_id' => $ownerId, 'template_id' => $legacyId])->execute();
		// the choice for no template for an account
		go()->getDbConnection()->insert('email_default_email_account_templates', ['account_id' => $this->account->id, 'template_id' => 0])->execute();

		MigrateLegacyTemplates::run();
		$this->actAs('admin');
		$template = $this->copyOf($legacyId);

		$this->assertEquals($template->id, (new Query())->selectSingleValue('defaultTemplateId')->from('email_user_settings')
			->where('userId', '=', $ownerId)->single());
		$row = (new Query())->select('templateId')->from('email_account_template')->where('accountId', '=', $this->account->id)->single();
		$this->assertNotEmpty($row);
		$this->assertNull($row['templateId']);

		$this->actAs('owner');
		$this->assertNull(Templates::default((int) $this->account->id), "the account has no template");
		$this->assertEquals($template->id, Templates::default(null)?->id, "the default of the user");

		go()->getDbConnection()->delete('email_account_template', ['accountId' => $this->account->id])->execute();
		$this->assertEquals($template->id, Templates::default((int) $this->account->id)?->id, "without a choice for the account");
	}
}
