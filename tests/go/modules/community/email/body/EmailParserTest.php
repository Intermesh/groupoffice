<?php

namespace go\modules\community\email\body;

use go\core\fs\Blob;
use go\core\jmap\exception\InvalidArguments;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Email as EmailController;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * Email/parse shows a message in a blob, like a linked e-mail, to the users who may read the blob
 */
class EmailParserTest extends TestCase
{
	use AccountFixtureTrait;

	private const SOURCE = "From: Alice <alice@example.com>\r\nTo: bob@example.com\r\nSubject: Order\r\n" .
		"Date: Tue, 1 Dec 2026 10:00:00 +0000\r\nMessage-ID: <parsed@example.com>\r\nMIME-Version: 1.0\r\n" .
		"Content-Type: multipart/mixed; boundary=\"m\"\r\n\r\n" .
		"--m\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n<p>Caf=C3=A9</p>\r\n" .
		"--m\r\nContent-Type: application/pdf; name=\"order.pdf\"\r\nContent-Transfer-Encoding: base64\r\n" .
		"Content-Disposition: attachment; filename=\"order.pdf\"\r\n\r\nJVBERi0xLjQK\r\n--m--\r\n";

	private Blob $blob;

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		// the reader uploads it, so the reader may read it and the stranger not
		$this->blob = $this->upload(self::SOURCE . '<!-- ' . uniqid() . ' -->');
	}

	protected function tearDown(): void
	{
		$this->actAs('admin');
		Blob::delete(['id' => $this->blob->id]);
	}

	private function upload(string $source): Blob
	{
		$this->actAs('reader');
		$blob = Blob::fromString($source);
		$blob->name = 'linked.eml';
		$blob->type = 'message/rfc822';
		$this->assertTrue($blob->save());
		return $blob;
	}

	private function parse(array $params): array
	{
		return (new EmailController())->parse($params)->getArrayCopy();
	}

	public function testReaderParsesTheMessage(): void
	{
		$this->actAs('reader');
		$result = $this->parse(['blobIds' => [$this->blob->id], 'fetchHTMLBodyValues' => true]);

		$email = $result['parsed'][$this->blob->id];
		$this->assertSame('Order', $email['subject']);
		$this->assertSame([['name' => 'Alice', 'email' => 'alice@example.com']], $email['from']);
		$this->assertSame([['name' => null, 'email' => 'bob@example.com']], $email['to']);
		$this->assertSame(['parsed@example.com'], $email['messageId']);
		$this->assertSame('2026-12-01 10:00:00', $email['sentAt']->format('Y-m-d H:i:s'));
		$this->assertTrue($email['hasAttachment']);
		$this->assertSame(['1'], array_column($email['htmlBody'], 'partId'));
		$this->assertSame("<p>Caf\u{e9}</p>\n", $email['bodyValues']['1']['value']);
		$this->assertSame('order.pdf', $email['attachments'][0]['name']);
		$this->assertSame('community-email-parsed-' . $this->blob->id . '-2', $email['attachments'][0]['blobId']);
		$this->assertSame([], $result['notFound']);
		$this->assertSame([], $result['notParsable']);
	}

	public function testAttachmentOfAParsedMessage(): void
	{
		$this->actAs('reader');
		$part = Blob::findById('community-email-parsed-' . $this->blob->id . '-2');
		$this->assertInstanceOf(Blob::class, $part);
		try {
			$this->assertSame("%PDF-1.4\n", $part->getFile()->getContents());
			$this->assertSame('order.pdf', $part->name);
			$this->assertSame('application/pdf', $part->type);
		} finally {
			$this->actAs('admin');
			Blob::delete(['id' => $part->id]);
		}
	}

	/**
	 * Someone who may not read the blob doesn't learn whether it exists, and gets none of its parts
	 */
	public function testStrangerGetsNothing(): void
	{
		$this->actAs('stranger');
		$result = $this->parse(['blobIds' => [$this->blob->id]]);
		$this->assertSame([$this->blob->id], $result['notFound']);
		$this->assertEquals(new \stdClass(), $result['parsed']);

		$this->assertNull(Blob::findById('community-email-parsed-' . $this->blob->id . '-2'));
	}

	/**
	 * A part route only takes a stored blob, not another route
	 */
	public function testPartOfARouteIsRefused(): void
	{
		$this->actAs('reader');
		$this->assertNull(Blob::findById('community-email-parsed-community-email-message-1-1'));
	}

	public function testMessageThatCanNotBeParsed(): void
	{
		$blob = $this->upload("Content-Type: multipart/mixed\r\n\r\nNo boundary " . uniqid());
		try {
			$result = $this->parse(['blobIds' => [$blob->id]]);
			$this->assertSame([$blob->id], $result['notParsable']);
		} finally {
			$this->actAs('admin');
			Blob::delete(['id' => $blob->id]);
		}
	}

	public static function invalidArguments(): array
	{
		return [
			'no list' => [['blobIds' => 'x']],
			'too many' => [['blobIds' => array_fill(0, EmailParser::MAX_BLOBS + 1, 'x')]],
			'unknown property' => [['blobIds' => [], 'properties' => ['subject', 'password']]],
			'unknown body property' => [['blobIds' => [], 'bodyProperties' => ['partId', 'secret']]],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidArguments')]
	public function testInvalidArguments(array $params): void
	{
		$this->actAs('reader');
		$this->expectException(InvalidArguments::class);
		$this->parse($params);
	}
}
