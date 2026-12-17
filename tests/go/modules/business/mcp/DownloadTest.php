<?php
namespace go\modules\business\mcp;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\model\User;
use go\modules\business\mcp\model\DownloadToken;
use go\modules\business\mcp\model\McpKey;
use go\modules\business\mcp\tool\CreateBlob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/McpFixtureTrait.php';

/**
 * The original file of a blob can be downloaded once, within a few minutes, with the URL of create_download_url, also
 * with a read-only key
 */
class DownloadTest extends TestCase
{
	use McpFixtureTrait;

	private $authState;
	private static McpKey $readKey;
	private string $blobId;
	private string $content;

	public static function setUpBeforeClass(): void
	{
		self::setUpMcp();
		try {
			self::$readKey = self::createMcpKey(['Note' => false]);
		} catch (\Throwable $e) {
			self::tearDownMcp();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownMcp();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		// Binary, so a conversion to text would show
		$this->content = "%PDF-1.4\n" . random_bytes(2048) . "\0\r\n%%EOF";
		// Uploaded by the user of the key, who may read it from then on
		go()->setAuthState(new TemporaryState(self::$mcpUser->id));
		$this->blobId = CreateBlob::save($this->content, 'artwork.pdf', 'application/pdf')['blobId'];
		go()->setAuthState($this->authState);
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
		Blob::delete(['id' => $this->blobId]);
	}

	private function endpoint(bool $licensed = true, bool $mayUseModule = true): Endpoint
	{
		return new class($licensed, $mayUseModule) extends Endpoint {
			public function __construct(private bool $licensed, private bool $mayUse)
			{
			}

			protected function isLicensed(): bool
			{
				return $this->licensed;
			}

			protected function mayUseModule(int $userId): bool
			{
				return $this->mayUse;
			}
		};
	}

	private function token(): string
	{
		return DownloadToken::create(self::$readKey, $this->blobId, 'Artwork 1.pdf', 'application/pdf')['token'];
	}

	private function download(string $token, ?Endpoint $endpoint = null, array $headers = []): array
	{
		return ($endpoint ?? $this->endpoint())->download('GET', $token, $headers);
	}

	/**
	 * A read-only key may download, like it may read the blob with get_blob
	 */
	public function testDownloadOnceWithReadOnlyKey(): void
	{
		$token = $this->token();

		$result = $this->download($token);
		$this->assertSame(200, $result['status'], json_encode($result['body']));
		$this->assertSame($this->content, $result['blob']->getFile()->getContents());
		$this->assertSame('Artwork 1.pdf', $result['name']);
		$this->assertSame('application/pdf', $result['type']);

		$this->assertSame(401, $this->download($token)['status'], 'A token works once');
	}

	public function testExpiredToken(): void
	{
		$token = $this->token();
		go()->getDbConnection()->update('mcp_download_token', ['expiresAt' => '2000-01-01 00:00:00'], ['tokenHash' => hash('sha256', $token)])->execute();

		$this->assertSame(401, $this->download($token)['status']);
	}

	public static function invalidTokens(): array
	{
		return [[''], ['abc'], [str_repeat('a', 64)], ['../../etc/passwd']];
	}

	#[DataProvider('invalidTokens')]
	public function testInvalidToken(string $token): void
	{
		$this->assertSame(401, $this->download($token)['status']);
	}

	public function testGuardsOfTheEndpoint(): void
	{
		$this->assertSame(403, $this->download($this->token(), $this->endpoint(false))['status'], 'Not licensed');
		$this->assertSame(403, $this->download($this->token(), $this->endpoint(true, false))['status'], 'No access to the module');
		$this->assertSame(403, $this->download($this->token(), null, ['origin' => 'https://evil.example.com'])['status'], 'Other web pages');
		$this->assertSame(405, $this->endpoint()->download('POST', $this->token(), [])['status']);
	}

	public function testExpiredKey(): void
	{
		$token = $this->token();
		$db = go()->getDbConnection();
		$expiresAt = $db->selectSingleValue('expiresAt')->from('mcp_key')->where('id', '=', self::$readKey->id)->single();
		$db->update('mcp_key', ['expiresAt' => '2000-01-01 00:00:00'], ['id' => self::$readKey->id])->execute();
		try {
			$this->assertSame(401, $this->download($token)['status']);
		} finally {
			$db->update('mcp_key', ['expiresAt' => $expiresAt], ['id' => self::$readKey->id])->execute();
		}
	}

	public function testDisabledUser(): void
	{
		$token = $this->token();
		$db = go()->getDbConnection();
		$db->update('core_user', ['enabled' => false], ['id' => self::$mcpUser->id])->execute();
		try {
			$this->assertSame(401, $this->download($token)['status']);
		} finally {
			$db->update('core_user', ['enabled' => true], ['id' => self::$mcpUser->id])->execute();
		}
	}

	private function callTool(array $arguments): array
	{
		go()->setAuthState(new TemporaryState(self::$mcpUser->id));
		return (new Server(self::$readKey))->handle([
			'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
			'params' => ['name' => 'create_download_url', 'arguments' => $arguments]
		])['body']['result'];
	}

	/**
	 * The tool returns the checksum and size of the original, and the URL returns those bytes
	 */
	public function testTool(): void
	{
		$tools = array_column((new Server(self::$readKey))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['body']['result']['tools'], null, 'name');
		$this->assertArrayHasKey('create_download_url', $tools, 'Also for read-only keys');
		$this->assertTrue($tools['create_download_url']['annotations']['readOnlyHint'] ?? false);

		$result = $this->callTool(['blobId' => $this->blobId, 'name' => 'Order 123.pdf']);
		$this->assertFalse($result['isError'], json_encode($result));
		$data = $result['structuredContent'];
		$this->assertSame('Order 123.pdf', $data['name']);
		$this->assertSame('application/pdf', $data['type']);
		$this->assertSame(strlen($this->content), $data['size']);
		$this->assertSame(hash('sha256', $this->content), $data['sha256']);
		$this->assertMatchesRegularExpression('~/api/page\.php/business/mcp/download/[a-f0-9]{64}$~', $data['url']);
		$this->assertStringContainsString($data['url'], $data['command']);

		$download = $this->download(basename($data['url']));
		$this->assertSame(200, $download['status']);
		$this->assertSame($data['sha256'], hash_file('sha256', $download['blob']->path()));
		$this->assertSame('Order 123.pdf', $download['name']);
	}

	public static function invalidArguments(): array
	{
		return [
			'unknown blob' => [['blobId' => str_repeat('0', 40)], 'File not found'],
			'not a blob ID' => [['blobId' => '../../etc/passwd'], 'File not found'],
			'name with path' => [['blobId' => 'BLOB', 'name' => '../x.pdf'], '"name" must be a file name'],
			'blob of another user' => [['blobId' => 'OTHER'], 'File not found'],
		];
	}

	#[DataProvider('invalidArguments')]
	public function testToolValidatesArguments(array $arguments, string $error): void
	{
		if (($arguments['blobId'] ?? null) === 'BLOB') {
			$arguments['blobId'] = $this->blobId;
		}
		$other = null;
		if (($arguments['blobId'] ?? null) === 'OTHER') {
			// Created by the administrator, without a reference the user of the key may read
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			$other = Blob::fromString(uniqid('secret', true));
			$other->name = 'secret.pdf';
			$other->type = 'application/pdf';
			$this->assertTrue($other->save());
			go()->setAuthState($this->authState);
			$arguments['blobId'] = $other->id;
		}
		try {
			$result = $this->callTool($arguments);
		} finally {
			if ($other) {
				go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
				Blob::delete(['id' => $other->id]);
			}
		}
		$this->assertTrue($result['isError']);
		$this->assertStringContainsString($error, $result['structuredContent']['error']);
	}
}
