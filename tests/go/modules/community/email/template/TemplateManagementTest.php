<?php

namespace go\modules\community\email\template;

use go\core\controller\EmailTemplate as EmailTemplateController;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\modules\community\email\AccountFixtureTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Users manage the e-mail templates of this module through EmailTemplate/set, as the template dialog does: with
 * permissions, attachments and images in the text
 */
class TemplateManagementTest extends TestCase
{
	use AccountFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	private function blob(string $data, string $name, string $type): Blob
	{
		$blob = Blob::fromString($data);
		$blob->name = $name;
		$blob->type = $type;
		$this->assertTrue($blob->save());
		return $blob;
	}

	public function testAUserManagesTheirTemplates(): void
	{
		$this->actAs('user');
		$image = $this->blob("PNG" . uniqid(), "logo.png", "image/png");
		$file = $this->blob("%PDF" . uniqid(), "terms.pdf", "application/pdf");

		$result = (new EmailTemplateController())->set(['create' => ['t1' => [
			'moduleId' => (string) Templates::moduleId(),
			'name' => 'Offer',
			'subject' => 'Offer',
			'body' => '<p>Hi</p><img src="https://example.com/api/download.php?blob=' . $image->id . '">',
			'attachments' => [['blobId' => $file->id, 'name' => 'terms.pdf', 'attachment' => true]],
			'acl' => [self::$users['reader']->getPersonalGroup()->id => Acl::LEVEL_READ]
		]]])->getArray();
		$this->assertArrayHasKey('t1', $result['created'] ?? [], var_export($result['notCreated'] ?? null, true));
		$id = $result['created']['t1']['id'];

		try {
			$template = EmailTemplate::findById($id);
			$this->assertNotNull($template->findAclId(), "a template of this module has permissions of its own");
			$stored = (new \go\core\db\Query())->select('blobId, inline, attachment')->from('core_email_template_attachment')
				->where('emailTemplateId', '=', $id)->orderBy(['inline' => 'DESC'])->all();
			$this->assertEquals([
				['blobId' => $image->id, 'inline' => 1, 'attachment' => 0],
				['blobId' => $file->id, 'inline' => 0, 'attachment' => 1]
			], $stored, "the image of the text is an inline attachment");

			$got = (new EmailTemplateController())->get(['ids' => [$id]])->getArray()['list'][0];
			$this->assertSame([$file->id], array_column($got['attachments'], 'blobId'), "the dialog shows the attachments only");
			$this->assertEquals(Acl::LEVEL_MANAGE, $got['permissionLevel']);

			// the reader may use it, not change it
			$this->actAs('reader');
			$this->assertNotNull(Templates::findReadable($id));
			$result = (new EmailTemplateController())->set(['update' => [$id => ['name' => 'Changed']]])->getArray();
			$this->assertArrayHasKey($id, $result['notUpdated'] ?? []);
			$result = (new EmailTemplateController())->set(['destroy' => [$id]])->getArray();
			$this->assertArrayHasKey($id, $result['notDestroyed'] ?? []);

			$this->actAs('stranger');
			$this->assertNull(Templates::findReadable($id));
			$this->assertSame([$id], (new EmailTemplateController())->get(['ids' => [$id]])->getArray()['notFound']);

			// the owner saves it again as the dialog does, with the attachments it shows
			$this->actAs('user');
			$result = (new EmailTemplateController())->set(['update' => [$id => [
				'name' => 'Offer 2',
				'attachments' => $got['attachments']
			]]])->getArray();
			$this->assertArrayHasKey($id, $result['updated'] ?? [], var_export($result['notUpdated'] ?? null, true));
			$this->assertSame(2, (int) (new \go\core\db\Query())->selectSingleValue('count(*)')->from('core_email_template_attachment')
				->where('emailTemplateId', '=', $id)->single(), "the inline image stays");

			$result = (new EmailTemplateController())->set(['destroy' => [$id]])->getArray();
			$this->assertSame([$id], $result['destroyed'] ?? null, var_export($result['notDestroyed'] ?? null, true));
		} finally {
			$this->actAs('admin');
			EmailTemplate::delete(['id' => $id]);
		}
	}
}
