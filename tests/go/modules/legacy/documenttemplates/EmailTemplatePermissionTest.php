<?php
namespace go\modules\legacy\documenttemplates;

use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl as LegacyAcl;
use GO\Base\Model\Template;
use GO\Documenttemplates\Controller\EmailTemplateController;
use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\core\util\StringUtil;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;

/**
 * An e-mail from a template is filled with the data of the linked items. The user must be able to read those items.
 */
class EmailTemplatePermissionTest extends TestCase
{
	private static $originalAuthState;
	private static ?User $user = null;
	private static ?Template $template = null;
	/** @var AddressBook[] */
	private static array $books = [];
	private static Contact $privateContact;
	private static Contact $sharedContact;

	private array $post;
	/** Settings of the shared template model, which the controllers change */
	private array $templateSettings;

	public static function setUpBeforeClass(): void
	{
		if (!class_exists(EmailTemplateController::class) || !go()->getModule('community', 'addressbook')) {
			self::markTestSkipped('The documenttemplates and addressbook modules are required');
		}

		self::$originalAuthState = go()->getAuthState();
		try {
			self::actAs(User::ID_SUPER_ADMIN);

			$name = uniqid('mailtemplate');
			$user = new User();
			$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			if (!$user->save()) {
				throw new \Exception($user->getValidationErrorsAsString());
			}
			self::$user = $user;

			self::$privateContact = self::createContact('Private', []);
			self::$sharedContact = self::createContact('Shared', [$user->getPersonalGroup()->id => Acl::LEVEL_READ]);

			$template = new Template();
			$template->name = uniqid('permtemplate');
			$template->type = Template::TYPE_EMAIL;
			$template->content = implode("\r\n", [
				'Subject: For {contact:firstName}',
				'MIME-Version: 1.0',
				'Content-Type: text/html; charset=UTF-8',
				'',
				'<p>Hello {contact:firstName}</p>'
			]);
			if (!$template->save(true)) {
				throw new \Exception(var_export($template->getValidationErrors(), true));
			}
			self::$template = $template;
			$template->acl->addGroup($user->getPersonalGroup()->id, LegacyAcl::READ_PERMISSION);
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::cleanUp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
	}

	private static function cleanUp(): void
	{
		if (!isset(self::$originalAuthState)) {
			return;
		}
		self::actAs(User::ID_SUPER_ADMIN);
		self::$template?->delete(true);
		foreach (self::$books as $book) {
			AddressBook::delete(['id' => $book->id]);
		}
		if (self::$user) {
			User::delete(['id' => self::$user->id]);
		}
		self::$template = null;
		self::$books = [];
		self::$user = null;
		go()->setAuthState(self::$originalAuthState);
	}

	protected function setUp(): void
	{
		$this->post = $_POST;

		$model = Template::model();
		$lineBreak = new \ReflectionProperty(Template::class, '_lineBreak');
		$this->templateSettings = [$lineBreak->getValue($model), $model->htmlSpecialChars, Template::$attributesFormat];
		// Only for documents. Another test in the same process can have set it.
		$lineBreak->setValue($model, null);

		self::actAs(self::$user->id);
	}

	protected function tearDown(): void
	{
		$_POST = $this->post;

		$model = Template::model();
		[$lineBreak, $model->htmlSpecialChars, Template::$attributesFormat] = $this->templateSettings;
		(new \ReflectionProperty(Template::class, '_lineBreak'))->setValue($model, $lineBreak);

		self::actAs(User::ID_SUPER_ADMIN);
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	/**
	 * A contact in its own address book
	 *
	 * @param array<int, int> $acl Levels by group ID, besides the administrators
	 */
	private static function createContact(string $name, array $acl): Contact
	{
		$book = new AddressBook();
		$book->name = uniqid($name);
		$book->setAcl([Group::ID_ADMINS => Acl::LEVEL_MANAGE] + $acl);
		if (!$book->save()) {
			throw new \Exception($book->getValidationErrorsAsString());
		}
		self::$books[] = $book;

		$contact = new Contact();
		$contact->setValues([
			'addressBookId' => $book->id,
			'firstName' => $name,
			'emailAddresses' => [['type' => 'work', 'email' => strtolower($name) . '@example.com']]
		]);
		if (!$contact->save()) {
			throw new \Exception($contact->getValidationErrorsAsString());
		}
		return $contact;
	}

	/**
	 * The data for the composer
	 *
	 * @param string[] $links Like "go\modules\community\addressbook\model\Contact:1"
	 */
	private function compose(array $links): array
	{
		$_POST = [
			'template_id' => self::$template->id,
			'content_type' => 'html',
			'selected_links' => json_encode($links)
		];
		ob_start();
		try {
			(new \ReflectionMethod(EmailTemplateController::class, 'actionEmailcomposer'))->invoke(new EmailTemplateController());
		} finally {
			$output = ob_get_clean();
		}
		return json_decode($output, true, 512, JSON_THROW_ON_ERROR)['data'];
	}

	public function testReadableItem(): void
	{
		$data = $this->compose([Contact::class . ':' . self::$sharedContact->id]);

		$this->assertStringContainsString('Hello Shared', $data['htmlbody']);
		$this->assertSame('For Shared', $data['subject']);
		$this->assertStringContainsString('shared@example.com', $data['to']);
	}

	public function testUnreadableItem(): void
	{
		$this->expectException(AccessDenied::class);
		$this->compose([Contact::class . ':' . self::$privateContact->id]);
	}

	public function testUnreadableItemAfterReadableItem(): void
	{
		$this->expectException(AccessDenied::class);
		$this->compose([Contact::class . ':' . self::$sharedContact->id, Contact::class . ':' . self::$privateContact->id]);
	}

	public function testItemThatDoesNotExist(): void
	{
		$this->expectException(AccessDenied::class);
		$this->compose([Contact::class . ':999999999']);
	}

	public function testClassThatIsNotAnEntity(): void
	{
		$this->expectException(AccessDenied::class);
		$this->compose([StringUtil::class . ':1']);
	}
}
