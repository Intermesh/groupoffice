<?php

namespace go\modules\community\files\service;

use go\core\auth\TemporaryState;
use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use go\core\util\DateTime;
use GO\Tickets\Controller\TicketController;
use GO\Tickets\Model\Message;
use GO\Tickets\Model\Ticket;
use GO\Tickets\Model\Type;
use PHPUnit\Framework\TestCase;
use Throwable;

require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * The folders of models of the old framework, on tickets: a ticket type has an ACL of its own, so it always has a
 * folder, and a ticket has the ACL of its type and gets a folder when it's needed.
 *
 * The tests run on the old files module here, and on the new one in {@see FileNodeModelFolderTest}.
 */
class ModelFolderTest extends TestCase
{
	/**
	 * @return class-string<FilesService>
	 */
	protected static function implementation(): string
	{
		return LegacyFilesService::class;
	}

	use ModuleTablesTrait;

	protected static User $owner;
	protected static User $reader;
	protected static User $stranger;

	/** The reader may read its tickets */
	protected static Type $shared;
	/** Only the owner has access */
	protected static Type $private;

	private static string $language;

	/** @var int[] */
	private array $ticketIds = [];

	private $authState;

	public static function setUpBeforeClass(): void
	{
		self::$language = go()->getLanguage()->getIsoCode();
		$authState = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		FilesService::useImplementation(static::implementation());
		try {
			self::installModuleTables(null, 'tickets', go()->getEnvironment()->getInstallFolder()->getPath() . '/modules/tickets/install/install.sql');
			self::$owner = self::newUser();
			self::$reader = self::newUser();
			self::$stranger = self::newUser();
			self::$shared = self::newType([self::$owner->id => Acl::LEVEL_DELETE, self::$reader->id => Acl::LEVEL_READ]);
			self::$private = self::newType([self::$owner->id => Acl::LEVEL_DELETE]);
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
			go()->getLanguage()->setLanguage(self::$language);
		}
	}

	private static function cleanUp(): void
	{
		try {
			foreach (['shared', 'private'] as $type) {
				if (isset(self::$$type) && !self::$$type->isNew) {
					self::$$type->delete(true);
				}
			}
			foreach (['owner', 'reader', 'stranger'] as $user) {
				if (isset(self::$$user) && !self::$$user->isNew()) {
					User::delete(['id' => self::$$user->id]);
				}
			}
			\go\core\http\PostResponseProcessor::get()->runTasks();
			self::uninstallModuleTables();
		} finally {
			// after the cleanup, which deletes folders through the service
			FilesService::useImplementation(null);
		}
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		foreach ($this->ticketIds as $id) {
			$ticket = Ticket::model()->findByPk($id, false, true);
			if ($ticket) {
				$ticket->delete(true);
			}
		}
		go()->setAuthState($this->authState);
	}

	private static function newUser(): User
	{
		$name = uniqid('modelfolder');
		$user = new User();
		$user->setValues([
			'username' => $name,
			'displayName' => $name,
			'email' => $name . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());

		return $user;
	}

	/**
	 * @param array<int, int> $levels Level by user ID
	 */
	protected static function newType(array $levels): Type
	{
		$type = new Type();
		$type->name = uniqid('Type');
		self::assertTrue($type->save(), implode(', ', $type->getValidationErrors()));
		foreach ($levels as $userId => $level) {
			$type->acl->addGroup(User::findById($userId)->getPersonalGroup()->id, $level);
		}
		return $type;
	}

	protected static function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	protected function newTicket(Type $type): Ticket
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$ticket = new Ticket();
		$ticket->type_id = $type->id;
		$ticket->subject = 'Files of a ticket';
		$ticket->first_name = 'Customer';
		$ticket->last_name = 'Of tickets';
		$ticket->email = 'customer@example.com';
		$this->assertTrue($ticket->save(), implode(', ', $ticket->getValidationErrors()));
		$this->ticketIds[] = $ticket->id;

		return $ticket;
	}

	protected static function reload(Ticket $ticket): Ticket
	{
		// without the cache of the model
		return Ticket::model()->findByPk($ticket->id, false, true, true);
	}

	/**
	 * A model with an ACL of its own has a folder from the start, with that ACL
	 */
	public function testAModelWithAnAclHasAFolder(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		$type = Type::model()->findByPk(self::$shared->id, false, true);
		$this->assertGreaterThan(0, (int) $type->files_folder_id);
		$folder = FilesService::system()->getFolder((int) $type->files_folder_id);
		$this->assertEquals($type->acl_id, $folder->aclId);
		$this->assertSame($folder->id, FilesService::system()->entityFolder($type)->id);
	}

	public function testTheFolderIsCreatedAndStored(): void
	{
		$ticket = $this->newTicket(self::$shared);
		$this->assertNull(FilesService::system()->entityFolder($ticket, false));
		$this->assertSame(0, (int) self::reload($ticket)->files_folder_id, 'no folder until it is needed');

		$folder = FilesService::system()->entityFolder($ticket);
		$this->assertEquals($folder->id, self::reload($ticket)->files_folder_id, 'stored in the database');
		$this->assertEquals(self::$shared->acl_id, $folder->aclId, 'the folder has the ACL of the type');
		$this->assertSame($folder->id, FilesService::system()->entityFolder(self::reload($ticket))->id, 'the same folder again');
	}

	public function testPermissions(): void
	{
		$ticket = $this->newTicket(self::$shared);

		self::actAs(self::$stranger->id);
		try {
			FilesService::get()->entityFolder(self::reload($ticket), false);
			$this->fail('A user without access to the ticket got its folder');
		} catch (Forbidden) {
		}

		self::actAs(self::$reader->id);
		try {
			FilesService::get()->entityFolder(self::reload($ticket));
			$this->fail('A reader of the ticket created its folder');
		} catch (Forbidden) {
		}

		self::actAs(self::$owner->id);
		$folder = FilesService::get()->entityFolder(self::reload($ticket));
		$file = FilesService::get()->add($folder->id, 'for the reader', 'ticket.txt');

		self::actAs(self::$reader->id);
		$this->assertEquals($folder->id, FilesService::get()->entityFolder(self::reload($ticket), false)->id);
		$this->assertSame('for the reader', FilesService::get()->contents($file->id));
	}

	/**
	 * A ticket that moves to another type moves its folder, which gets the permissions of the new type
	 */
	public function testTheFolderFollowsTheModel(): void
	{
		$ticket = $this->newTicket(self::$shared);
		$folder = FilesService::system()->entityFolder($ticket);
		$file = FilesService::system()->add($folder->id, 'moves along', 'along.txt');

		self::actAs(User::ID_SUPER_ADMIN);
		$ticket = self::reload($ticket);
		$ticket->type_id = self::$private->id;
		$this->assertTrue($ticket->save(), implode(', ', $ticket->getValidationErrors()));

		$moved = FilesService::system()->entityFolder(self::reload($ticket), false);
		$this->assertStringContainsString(self::$private->name, FilesService::system()->folderPath($moved->id));
		$this->assertEquals(self::$private->acl_id, $moved->aclId);
		$this->assertSame(['along.txt'], array_map(fn(FileInfo $f) => $f->name, FilesService::system()->listFiles($moved->id)));

		// only after the move: the levels are cached for the request
		self::actAs(self::$reader->id);
		try {
			FilesService::get()->contents($file->id);
			$this->fail('The reader of the old type still reads the file');
		} catch (Forbidden) {
		}
		self::actAs(self::$owner->id);
		$this->assertSame('moves along', FilesService::get()->contents($file->id));
	}

	public function testDeletingTheModelDeletesItsFolder(): void
	{
		$ticket = $this->newTicket(self::$shared);
		$folder = FilesService::system()->entityFolder($ticket);
		$file = FilesService::system()->add($folder->id, 'x', 'gone.txt');

		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertTrue(self::reload($ticket)->delete(true));

		foreach ([fn() => FilesService::system()->getFolder($folder->id), fn() => FilesService::system()->getFile($file->id)] as $call) {
			try {
				$call();
				$this->fail('Still there after deleting the ticket');
			} catch (NotFound) {
			}
		}
	}

	/**
	 * A private method of the ticket controller, on the implementation of this test
	 */
	private function ticketController(string $method, mixed ...$args): mixed
	{
		return (new \ReflectionMethod(TicketController::class, $method))->invoke(new TicketController(), ...$args);
	}

	/**
	 * The e-mail that a ticket is made from has its attachments as temporary files
	 */
	public function testTicketGetsTheTemporaryFiles(): void
	{
		$ticket = $this->newTicket(self::$shared);
		$this->assertSame([], $this->ticketController('ticketFiles', $ticket));

		$name = uniqid('attachment') . '.txt';
		$tmpFile = \GO::config()->tmpdir . $name;
		file_put_contents($tmpFile, 'test');
		$this->ticketController('saveTemporaryFiles', $ticket, [['name' => $name, 'tmp_file' => $name]]);

		$this->assertFileDoesNotExist($tmpFile);
		$files = $this->ticketController('ticketFiles', $ticket);
		$this->assertSame([$name], array_column($files, 'name'));
		$this->assertSame(4, $files[0]['size']);
		$this->assertSame('txt', $files[0]['extension']);

		$message = new Message();
		$message->ticket_id = $ticket->id;
		$message->attachments = $name . '/gone.txt';
		$this->assertSame([$name], array_keys($message->getFiles()));
	}

	/**
	 * The path of a temporary file comes from the browser
	 */
	public function testOnlyTemporaryFilesGoToATicket(): void
	{
		$ticket = $this->newTicket(self::$shared);
		$outside = tempnam(dirname(rtrim(realpath(\GO::config()->tmpdir), '/')), 'outside');
		$this->assertNotFalse($outside);
		try {
			$this->ticketController('saveTemporaryFiles', $ticket, [['tmp_file' => '../' . basename($outside)]]);
			$this->fail('A file outside the temporary folder was added');
		} catch (NotFound) {
			$this->assertFileExists($outside);
			$this->assertSame([], $this->ticketController('ticketFiles', $ticket));
		} finally {
			unlink($outside);
		}
	}

	/**
	 * A share link publishes the file
	 */
	public function testShareUrlNeedsWritePermission(): void
	{
		$ticket = $this->newTicket(self::$shared);
		$system = FilesService::system();
		$file = $system->add($system->entityFolder($ticket)->id, 'test', 'share.txt');
		$expiresAt = new DateTime('+1 day');

		$this->assertStringStartsWith('http', $system->shareUrl($file->id, $expiresAt));
		foreach ([self::$reader, self::$stranger] as $user) {
			self::actAs($user->id);
			try {
				FilesService::get()->shareUrl($file->id, $expiresAt);
				$this->fail('Shared without write permission');
			} catch (Forbidden | NotFound $e) {
				$this->addToAssertionCount(1);
			}
		}
	}
}
