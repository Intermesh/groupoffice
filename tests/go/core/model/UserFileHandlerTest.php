<?php
namespace go\core\model;

use go\core\auth\TemporaryState;
use PHPUnit\Framework\TestCase;

/**
 * A user keeps the program that opens files of an extension by default in the "fileHandlers" property
 */
class UserFileHandlerTest extends TestCase
{
	private static $authState;
	private static ?User $user = null;

	public static function setUpBeforeClass(): void
	{
		self::$authState = go()->getAuthState();

		$name = uniqid('filehandler');
		$user = new User();
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		self::assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		self::$user = $user;
	}

	public static function tearDownAfterClass(): void
	{
		go()->setAuthState(self::$authState);
		if (self::$user) {
			User::delete(['id' => self::$user->id]);
			self::$user = null;
		}
	}

	protected function setUp(): void
	{
		// users change their own defaults
		go()->setAuthState(new TemporaryState(self::$user->id));
	}

	protected function tearDown(): void
	{
		go()->setAuthState(self::$authState);
		go()->getDbConnection()->delete('core_user_file_handler', ['userId' => self::$user->id])->execute();
	}

	private function user(): User
	{
		return User::findById(self::$user->id);
	}

	/**
	 * @return array<string, string> extension => handler ID
	 */
	private function saved(): array
	{
		return array_map(fn($h) => $h['handlerId'], $this->user()->toArray(['fileHandlers'])['fileHandlers'] ?? []);
	}

	public function testUserSavesDefaultsPerExtension(): void
	{
		$user = $this->user();
		$this->assertEmpty($user->fileHandlers);

		$user->setValues(['fileHandlers' => [
			'docx' => ['handlerId' => 'community/documentserver'],
			'pdf' => ['handlerId' => 'browser']
		]]);
		$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));

		$this->assertEquals(['docx' => 'community/documentserver', 'pdf' => 'browser'], $this->saved());
	}

	public function testDefaultsAreChangedAndRemoved(): void
	{
		$user = $this->user();
		$user->setValues(['fileHandlers' => ['docx' => ['handlerId' => 'browser'], 'pdf' => ['handlerId' => 'browser']]]);
		$this->assertTrue($user->save());

		// The client sends the whole map: what isn't in it is removed
		$user = $this->user();
		$user->setValues(['fileHandlers' => ['docx' => ['handlerId' => 'download']]]);
		$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));

		$this->assertEquals(['docx' => 'download'], $this->saved());
	}

	public static function invalid(): array
	{
		return [
			'upper case extension' => ['DOCX', 'browser'],
			'extension with a dot' => ['.docx', 'browser'],
			'extension with a path' => ['../a', 'browser'],
			'long extension' => [str_repeat('a', 21), 'browser'],
			'handler with markup' => ['docx', '<script>'],
			'empty handler' => ['docx', '']
		];
	}

	/**
	 * @dataProvider invalid
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('invalid')]
	public function testInvalidDefaultIsRefused(string $extension, string $handlerId): void
	{
		$user = $this->user();
		$user->setValues(['fileHandlers' => [$extension => ['handlerId' => $handlerId]]]);

		$this->assertFalse($user->save());
		$this->assertEquals([], $this->saved());
	}

	/**
	 * Another user may not change them
	 */
	public function testOtherUserCannotChangeDefaults(): void
	{
		$name = uniqid('fhother');
		go()->setAuthState(self::$authState);
		$other = new User();
		$other->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		$this->assertTrue($other->save());

		try {
			go()->setAuthState(new TemporaryState($other->id));
			$this->assertFalse($this->user()->hasPermissionLevel(Acl::LEVEL_WRITE));
		} finally {
			go()->setAuthState(self::$authState);
			User::delete(['id' => $other->id]);
		}
	}
}
