<?php
namespace go\modules\community\documentserver;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\documentserver\model\FileToken;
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

	/**
	 * The editor runs on the origin of the document server, so a logo without the host of GroupOffice is a broken image
	 */
	public function testLogoUrlIsAnAbsoluteUrlOfGroupOffice(): void
	{
		$base = rtrim(go()->getSettings()->URL, '/') . '/';
		$url = Module::logoUrl();

		$this->assertMatchesRegularExpression('#^https?://#', $url);
		$this->assertStringStartsWith($base, $url);
		$this->assertFileExists(go()->getEnvironment()->getInstallPath() . '/' . substr($url, strlen($base)));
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
	 * An access token in an older URL works while it's good for a login, and never as a session of the user
	 */
	public function testAccessTokenMustBeValid(): void
	{
		$token = new \go\core\model\Token();
		$token->userId = self::$owner->id;
		$this->assertTrue($token->setAuthenticated(false));
		try {
			$state = Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, self::$file->id, $token->accessToken);
			$this->assertInstanceOf(TemporaryState::class, $state);
			$this->assertSame((int) self::$owner->id, (int) $state->getUserId());

			$token->expiresAt = new \DateTime('-1 minute', new \DateTimeZone('UTC'));
			$this->assertTrue($token->save());
			$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, self::$file->id, $token->accessToken), 'expired');

			$token->expiresAt = new \DateTime('+1 hour', new \DateTimeZone('UTC'));
			$this->assertTrue($token->save());
			self::$owner->enabled = false;
			$this->assertTrue(self::$owner->save());
			// Disabling a user removes their tokens too. This one is as if it was left behind.
			$token = new \go\core\model\Token();
			$token->userId = self::$owner->id;
			$this->assertTrue($token->setAuthenticated(false));
			$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_DOWNLOAD, self::$file->id, $token->accessToken), 'disabled user');
		} finally {
			self::$owner->enabled = true;
			self::$owner->save();
			\go\core\model\Token::delete(['userId' => self::$owner->id]);
		}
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
			// The editor loads it from the document server, and the plugin from its sandbox without an origin
			$this->assertSame('*', $headers['Access-Control-Allow-Origin']);
			$this->assertStringNotContainsString('sandbox', $headers['frame-ancestors']);
			$this->assertSame('SAMEORIGIN', $headers['X-Frame-Options']);

			// The editor shows it in a frame of its own frame
			[$output, $headers] = $this->assistantFile('index.html');
			$this->assertStringContainsString('code.js', $output);
			$this->assertStringContainsString('runner.js', $output);
			$this->assertNull($headers['X-Frame-Options']);
			$this->assertNull($headers['Access-Control-Allow-Origin']);
			$this->assertMatchesRegularExpression("#frame-ancestors [^;]*'self'[^;]* https://docs\.example\.com:8443#", $headers['frame-ancestors']);
			// The plugin library runs code that the editor sends, so the page never has the origin of GroupOffice
			$this->assertMatchesRegularExpression('#(^|;)sandbox allow-scripts;#', $headers['frame-ancestors']);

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
	 * A running job of the Document Builder, as AgentService makes it
	 */
	private function builderJob(int $fileId, int $userId, string $path = model\DocumentAgentJob::PATH_BUILDER, array $operations = []): model\DocumentAgentJob
	{
		$job = model\DocumentAgentJob::make($fileId, $userId, 4, model\Author::agent(4, $userId), 'Claude (for Owner)', model\DocumentAgentJob::KIND_EDIT, $operations, $path);
		$job->status = model\DocumentAgentJob::STATUS_RUNNING;
		$this->assertTrue($job->save(), $job->getValidationErrorsAsString());
		return $job;
	}

	private function builderToken(int $fileId, int $userId, ?int $jobId): string
	{
		return FileToken::create(FileToken::PURPOSE_BUILDER, $fileId, $userId, null, null, null, $jobId);
	}

	/**
	 * The script of the Document Builder opens the file with a download URL and contains the job. It's only served
	 * with a builder token for the file, for a running Document Builder job of the same user and file.
	 */
	public function testBuilderScript(): void
	{
		$operations = [['type' => 'insertParagraphs', 'after' => 0, 'text' => "Line\nbuilder.SaveFile(\"txt\", \"x.txt\");</script>'\""]];
		$job = $this->builderJob((int) self::$file->id, (int) self::$owner->id, model\DocumentAgentJob::PATH_BUILDER, $operations);
		$state = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		file_put_contents(self::$ownerFolder->fsFolder->path() . '/other.docx', 'other');
		$other = self::$ownerFolder->addFile('other.docx', true);
		go()->setAuthState($state);
		try {
			$script = $this->builderScript($this->builderToken((int) self::$file->id, (int) self::$owner->id, (int) $job->id), (int) self::$file->id);

			preg_match('#^builder\.OpenFile\("([^"]+)"\);$#m', $script, $m);
			$this->assertNotEmpty($m, 'The script doesn\'t open the file');
			$url = json_decode('"' . $m[1] . '"');
			$this->assertStringContainsString('/community/documentserver/download/' . self::$file->id, $url);
			parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
			$download = FileToken::verify($query['token'] ?? '', FileToken::PURPOSE_DOWNLOAD, (int) self::$file->id);
			$this->assertNotNull($download);
			$this->assertSame((int) self::$owner->id, $download->userId);
			$this->assertStringContainsString('builder.SaveFile("docx", "output.docx");', $script);

			// The job is data on one line, which text in it can't end
			$this->assertSame(1, preg_match('/^var goAssistantJob = (.*);$/m', $script, $line));
			$this->assertSame($operations, json_decode($line[1], true)['operations']);
			$this->assertSame(2, preg_match_all('/^builder\.SaveFile/m', $script));
			$this->assertStringNotContainsString('</script>', $script);

			$refused = [
				'download token' => [FileToken::create(FileToken::PURPOSE_DOWNLOAD, self::$file->id, self::$owner->id), FileToken::PURPOSE_DOWNLOAD],
				'no job' => [$this->builderToken((int) self::$file->id, (int) self::$owner->id, null)],
				'unknown job' => [$this->builderToken((int) self::$file->id, (int) self::$owner->id, (int) $job->id + 1000)],
				'job of another file' => [$this->builderToken((int) self::$file->id, (int) self::$owner->id, (int) $this->builderJob((int) $other->id, (int) self::$owner->id)->id)],
				'job in the editor' => [$this->builderToken((int) self::$file->id, (int) self::$owner->id, (int) $this->builderJob((int) self::$file->id, (int) self::$owner->id, model\DocumentAgentJob::PATH_TAB)->id)],
			];
			foreach ($refused as $case => $args) {
				$this->assertSame(403, $this->builderScriptRefused($args[0], (int) self::$file->id, $args[1] ?? FileToken::PURPOSE_BUILDER), $case);
			}

			// A finished job
			model\DocumentAgentJob::finish((int) $job->id, ['ok' => true]);
			$this->assertSame(403, $this->builderScriptRefused($this->builderToken((int) self::$file->id, (int) self::$owner->id, (int) $job->id), (int) self::$file->id));

			// A token of another file
			$this->assertNull(Module::authenticateDocumentServer(FileToken::PURPOSE_BUILDER, self::$file->id, $this->builderToken((int) $other->id, (int) self::$owner->id, (int) $job->id)));
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			go()->getDbConnection()->delete('documentserver_agent_job', ['fileId' => [self::$file->id, $other->id]])->execute();
			$other->delete(true);
			go()->setAuthState($state);
		}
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
			// A job of the stranger, which AgentService would never make
			$job = $this->builderJob((int) self::$file->id, (int) $stranger->id);
			$this->assertSame(403, $this->builderScriptRefused($this->builderToken((int) self::$file->id, (int) $stranger->id, (int) $job->id), (int) self::$file->id));

			// Nor is a job of another user served
			$this->assertSame(403, $this->builderScriptRefused($this->builderToken((int) self::$file->id, (int) self::$owner->id, (int) $job->id), (int) self::$file->id));
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			go()->getDbConnection()->delete('documentserver_agent_job', ['fileId' => self::$file->id])->execute();
			User::delete(['id' => $stranger->id]);
			go()->setAuthState($state);
		}
	}
}
