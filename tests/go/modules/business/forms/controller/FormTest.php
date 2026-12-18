<?php
namespace go\modules\business\forms\controller;

use go\core\auth\TemporaryState;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\forms\model\FormBook;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * The e-mail to the participants of a form only attaches blobs the user may read
 */
class FormTest extends TestCase
{
	use ModuleTablesTrait;

	private static $authState;
	private static ?User $user = null;
	private static ?FormBook $book = null;
	private static ?\go\modules\business\forms\model\Form $form = null;

	/** @var string[] */
	private array $blobIds = [];

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'forms', $path . 'forms/install/install.sql');

			$name = uniqid('formsend');
			self::$user = new User();
			self::$user->setValues([
				'username' => $name,
				'displayName' => $name,
				'email' => $name . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			if (!self::$user->save()) {
				throw new \Exception(self::$user->getValidationErrorsAsString());
			}

			self::$book = new FormBook();
			self::$book->name = $name;
			self::$book->setAcl([self::$user->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
			if (!self::$book->save()) {
				throw new \Exception(self::$book->getValidationErrorsAsString());
			}

			self::$form = new \go\modules\business\forms\model\Form();
			self::$form->bookId = self::$book->id;
			self::$form->title = $name;
			self::$form->description = '';
			if (!self::$form->save()) {
				throw new \Exception(self::$form->getValidationErrorsAsString());
			}
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails
			self::cleanUp();
			throw $e;
		}
		go()->setAuthState(self::$authState);
	}

	public static function tearDownAfterClass(): void
	{
		self::cleanUp();
	}

	private static function cleanUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		if (isset(self::$book->id)) {
			FormBook::delete(['id' => self::$book->id]);
		}
		if (isset(self::$user->id)) {
			User::delete(['id' => self::$user->id]);
		}
		self::uninstallModuleTables();
		go()->setAuthState(self::$authState);
	}

	protected function tearDown(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach ($this->blobIds as $id) {
			Blob::delete(['id' => $id]);
		}
		$this->blobIds = [];
		go()->setAuthState(self::$authState);
	}

	/**
	 * Without a license the module is only available to administrators, so the constructor is skipped as if the user may
	 * use the module.
	 */
	private function controller(): Form
	{
		return (new \ReflectionClass(Form::class))->newInstanceWithoutConstructor();
	}

	private function blobOf(int $userId): string
	{
		go()->setAuthState(new TemporaryState($userId));
		$blob = Blob::fromString(uniqid('form attachment', true));
		$blob->name = 'attachment.txt';
		$blob->type = 'text/plain';
		$this->assertTrue($blob->save());
		$this->blobIds[] = $blob->id;
		return $blob->id;
	}

	private function send(string $blobId): array
	{
		go()->setAuthState(new TemporaryState(self::$user->id));
		return $this->controller()->send([
			'id' => self::$form->id,
			'subject' => 'Test',
			'body' => 'Test',
			'attachments' => [['id' => $blobId]]
		]);
	}

	public function testOwnBlobIsAttached(): void
	{
		// No participants, so nothing is sent, but the attachment passed the check
		$this->assertSame(0, $this->send($this->blobOf(self::$user->id))['sent']);
	}

	public function testBlobOfOtherUserIsRefused(): void
	{
		$blobId = $this->blobOf(User::ID_SUPER_ADMIN);

		$this->expectException(NotFound::class);
		$this->send($blobId);
	}
}
