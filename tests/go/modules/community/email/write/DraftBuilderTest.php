<?php

namespace go\modules\community\email\write;

use go\core\fs\Blob;
use go\core\mail\MimeDecode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The MIME source of a message from the properties of Email/set create
 */
class DraftBuilderTest extends TestCase
{
	/**
	 * @var string[] IDs of the blobs a test made
	 */
	private array $blobIds = [];

	protected function tearDown(): void
	{
		if ($this->blobIds) {
			Blob::delete(['id' => $this->blobIds]);
		}
	}

	private function build(array $email): string
	{
		$blob = DraftBuilder::build($email);
		$this->blobIds[] = $blob->id;
		return $blob->getFile()->getContents();
	}

	private static function header(string $mime): string
	{
		return substr($mime, 0, strpos($mime, "\r\n\r\n"));
	}

	public function testDraft(): void
	{
		$attachment = Blob::fromString("%PDF-1.4 " . uniqid());
		$attachment->name = 'stored.pdf';
		$attachment->type = 'application/pdf';
		$this->assertTrue($attachment->save());
		$this->blobIds[] = $attachment->id;

		$mime = $this->build([
			'from' => [['name' => 'Alice', 'email' => 'alice@example.com']],
			'to' => [['name' => 'Bob Ünïcode', 'email' => 'bob@example.com']],
			'cc' => [['email' => 'carol@example.com']],
			'bcc' => [['email' => 'dave@example.com']],
			'replyTo' => [['email' => 'reply@example.com']],
			'subject' => 'Re: Plan',
			'sentAt' => '2026-12-17T10:00:00+01:00',
			'messageId' => ['draft-1@example.com'],
			'inReplyTo' => ['plan@example.com'],
			'references' => ['start@example.com', 'plan@example.com'],
			'textBody' => [['partId' => 't', 'type' => 'text/plain']],
			'htmlBody' => [['partId' => 'h', 'type' => 'text/html']],
			'bodyValues' => ['t' => ['value' => 'Hello Bob'], 'h' => ['value' => '<p>Hello <b>Bob</b></p>']],
			'attachments' => [['blobId' => $attachment->id, 'name' => 'plan.pdf', 'type' => 'application/pdf']],
		]);

		$header = self::header($mime);
		$this->assertStringContainsString("From: Alice <alice@example.com>", $header);
		$this->assertStringContainsString("To: =?utf-8?Q?Bob_=C3=9Cn=C3=AFcode?= <bob@example.com>", $header);
		$this->assertStringContainsString("Cc: carol@example.com", $header);
		// a draft keeps its Bcc recipients, sending removes them
		$this->assertStringContainsString("Bcc: dave@example.com", $header);
		$this->assertStringContainsString("Reply-To: reply@example.com", $header);
		$this->assertStringContainsString("Subject: Re: Plan", $header);
		$this->assertStringContainsString("Date: Thu, 17 Dec 2026 10:00:00 +0100", $header);
		$this->assertStringContainsString("Message-ID: <draft-1@example.com>", $header);
		$this->assertStringContainsString("In-Reply-To: <plan@example.com>", $header);
		$this->assertStringContainsString("References: <start@example.com> <plan@example.com>", $header);

		$structure = (new MimeDecode($mime))->decodeToArray();
		$this->assertSame('mixed', $structure->ctype_secondary);
		$alternative = $structure->parts[0];
		$this->assertSame('alternative', $alternative->ctype_secondary);
		$this->assertSame('Hello Bob', trim($alternative->parts[0]->body));
		$this->assertSame('<p>Hello <b>Bob</b></p>', trim($alternative->parts[1]->body));
		$this->assertSame('plan.pdf', $structure->parts[1]->d_parameters['filename']);
		$this->assertSame($attachment->getFile()->getContents(), $structure->parts[1]->body);
	}

	/**
	 * A message with only HTML gets a text part made from it, for spam filters and readers that show only text
	 */
	public function testTextPartFromHtml(): void
	{
		$mime = $this->build([
			'from' => [['email' => 'alice@example.com']],
			'htmlBody' => [['partId' => 'h', 'type' => 'text/html']],
			'bodyValues' => ['h' => ['value' => '<p>Hello <b>Bob</b></p><p>See <a href="https://example.com/plan">the plan</a></p>']],
		]);

		$structure = (new MimeDecode($mime))->decodeToArray();
		$this->assertSame('alternative', $structure->ctype_secondary);
		$this->assertSame('plain', $structure->parts[0]->ctype_secondary);
		$text = $structure->parts[0]->body;
		$this->assertStringContainsString('Hello BOB', $text);
		$this->assertStringContainsString('https://example.com/plan', $text);
		$this->assertStringNotContainsString('<', $text);
		$this->assertSame('html', $structure->parts[1]->ctype_secondary);
	}

	/**
	 * A draft of a forward keeps the message it forwards, to mark it as forwarded when the draft is sent
	 */
	public function testForwardedMessageId(): void
	{
		$mime = $this->build([
			'from' => [['email' => 'alice@example.com']],
			DraftBuilder::FORWARDED_MESSAGE_ID => ['original@example.com'],
			'textBody' => [['partId' => 't']],
			'bodyValues' => ['t' => ['value' => 'See below']],
		]);

		$this->assertStringContainsString("X-Forwarded-Message-Id: <original@example.com>", self::header($mime));
	}

	/**
	 * Line breaks in a subject or name can't add a header, like a Bcc that sends the message to someone else
	 */
	public function testNoHeaderInjection(): void
	{
		$mime = $this->build([
			'from' => [['name' => "Alice\r\nBcc: evil@example.com", 'email' => 'alice@example.com']],
			'subject' => "Hi\r\nBcc: evil@example.com",
			'textBody' => [['partId' => 't']],
			'bodyValues' => ['t' => ['value' => 'Hello']],
		]);

		$this->assertDoesNotMatchRegularExpression('/^Bcc:/mi', self::header($mime));
	}

	public static function invalidEmails(): array
	{
		$from = ['from' => [['email' => 'alice@example.com']]];
		return [
			'no from' => [[], 'from'],
			'two from' => [['from' => [['email' => 'a@example.com'], ['email' => 'b@example.com']]], 'from'],
			'invalid address' => [$from + ['to' => [['email' => 'not an address']]], 'to'],
			'address not in a list' => [$from + ['to' => ['email' => 'bob@example.com']], 'to'],
			'subject not a string' => [$from + ['subject' => ['Hi']], 'subject'],
			'invalid date' => [$from + ['sentAt' => 'yesterday'], 'sentAt'],
			'Message-ID with brackets' => [$from + ['messageId' => ['<a@example.com>']], 'messageId'],
			'two text parts' => [$from + ['textBody' => [['partId' => 'a'], ['partId' => 'b']], 'bodyValues' => ['a' => ['value' => 'x'], 'b' => ['value' => 'y']]], 'textBody'],
			'missing body value' => [$from + ['textBody' => [['partId' => 'a']]], 'textBody'],
			'html as text' => [$from + ['textBody' => [['partId' => 'a', 'type' => 'text/html']], 'bodyValues' => ['a' => ['value' => 'x']]], 'textBody'],
			'unknown blob' => [$from + ['attachments' => [['blobId' => str_repeat('f', 40)]]], 'attachments'],
			'raw header' => [$from + ['header:X-Spam' => 'no'], 'header:X-Spam'],
			'forwarded message in another form' => [$from + ['header:X-Forwarded-Message-Id' => 'a@example.com'], 'header:X-Forwarded-Message-Id'],
			'two forwarded messages' => [$from + [DraftBuilder::FORWARDED_MESSAGE_ID => ['a@example.com', 'b@example.com']], DraftBuilder::FORWARDED_MESSAGE_ID],
			'forwarded message with a header' => [$from + [DraftBuilder::FORWARDED_MESSAGE_ID => ["a@example.com>\r\nBcc: evil@example.com"]], DraftBuilder::FORWARDED_MESSAGE_ID],
			'body structure' => [$from + ['bodyStructure' => []], 'bodyStructure'],
		];
	}

	#[DataProvider('invalidEmails')]
	public function testInvalidEmail(array $email, string $property): void
	{
		try {
			DraftBuilder::build($email);
			$this->fail('The message was built');
		} catch (InvalidPatch $e) {
			$this->assertSame([$property], $e->properties);
		}
	}
}
