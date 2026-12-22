<?php
namespace go\modules\community\documentserver\service;

use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\core\fs\File;
use go\core\model\User;
use go\modules\community\documentserver\controller\DocumentServer;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tells what the document server would get
 */
class FakeDocumentService extends DocumentService
{
	/** @var array[] */
	public array $requests = [];

	function GetConvertedUri($document_uri, $from_extension, $to_extension, $document_revision_id, $is_async, &$converted_document_uri, array $options = [])
	{
		$this->requests[] = ['from' => $from_extension, 'to' => $to_extension, 'key' => $document_revision_id] + $options;
		$converted_document_uri = 'https://docs.example.com/preview.png';
		return 100;
	}
}

/**
 * Downloads nothing
 */
class FakeDocumentPreview extends DocumentPreview
{
	protected function download(string $url, File $output): void
	{
		$output->putContents('image of ' . $url . uniqid());
	}
}

/**
 * The image of the first page of a document
 */
class DocumentPreviewTest extends TestCase
{
	use DocumentServerFixtureTrait;

	private static ?Blob $blob = null;
	private static ?\go\core\auth\State $state = null;

	public static function setUpBeforeClass(): void
	{
		self::$state = go()->getAuthState();
		self::setUpDocumentServer();
		self::actAs(self::$owner->id);
		self::$blob = FilesService::get()->blob(self::$file->id);
	}

	public static function tearDownAfterClass(): void
	{
		self::$blob = null;
		self::tearDownDocumentServer();
		go()->setAuthState(self::$state);
	}

	protected function setUp(): void
	{
		self::actAs(self::$owner->id);
	}

	public function testTheImageIsMadeOnceForAUser(): void
	{
		$service = new FakeDocumentService();
		$preview = new FakeDocumentPreview($service);
		$image = $preview->create(self::$blob, 'My letter.DOCX');

		$this->assertSame('image/png', $image->type);
		$this->assertSame('My letter.png', $image->name);
		$this->assertNotNull(Blob::findReadable($image->id), 'The user must be able to download the image');
		$this->assertSame('docx', $service->requests[0]['from']);
		$this->assertSame('png', $service->requests[0]['to']);
		$this->assertTrue($service->requests[0]['thumbnail']['first']);
		$this->assertLessThanOrEqual(20, strlen($service->requests[0]['key']));

		$this->assertSame($image->id, $preview->create(self::$blob, 'My letter.DOCX')->id);
		$this->assertCount(1, $service->requests);

		// another user gets an image of their own, as they can't read that of the owner
		self::actAs(User::ID_SUPER_ADMIN);
		$this->assertNotSame($image->id, $preview->create(self::$blob, 'My letter.DOCX')->id);
		$this->assertCount(2, $service->requests);
	}

	public static function refused(): array
	{
		return [
			'a file the editor cannot open' => ['photo.jpg', null],
			'no extension' => ['letter', null],
			'a blob that is not there' => ['letter.docx', str_repeat('0', 40)],
			'no blob ID' => ['letter.docx', ''],
		];
	}

	#[DataProvider('refused')]
	public function testNoPreview(string $name, ?string $blobId): void
	{
		$this->expectException(NotFound::class);
		$this->controller()->preview(['blobId' => $blobId ?? self::$blob->id, 'name' => $name]);
	}

	public function testOnlyWhoMayReadTheBlob(): void
	{
		$this->assertNotNull(Blob::findReadable(self::$blob->id));
		// the super admin's blob, which the owner has no access to
		self::actAs(User::ID_SUPER_ADMIN);
		$secret = Blob::fromString(uniqid('secret '));
		$secret->name = 'secret.docx';
		$secret->type = 'application/octet-stream';
		$this->assertTrue($secret->save(), $secret->getValidationErrorsAsString());
		try {
			self::actAs(self::$owner->id);
			$this->expectException(NotFound::class);
			$this->controller()->preview(['blobId' => $secret->id, 'name' => 'secret.docx']);
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
			Blob::delete(['id' => $secret->id]);
		}
	}

	private function controller(): DocumentServer
	{
		// the constructor needs the rights of the module
		return (new \ReflectionClass(DocumentServer::class))->newInstanceWithoutConstructor();
	}
}
