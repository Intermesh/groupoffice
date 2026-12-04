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
			$this->assertStringContainsString('runner.js', $output);
			$this->assertNull($headers['X-Frame-Options']);
			$this->assertNull($headers['Access-Control-Allow-Origin']);
			$this->assertMatchesRegularExpression("#frame-ancestors [^;]*'self'[^;]* https://docs\.example\.com:8443#", $headers['frame-ancestors']);

			// Only the files of the plugin
			foreach (['README.md', '../Module.php', '..', '', 'config.json/', 'CONFIG.JSON'] as $file) {
				$this->assertNull(Module::assistantFile($file), $file);
			}
			$this->assertFileExists(Module::assistantFile('plugins.js'));
			$this->assertFileExists(Module::assistantFile('runner.js'));
		} finally {
			$settings->documentServerUrl = $url;
			$settings->save();
		}
	}

	/**
	 * Run the script page of the Document Builder with a token, and return its output
	 */
	private function builderScript(string $token, int $fileId, string $purpose = FileToken::PURPOSE_BUILDER): string
	{
		$state = go()->getAuthState();
		$disableModelCache = \GO::$disableModelCache;
		// Cached models keep the permission level of the user that loaded them
		\GO::$disableModelCache = true;
		$tokenState = Module::authenticateDocumentServer($purpose, $fileId, $token);
		$this->assertNotNull($tokenState, 'The token was refused');
		go()->setAuthState($tokenState);
		\GO::session()->setCurrentUser($tokenState->getUserId());

		$response = \go\core\http\Response::get();
		ob_start();
		try {
			(new \ReflectionClass(controller\BuilderController::class))->newInstanceWithoutConstructor()->script($fileId);
		} finally {
			$output = ob_get_clean();
			$response->removeHeader('Content-Type');
			$response->removeHeader('Cache-Control');
			// Forget the token
			Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, $fileId, '');
			\GO::$disableModelCache = $disableModelCache;
			go()->setAuthState($state);
			\GO::session()->setCurrentUser($state->getUserId());
		}
		return $output;
	}

	/**
	 * @return int The HTTP status of the refusal
	 */
	private function builderScriptRefused(string $token, int $fileId, string $purpose = FileToken::PURPOSE_BUILDER): int
	{
		try {
			$this->builderScript($token, $fileId, $purpose);
		} catch (\go\core\http\Exception $e) {
			return $e->getCode();
		} catch (\GO\Base\Exception\AccessDenied $e) {
			return 403;
		}
		$this->fail('The script was served');
	}

	/**
	 * The script of the Document Builder opens the file with a download URL. It's only served with a builder token
	 * for the file, to a user who may read the file.
	 */
	public function testBuilderScript(): void
	{
		$script = $this->builderScript(FileToken::create(FileToken::PURPOSE_BUILDER, self::$file->id, self::$owner->id), (int) self::$file->id);

		$this->assertMatchesRegularExpression('#^builder\.OpenFile\("([^"]+)"\);$#m', $script);
		preg_match('#^builder\.OpenFile\("([^"]+)"\);$#m', $script, $m);
		$url = json_decode('"' . $m[1] . '"');
		$this->assertStringContainsString('/business/documentserver/download/' . self::$file->id, $url);
		parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
		$download = FileToken::verify($query['token'] ?? '', FileToken::PURPOSE_DOWNLOAD, (int) self::$file->id);
		$this->assertNotNull($download);
		$this->assertSame((int) self::$owner->id, $download->userId);
		$this->assertStringContainsString('builder.SaveFile("docx", "output.docx");', $script);

		// A download token, which the document server gets in the editor config, doesn't give the script
		$this->assertSame(403, $this->builderScriptRefused(FileToken::create(FileToken::PURPOSE_DOWNLOAD, self::$file->id, self::$owner->id), (int) self::$file->id, FileToken::PURPOSE_DOWNLOAD));
		$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_BUILDER, self::$file->id, FileToken::create(FileToken::PURPOSE_BUILDER, self::$file->id + 1, self::$owner->id)));
	}

	public function testBuilderScriptNeedsReadPermission(): void
	{
		$state = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		$stranger = new User();
		$name = uniqid('dsbuilder');
		$stranger->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		$this->assertTrue($stranger->save(), $stranger->getValidationErrorsAsString());
		go()->setAuthState($state);

		try {
			$this->assertSame(403, $this->builderScriptRefused(FileToken::create(FileToken::PURPOSE_BUILDER, self::$file->id, $stranger->id), (int) self::$file->id));
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			User::delete(['id' => $stranger->id]);
			go()->setAuthState($state);
		}
	}
}
