<?php
namespace go\modules\community\documentserver\agent;

use go\modules\community\files\service\FileInfo;
use go\modules\community\files\service\FilesService;
use go\core\model\User;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * An AI assistant inserts images that its user may read, and only real images of a limited size
 */
class ImagesTest extends TestCase
{
	use DocumentServerFixtureTrait;

	private static ?User $stranger = null;

	/** @var array<string, FileInfo> */
	private static array $images = [];

	public static function setUpBeforeClass(): void
	{
		$state = go()->getAuthState();
		try {
			self::setUpDocumentServer();

			self::actAs(User::ID_SUPER_ADMIN);
			$name = uniqid('dsimgstranger');
			$user = new User();
			$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			self::assertTrue($user->save(), $user->getValidationErrorsAsString());
			self::$stranger = $user;

			self::actAs((int) self::$owner->id);
			$megabytes = fn(int $mb) => str_repeat("\0", $mb * 1024 * 1024);
			$files = [
				'picture.png' => self::png(120, 80),
				'wide.png' => self::png(1000, 500),
				// Only the header counts: a small file of a huge image
				'huge.png' => self::png(10000, 5000),
				'too-big.png' => self::png(10, 10) . $megabytes(4),
				'drawing.png' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
				'notes.png' => 'Just text',
				'part1.png' => self::png(10, 10) . $megabytes(3),
				'part2.png' => self::png(10, 10) . $megabytes(3),
				'part3.png' => self::png(10, 10) . $megabytes(3),
			];
			foreach ($files as $file => $content) {
				self::$images[$file] = FilesService::get()->add(self::$ownerFolder->id, $content, $file);
			}
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($state);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$state = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		if (self::$stranger) {
			User::delete(['id' => self::$stranger->id]);
			self::$stranger = null;
		}
		self::$images = [];
		// Deletes the folder with the images
		self::tearDownDocumentServer();
		go()->setAuthState($state);
	}

	/**
	 * A PNG image of one colour
	 */
	private static function png(int $width, int $height): string
	{
		$chunk = fn(string $type, string $data) => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
		$row = "\0" . str_repeat("\xC8\x1E\x1E", min($width, 200));
		$data = $width * $height <= 40000 ? str_repeat($row, $height) : $row;
		return "\x89PNG\r\n\x1A\n" . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
			. $chunk('IDAT', gzcompress($data)) . $chunk('IEND', '');
	}

	private static function op(string $file, ?int $width = null): array
	{
		return ['type' => 'insertImage', 'after' => 0, 'fileId' => (int) self::$images[$file]->id, 'width' => $width, 'description' => null];
	}

	private function assertRefused(string $expected, array $operations, ?User $user = null): void
	{
		try {
			Images::resolve($operations, (int) ($user ?? self::$owner)->id);
			$this->fail('The image was accepted');
		} catch (AgentError $e) {
			$this->assertStringContainsString($expected, $e->getMessage());
		}
	}

	public function testAddsTheImageAndItsSize(): void
	{
		$comment = ['type' => 'addComment', 'paragraph' => 0, 'find' => null, 'text' => 'Nice'];
		[$natural, $sized, $other] = Images::resolve([self::op('picture.png'), self::op('picture.png', 60), $comment], (int) self::$owner->id);

		$this->assertSame('data:image/png;base64,' . base64_encode(self::png(120, 80)), $natural['src']);
		// 120 x 80 pixels at 96 dpi is 31.75 x 21.17 mm, 36000 EMU each
		$this->assertSame(1143000, $natural['widthEmu']);
		$this->assertSame(762000, $natural['heightEmu']);
		$this->assertSame([60 * 36000, 40 * 36000], [$sized['widthEmu'], $sized['heightEmu']]);
		$this->assertSame($comment, $other);
	}

	public function testNaturalWidthFitsThePage(): void
	{
		// 1000 pixels at 96 dpi is 265 mm
		$op = Images::resolve([self::op('wide.png')], (int) self::$owner->id)[0];
		$this->assertSame([Images::MAX_NATURAL_WIDTH * 36000, Images::MAX_NATURAL_WIDTH / 2 * 36000], [$op['widthEmu'], $op['heightEmu']]);
	}

	public function testUserMustBeAbleToReadTheImage(): void
	{
		$this->assertRefused('wasn\'t found', [self::op('picture.png')], self::$stranger);
		$this->assertRefused('wasn\'t found', [['type' => 'insertImage', 'after' => 0, 'fileId' => 999999999, 'width' => null, 'description' => null]]);
	}

	public static function refusedProvider(): array
	{
		return [
			'SVG' => ['drawing.png', 'isn\'t a PNG, JPEG, GIF or BMP image'],
			'text' => ['notes.png', 'isn\'t a PNG, JPEG, GIF or BMP image'],
			'too many pixels' => ['huge.png', 'million pixels'],
			'too large' => ['too-big.png', 'larger than 4 MB'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('refusedProvider')]
	public function testOnlyImagesOfLimitedSize(string $file, string $error): void
	{
		$this->assertRefused($error, [self::op($file)]);
	}

	public function testTotalSizeOfACall(): void
	{
		$this->assertCount(2, Images::resolve([self::op('part1.png'), self::op('part2.png')], (int) self::$owner->id));
		$this->assertRefused('Operation 2: The images of one call', [self::op('part1.png'), self::op('part2.png'), self::op('part3.png')]);
	}
}
