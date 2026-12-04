<?php
namespace go\modules\business\documentserver;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\business\documentserver\model\FileToken;
use PHPUnit\Framework\TestCase;

/**
 * The document server calls the download and callback pages with a file token, which runs the request as the user it
 * was made for, and only for that page and file
 */
class ModuleTest extends TestCase
{
	use DocumentServerFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		self::setUpDocumentServer();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownDocumentServer();
	}

	public function testFileTokenRunsAsItsUser(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_CALLBACK, self::$file->id, self::$owner->id, 8);
		$state = Module::authenticateDocumentServer(FileToken::PURPOSE_CALLBACK, self::$file->id, $token);

		$this->assertInstanceOf(TemporaryState::class, $state);
		$this->assertSame((int) self::$owner->id, (int) $state->getUserId());
		$this->assertSame(8, Module::fileToken()->sessionId);
	}

	public function testFileTokenOnlyWorksForItsPageAndFile(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_DOWNLOAD, self::$file->id, self::$owner->id);

		$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_CALLBACK, self::$file->id, $token));
		$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, self::$file->id + 1, $token));
		$this->assertNull(Module::fileToken());
	}

	public function testFileTokenOfDisabledUserIsRefused(): void
	{
		$token = FileToken::create(FileToken::PURPOSE_DOWNLOAD, self::$file->id, self::$owner->id);

		$state = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		self::$owner->enabled = false;
		$this->assertTrue(self::$owner->save());
		try {
			$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, self::$file->id, $token));
		} finally {
			self::$owner->enabled = true;
			self::$owner->save();
			go()->setAuthState($state);
		}
	}

	public function testFileTokenOfUserWithoutAccessCannotDownload(): void
	{
		$state = go()->getAuthState();
		$ignoreAcl = \GO::$ignoreAclPermissions;
		$disableModelCache = \GO::$disableModelCache;
		self::actAs(User::ID_SUPER_ADMIN);
		$stranger = new User();
		$name = uniqid('dsstranger');
		$stranger->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		$this->assertTrue($stranger->save(), var_export($stranger->getValidationErrors(), true));

		try {
			\GO::$ignoreAclPermissions = false;
			// cached models keep the permission level of the user that loaded them
			\GO::$disableModelCache = true;

			$token = FileToken::create(FileToken::PURPOSE_DOWNLOAD, self::$file->id, $stranger->id);
			$tokenState = Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, self::$file->id, $token);
			$this->assertNotNull($tokenState);
			go()->setAuthState($tokenState);
			\GO::session()->setCurrentUser($tokenState->getUserId());

			$controller = (new \ReflectionClass(controller\CallbackController::class))->newInstanceWithoutConstructor();
			try {
				$controller->downloadFile(self::$file->id);
				$this->fail('A user without access to the file downloaded it with a file token');
			} catch (\GO\Base\Exception\AccessDenied $e) {
				// Refused when the file is loaded
				$this->assertInstanceOf(\GO\Base\Exception\AccessDenied::class, $e);
			} catch (\go\core\http\Exception $e) {
				$this->assertSame(403, $e->getCode());
			}
		} finally {
			\GO::$ignoreAclPermissions = $ignoreAcl;
			\GO::$disableModelCache = $disableModelCache;
			self::actAs(User::ID_SUPER_ADMIN);
			User::delete(['id' => $stranger->id]);
			go()->setAuthState($state);
		}
	}

	public function testUnknownAccessTokenIsRefused(): void
	{
		$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, self::$file->id, bin2hex(random_bytes(20))));
	}

	/**
	 * Serve a file of the assistant plugin, and return its output and the headers that were set
	 *
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function assistantFile(string $file): array
	{
		$response = \go\core\http\Response::get();
		$names = ['Content-Type', 'Access-Control-Allow-Origin', 'X-Frame-Options', 'Status'];
		$response->setHeader('X-Frame-Options', 'SAMEORIGIN');
		ob_start();
		try {
			Module::get()->pageAssistant($file);
		} finally {
			$output = ob_get_clean();
		}
		$headers = [];
		foreach ($names as $name) {
			$headers[$name] = $response->getHeader($name)[0] ?? null;
			$response->removeHeader($name);
		}
		$headers['frame-ancestors'] = (string) \go\core\webclient\CSP::get();
		return [$output, $headers];
	}

	public function testAssistantPluginFiles(): void
	{
		$settings = model\Settings::get();
		$url = $settings->documentServerUrl;
		$settings->documentServerUrl = 'https://docs.example.com:8443/';
		$this->assertTrue($settings->save());
		try {
			[$output, $headers] = $this->assistantFile('config.json');
			$this->assertSame(agent\AgentService::PLUGIN_GUID, json_decode($output, true)['guid']);
			$this->assertSame('application/json', $headers['Content-Type']);
			// The editor loads it from the document server
			$this->assertSame('https://docs.example.com:8443', $headers['Access-Control-Allow-Origin']);
			$this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);

			// The editor shows it in a frame of its own frame
			[$output, $headers] = $this->assistantFile('index.html');
			$this->assertStringContainsString('code.js', $output);
			$this->assertNull($headers['X-Frame-Options']);
			$this->assertNull($headers['Access-Control-Allow-Origin']);
			$this->assertMatchesRegularExpression("#frame-ancestors [^;]*'self'[^;]* https://docs\.example\.com:8443#", $headers['frame-ancestors']);

			// Only the files of the plugin
			foreach (['README.md', '../Module.php', '..', '', 'config.json/', 'CONFIG.JSON'] as $file) {
				$this->assertNull(Module::assistantFile($file), $file);
			}
			$this->assertFileExists(Module::assistantFile('plugins.js'));
		} finally {
			$settings->documentServerUrl = $url;
			$settings->save();
		}
	}
}
