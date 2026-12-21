<?php

namespace go\modules\community\email\write;

use go\core\auth\TemporaryState;
use go\core\fs\Blob;
use go\core\mail\MimeDecode;
use go\core\model\User;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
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

	const ACCOUNT_ID = 7;

	private function build(array $email): string
	{
		$blob = DraftBuilder::build($email, self::ACCOUNT_ID);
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
	 * An attachment must be a blob the user may read, like one they uploaded: knowing the ID of another user's upload
	 * isn't enough
	 */
	public function testOnlyReadableAttachments(): void
	{
		$authState = go()->getAuthState();
		$users = [];
		try {
			foreach (['owner', 'other'] as $name) {
				$user = new User();
				$user->username = uniqid('draft' . $name);
				$user->displayName = $user->username;
				$user->email = $user->username . '@example.com';
				$user->setPassword('Pa55word!!xyz');
				$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
				$users[$name] = $user;
			}

			go()->setAuthState(new TemporaryState($users['owner']->id));
			$attachment = Blob::fromString("%PDF-1.4 " . uniqid());
			$attachment->name = 'owner.pdf';
			$attachment->type = 'application/pdf';
			$this->assertTrue($attachment->save());
			$this->blobIds[] = $attachment->id;

			$email = [
				'from' => [['email' => 'alice@example.com']],
				'textBody' => [['partId' => 't', 'type' => 'text/plain']],
				'bodyValues' => ['t' => ['value' => 'Hello']],
				'attachments' => [['blobId' => $attachment->id]],
			];
			// the owner uploaded it
			$this->assertStringContainsString('owner.pdf', $this->build($email));

			go()->setAuthState(new TemporaryState($users['other']->id));
			$this->expectException(InvalidPatch::class);
			$this->build($email);
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			if ($users) {
				User::delete(['id' => array_map(fn(User $u) => $u->id, $users)]);
			}
			go()->setAuthState($authState);
		}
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
	 * The priority and a read notification to the sender
	 */
	public function testPriorityAndReadNotification(): void
	{
		$email = [
			'from' => [['name' => 'Alice', 'email' => 'alice@example.com']],
			'textBody' => [['partId' => 't']],
			'bodyValues' => ['t' => ['value' => 'Hello']],
		];
		$header = self::header($this->build($email + [
			DraftBuilder::PRIORITY => '1',
			DraftBuilder::READ_NOTIFICATION => [['name' => 'Alice', 'email' => 'Alice@example.com']],
		]));
		$this->assertMatchesRegularExpression('/^X-Priority: 1\b/m', $header);
		$this->assertMatchesRegularExpression('/^Disposition-Notification-To: <?Alice@example\.com>?\r?$/m', $header);

		// normal is without the header
		$header = self::header($this->build($email + [DraftBuilder::PRIORITY => '3']));
		$this->assertStringNotContainsString('X-Priority', $header);
		$this->assertStringNotContainsString('Disposition-Notification-To', $header);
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

	/**
	 * The items a draft links to are tags in both parts of the body, which link the message when it's sent. The tags
	 * of the draft follow the links: one that was removed is removed, and without autoLinks the tags stay.
	 */
	public function testAutoLinks(): void
	{
		$book = new AddressBook();
		$book->name = uniqid('emlinks');
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
		try {
			$contact = new Contact();
			$contact->addressBookId = $book->id;
			$contact->firstName = 'Linked';
			$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
			$tag = AutoLinkTags::create(self::ACCOUNT_ID, 'Contact', $contact->id);
			$draft = [
				'from' => [['email' => 'alice@example.com']],
				'htmlBody' => [['partId' => 'h', 'type' => 'text/html']],
				'bodyValues' => ['h' => ['value' => '<p>Hello</p>']],
				'autoLinks' => [['entity' => 'Contact', 'entityId' => (string) $contact->id], ['entity' => 'NoSuchEntity', 'entityId' => '1']],
			];

			$parts = (new MimeDecode($this->build($draft)))->decodeToArray()->parts;
			$this->assertSame(1, substr_count($parts[0]->body, $tag), 'the text part');
			$this->assertSame(1, substr_count($parts[1]->body, $tag), 'the HTML part');
			$this->assertSame([['entity' => 'Contact', 'entityId' => (int) $contact->id]], AutoLinkTags::find($parts[1]->body, true, self::ACCOUNT_ID));

			// the saved draft again, with its tag
			$draft['bodyValues']['h']['value'] = $parts[1]->body;
			$parts = (new MimeDecode($this->build($draft)))->decodeToArray()->parts;
			$this->assertSame(1, substr_count($parts[1]->body, $tag), 'not twice');

			unset($draft['autoLinks']);
			$parts = (new MimeDecode($this->build($draft)))->decodeToArray()->parts;
			$this->assertSame(1, substr_count($parts[1]->body, $tag), 'without autoLinks the tags stay');

			$draft['autoLinks'] = [];
			$parts = (new MimeDecode($this->build($draft)))->decodeToArray()->parts;
			$this->assertStringNotContainsString('[link:', $parts[0]->body);
			$this->assertStringNotContainsString('[link:', $parts[1]->body);
		} finally {
			AddressBook::delete(['id' => $book->id]);
		}
	}

	/**
	 * The client gives the links, so an item the user may not read gets no tag: sending would link the message to it
	 */
	public function testNoAutoLinkToAnItemTheUserMayNotRead(): void
	{
		$authState = go()->getAuthState();
		$book = new AddressBook();
		$book->name = uniqid('emlinks');
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
		$user = new User();
		$name = uniqid('emlinker');
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		try {
			$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
			$contact = new Contact();
			$contact->addressBookId = $book->id;
			$contact->firstName = 'Hidden';
			$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());

			go()->setAuthState(new TemporaryState($user->id));
			$mime = $this->build([
				'from' => [['email' => 'alice@example.com']],
				'textBody' => [['partId' => 't']],
				'bodyValues' => ['t' => ['value' => 'Hello']],
				'autoLinks' => [['entity' => 'Contact', 'entityId' => (string) $contact->id]],
			]);
			$this->assertStringNotContainsString('[link:', $mime);
		} finally {
			go()->setAuthState($authState);
			AddressBook::delete(['id' => $book->id]);
			if ($user->id) {
				User::delete(['id' => $user->id]);
			}
		}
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
			'unknown priority' => [$from + [DraftBuilder::PRIORITY => '2'], DraftBuilder::PRIORITY],
			'priority as a number' => [$from + [DraftBuilder::PRIORITY => 1], DraftBuilder::PRIORITY],
			'read notification to someone else' => [$from + [DraftBuilder::READ_NOTIFICATION => [['email' => 'mallory@example.com']]], DraftBuilder::READ_NOTIFICATION],
			'two read notifications' => [$from + [DraftBuilder::READ_NOTIFICATION => [['email' => 'alice@example.com'], ['email' => 'alice@example.com']]], DraftBuilder::READ_NOTIFICATION],
			'autoLinks not a list' => [$from + ['autoLinks' => ['entity' => 'Contact', 'entityId' => '1']], 'autoLinks'],
			'autoLink without entity' => [$from + ['autoLinks' => [['entityId' => '1']]], 'autoLinks'],
			'autoLink with an object as ID' => [$from + ['autoLinks' => [['entity' => 'Contact', 'entityId' => ['1']]]], 'autoLinks'],
			'too many autoLinks' => [$from + ['autoLinks' => array_fill(0, DraftBuilder::MAX_AUTO_LINKS + 1, ['entity' => 'Contact', 'entityId' => '1'])], 'autoLinks'],
		];
	}

	#[DataProvider('invalidEmails')]
	public function testInvalidEmail(array $email, string $property): void
	{
		try {
			DraftBuilder::build($email, self::ACCOUNT_ID);
			$this->fail('The message was built');
		} catch (InvalidPatch $e) {
			$this->assertSame([$property], $e->properties);
		}
	}
}
