<?php
namespace go\modules\business\mcp;

use go\core\fs\Blob;
use go\core\http\Request;
use go\modules\business\mcp\model\McpKey;
use go\modules\business\mcp\model\UploadToken;
use go\modules\business\mcp\tool\CreateBlob;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/McpFixtureTrait.php';

/**
 * A file can be uploaded once, within a few minutes, with the URL of create_upload_url, and only for a key that may
 * change something
 */
class UploadTest extends TestCase
{
	use McpFixtureTrait;

	private $authState;
	private static McpKey $writeKey;
	private static McpKey $readKey;
	private array $blobIds = [];

	public static function setUpBeforeClass(): void
	{
		self::setUpMcp();
		try {
			self::$writeKey = self::createMcpKey(['Note' => true]);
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
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
		if (!empty($this->blobIds)) {
			Blob::delete(['id' => $this->blobIds]);
		}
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

	private function upload(string $token, string $content, ?Endpoint $endpoint = null, array $headers = []): array
	{
		$input = fopen('php://memory', 'r+');
		fwrite($input, $content);
		rewind($input);
		$result = ($endpoint ?? $this->endpoint())->upload('POST', $token, $headers, $input);
		fclose($input);
		if (isset($result['body']['blobId'])) {
			$this->blobIds[] = $result['body']['blobId'];
		}
		return $result;
	}

	public function testUploadOnce(): void
	{
		$token = UploadToken::create(self::$writeKey, 'invoice.pdf', 'application/pdf')['token'];
		$content = uniqid('%PDF-test ');

		$result = $this->upload($token, $content);
		$this->assertSame(201, $result['status'], json_encode($result));
		$blob = Blob::findById($result['body']['blobId']);
		$this->assertSame('invoice.pdf', $blob->name);
		$this->assertSame('application/pdf', $blob->type);
		$this->assertSame($content, $blob->getFile()->getContents());

		$this->assertSame(401, $this->upload($token, $content)['status'], 'A token works once');
	}

	public function testExpiredToken(): void
	{
		$token = UploadToken::create(self::$writeKey, 'a.txt', 'text/plain')['token'];
		go()->getDbConnection()->update('mcp_upload_token', ['expiresAt' => '2000-01-01 00:00:00'], ['tokenHash' => hash('sha256', $token)])->execute();

		$this->assertSame(401, $this->upload($token, 'x')['status']);
	}

	public static function invalidTokens(): array
	{
		return [[''], ['abc'], [str_repeat('a', 64)], ['../../etc/passwd']];
	}

	#[DataProvider('invalidTokens')]
	public function testInvalidToken(string $token): void
	{
		$this->assertSame(401, $this->upload($token, 'x')['status']);
	}

	/**
	 * The key may have lost its write access since the token was made
	 */
	public function testKeyThatMayNotWrite(): void
	{
		$token = UploadToken::create(self::$readKey, 'a.txt', 'text/plain')['token'];
		$this->assertSame(401, $this->upload($token, 'x')['status']);
	}

	public function testGuardsOfTheEndpoint(): void
	{
		$token = fn() => UploadToken::create(self::$writeKey, 'a.txt', 'text/plain')['token'];

		$this->assertSame(403, $this->upload($token(), 'x', $this->endpoint(false))['status'], 'Not licensed');
		$this->assertSame(403, $this->upload($token(), 'x', $this->endpoint(true, false))['status'], 'No access to the module');
		$this->assertSame(403, $this->upload($token(), 'x', null, ['origin' => 'https://evil.example.com'])['status'], 'Other web pages');

		$input = fopen('php://memory', 'r');
		$this->assertSame(405, $this->endpoint()->upload('GET', $token(), [], $input)['status']);
		fclose($input);
	}

	public function testTooLarge(): void
	{
		$token = UploadToken::create(self::$writeKey, 'big.bin', 'application/octet-stream')['token'];
		$this->assertSame(413, $this->upload($token, str_repeat('x', CreateBlob::MAX_SIZE + 1))['status']);
	}

	public function testEmptyBody(): void
	{
		$token = UploadToken::create(self::$writeKey, 'a.txt', 'text/plain')['token'];
		$this->assertSame(400, $this->upload($token, '')['status'], 'Also what PHP leaves of a body over post_max_size');
	}

	public function testTooLargeByContentLength(): void
	{
		$token = UploadToken::create(self::$writeKey, 'a.txt', 'text/plain')['token'];
		$this->assertSame(413, $this->upload($token, 'x', null, ['content-length' => (string) (CreateBlob::MAX_SIZE + 1)])['status']);
	}

	public function testExpiredKey(): void
	{
		$token = UploadToken::create(self::$writeKey, 'a.txt', 'text/plain')['token'];
		$db = go()->getDbConnection();
		$expiresAt = $db->selectSingleValue('expiresAt')->from('mcp_key')->where('id', '=', self::$writeKey->id)->single();
		$db->update('mcp_key', ['expiresAt' => '2000-01-01 00:00:00'], ['id' => self::$writeKey->id])->execute();
		try {
			$this->assertSame(401, $this->upload($token, 'x')['status']);
		} finally {
			$db->update('mcp_key', ['expiresAt' => $expiresAt], ['id' => self::$writeKey->id])->execute();
		}
	}

	public function testDisabledUser(): void
	{
		$token = UploadToken::create(self::$writeKey, 'a.txt', 'text/plain')['token'];
		$db = go()->getDbConnection();
		$db->update('core_user', ['enabled' => false], ['id' => self::$mcpUser->id])->execute();
		try {
			$this->assertSame(401, $this->upload($token, 'x')['status']);
		} finally {
			$db->update('core_user', ['enabled' => true], ['id' => self::$mcpUser->id])->execute();
		}
	}

	/**
	 * Only keys that may change something get the tool, like create_blob
	 */
	public function testToolIsOnlyForKeysThatMayWrite(): void
	{
		$tools = fn(McpKey $key) => array_column((new Server($key))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'])['body']['result']['tools'], 'name');
		$this->assertContains('create_upload_url', $tools(self::$writeKey));
		$this->assertNotContains('create_upload_url', $tools(self::$readKey));

		$authState = go()->getAuthState();
		go()->setAuthState(new \go\core\auth\TemporaryState(self::$mcpUser->id));
		try {
			$result = (new Server(self::$writeKey))->handle([
				'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call',
				'params' => ['name' => 'create_upload_url', 'arguments' => ['name' => 'invoice.pdf', 'type' => 'application/pdf']]
			])['body']['result'];
		} finally {
			go()->setAuthState($authState);
		}
		$this->assertFalse($result['isError'], json_encode($result));
		$url = $result['structuredContent']['url'];
		$this->assertMatchesRegularExpression('~/api/page\.php/business/mcp/upload/[a-f0-9]{64}$~', $url);
		$this->assertStringContainsString($url, $result['structuredContent']['command']);

		// The URL works
		$this->assertSame(201, $this->upload(basename($url), uniqid('content'))['status']);
	}
}
