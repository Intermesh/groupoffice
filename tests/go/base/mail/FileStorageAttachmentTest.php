<?php
namespace go\base\mail;

use GO\Base\Exception\AccessDenied;
use GO\Base\Mail\Message;
use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\files\service\FilesService;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A mail composed in the browser can attach files of the files module by their path. The path comes from the client,
 * so only files that the user may read are attached.
 */
class FileStorageAttachmentTest extends TestCase
{
	private static User $reader;
	private static User $stranger;
	private static ?NoteBook $noteBook = null;
	private static string $path;

	private $authState;
	private static string $language;

	public static function setUpBeforeClass(): void
	{
		// Acting as a new user switches to the language of that user
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::$reader = self::newUser();
			self::$stranger = self::newUser();

			self::$noteBook = new NoteBook();
			self::$noteBook->name = uniqid('mailattachment');
			self::$noteBook->setAcl([self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
			if (!self::$noteBook->save()) {
				throw new \Exception(self::$noteBook->getValidationErrorsAsString());
			}

			$files = FilesService::system();
			$folder = $files->entityFolder(self::$noteBook);
			// The name of a stored file ends up in the path, the blob has none
			$file = $files->add($folder->id, "PK\x03\x04 not really a document", 'report.docx');
			self::$path = $files->path($file->id);
		} catch (Throwable $e) {
			self::cleanUp();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			self::cleanUp();
		} finally {
			go()->setAuthState($authState);
		}
		go()->getLanguage()->setLanguage(self::$language);
	}

	private static function cleanUp(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		if (self::$noteBook && !self::$noteBook->isNew()) {
			NoteBook::delete(['id' => self::$noteBook->id]);
			self::$noteBook = null;
		}
		$ids = [];
		foreach (['reader', 'stranger'] as $user) {
			if (isset(self::$$user) && !self::$$user->isNew()) {
				$ids[] = self::$$user->id;
			}
		}
		if ($ids) {
			User::delete(['id' => $ids]);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		go()->setAuthState($this->authState);
	}

	private static function newUser(): User
	{
		$name = uniqid('mailattachment');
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

		return $user;
	}

	private static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function attach(): Message
	{
		$message = new Message();
		$message->handleEmailFormInput([
			'content_type' => 'plain',
			'plainbody' => 'See attachment',
			'attachments' => json_encode([['tmp_file' => self::$path, 'from_file_storage' => true, 'fileName' => 'Report.docx']])
		]);

		return $message;
	}

	public function testReaderMayAttach(): void
	{
		self::actAs(self::$reader->id);
		$attachments = $this->attach()->getAttachments();

		$this->assertCount(1, $attachments);
		$this->assertSame('Report.docx', $attachments[0]->getFilename());
		$this->assertSame(
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
			$attachments[0]->getContentType(),
			'the type of the file, not of its content'
		);
		$this->assertSame("PK\x03\x04 not really a document", $attachments[0]->getFile()->getContents());
	}

	public function testStrangerMayNotAttach(): void
	{
		self::actAs(self::$stranger->id);
		$this->expectException(AccessDenied::class);
		$this->attach();
	}

	public function testInlineImage(): void
	{
		$body = '<p><img src="?r=files/file/download&path=x&token=inline-token"></p>';
		$params = [
			'content_type' => 'html',
			'htmlbody' => $body,
			'inlineAttachments' => json_encode([['tmp_file' => self::$path, 'from_file_storage' => true, 'blobId' => null, 'token' => 'inline-token']])
		];

		self::actAs(self::$reader->id);
		$message = new Message();
		$message->handleEmailFormInput($params);
		$this->assertCount(1, $message->getAttachments());
		$this->assertSame('report.docx', $message->getAttachments()[0]->getFilename(), 'the name of the file, not of its blob');

		self::actAs(self::$stranger->id);
		$this->expectException(AccessDenied::class);
		(new Message())->handleEmailFormInput($params);
	}
}
