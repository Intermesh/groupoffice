<?php

namespace go\modules\community\email\body;

use go\base\mail\imap\ReplayServer;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\jmap\exception\InvalidArguments;
use go\core\mail\Address;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\email\Module;
use go\modules\community\email\sync\EmailIndex;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\email\write\AutoLinkTags;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';

/**
 * The body of a message from the IMAP server: Email/get with the body properties and the downloads of its parts
 *
 * Downloads can be called by every user with any arguments, so they must check the permission on the account before
 * they connect. The account of the fixture points to a closed port: a download that connects for a stranger fails.
 */
class EmailBodyReaderTest extends TestCase
{
	use AccountFixtureTrait;

	const GREETING = "* OK IMAP test server ready\r\n";

	const STRUCTURE = '(("text" "plain" ("charset" "iso-8859-1") NIL NIL "quoted-printable" 18 1 NIL NIL NIL NIL)' .
		'("text" "html" ("charset" "utf-8") NIL NIL "7bit" 47 1 NIL NIL NIL NIL) "alternative" ("boundary" "a") NIL NIL NIL)' .
		'("application" "pdf" ("name" "order.pdf") NIL NIL "base64" 12 NIL ("attachment" ("filename" "order.pdf")) NIL NIL) "mixed" ("boundary" "m") NIL NIL NIL';

	const HTML = '<p>Caf' . "\u{e9}" . ' <script>alert(1)</script></p>';

	private string $emailId;

	private ?ReplayServer $server = null;

	private int $tag = 1;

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
		$this->setUpAccount();

		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox',
		])->execute();
		$mailboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 5);
		$message->flags = [];
		$message->internaldate = new DateTime('2026-12-01 10:00:00');
		$message->size = 100;
		$message->subject = 'Order';
		$message->from = new Address('alice@example.com');
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
		$this->emailId = (string) (new EmailIndex((int) $this->account->id, (int) $this->account->getAclId()))->addMessage($mailboxId, $message);
	}

	protected function tearDown(): void
	{
		$this->server?->stop();
		$this->tearDownAccount();
	}

	private function command(string $command, string $untagged = '', string $status = 'OK Completed'): array
	{
		$tag = 'A' . ++$this->tag;
		return [['C', "$tag $command\r\n"], ['S', "$untagged$tag $status\r\n"]];
	}

	/**
	 * Let the account connect to a server that plays the transcript after the login
	 */
	/**
	 * @param \Closure(): array $commands The commands after the body structure, see {@see command()}
	 */
	private function serve(\Closure $commands): void
	{
		$this->tag = 1;
		$this->server = ReplayServer::forTranscript(array_merge(
			[['S', self::GREETING], ['C', "A1 LOGIN \"owner\" \"imap-secret\"\r\n"], ['S', "A1 OK [CAPABILITY IMAP4rev1] Logged in\r\n"]],
			$this->command('SELECT "INBOX"', "* 1 EXISTS\r\n* OK [UIDVALIDITY 1] Ok\r\n", 'OK [READ-WRITE] Select completed'),
			$this->command('UID FETCH 5 (BODYSTRUCTURE)', "* 1 FETCH (UID 5 BODYSTRUCTURE (" . self::STRUCTURE . "))\r\n"),
			$commands(),
			$this->command('LOGOUT', "* BYE Logging out\r\n"),
		));
		go()->getDbConnection()->update('em_accounts', ['port' => $this->server->port], ['id' => $this->account->id])->execute();
	}

	private function assertReplayComplete(): void
	{
		$log = $this->server->finish();
		$this->server = null;
		$this->assertStringContainsString('replay complete', $log, $log);
	}

	private static function literal(string $data): string
	{
		return '{' . strlen($data) . "}\r\n" . $data;
	}

	public function testReaderGetsTheBody(): void
	{
		$this->serve(fn() => $this->command('UID FETCH 5 BODY.PEEK[1.2]', "* 1 FETCH (UID 5 BODY[1.2] " . self::literal(self::HTML) . ")\r\n"));

		$this->actAs('reader');
		$email = (new EmailController())->get([
			'ids' => [$this->emailId],
			'properties' => ['subject', 'htmlBody', 'attachments', 'bodyValues', 'bodyStructure'],
			'fetchHTMLBodyValues' => true,
			'maxBodyValueBytes' => 7,
		])->getArray()['list'][0];
		$this->assertReplayComplete();

		$this->assertSame('Order', $email['subject']);
		$this->assertSame(['1.2'], array_column($email['htmlBody'], 'partId'));
		$this->assertSame('community-email-part-' . $this->emailId . '-2', $email['attachments'][0]['blobId']);
		$this->assertSame('order.pdf', $email['attachments'][0]['name']);
		$this->assertSame('multipart/mixed', $email['bodyStructure']['type']);
		$this->assertCount(2, $email['bodyStructure']['subParts']);

		// the raw HTML, cut in bytes but not inside the "é"
		$this->assertSame(['1.2'], array_keys($email['bodyValues']));
		$this->assertSame('<p>Caf', $email['bodyValues']['1.2']['value']);
		$this->assertTrue($email['bodyValues']['1.2']['isTruncated']);
	}

	public function testBodyValueInTheCharsetOfThePart(): void
	{
		$this->serve(fn() => $this->command('UID FETCH 5 BODY.PEEK[1.1]', "* 1 FETCH (UID 5 BODY[1.1] " . self::literal("Caf=E9 au lait") . ")\r\n"));

		$this->actAs('reader');
		$email = (new EmailController())->get([
			'ids' => [$this->emailId],
			'properties' => ['textBody', 'bodyValues'],
			'fetchTextBodyValues' => true,
			'bodyProperties' => ['partId', 'type'],
		])->getArray()['list'][0];
		$this->assertReplayComplete();

		$this->assertSame([['partId' => '1.1', 'type' => 'text/plain']], $email['textBody']);
		$this->assertSame("Café au lait", $email['bodyValues']['1.1']['value']);
		$this->assertFalse($email['bodyValues']['1.1']['isTruncated']);
	}

	/**
	 * A reopened draft gets the items it links to from the tags in its body: only those the user may read, and not
	 * those of a quoted message
	 */
	public function testAutoLinksOfADraft(): void
	{
		$this->actAs('admin');
		$books = [];
		try {
			$contacts = [];
			foreach (['readable' => [self::$users['reader']->getPersonalGroup()->id => Acl::LEVEL_READ], 'hidden' => []] as $name => $acl) {
				$book = new AddressBook();
				$book->name = uniqid('emlinks');
				$book->setAcl($acl);
				$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
				$books[] = $book->id;
				foreach ($name === 'readable' ? ['readable', 'quoted'] : [$name] as $contactName) {
					$contact = new Contact();
					$contact->addressBookId = $book->id;
					$contact->firstName = $contactName;
					$this->assertTrue($contact->save(), $contact->getValidationErrorsAsString());
					$contacts[$contactName] = (string) $contact->id;
				}
			}
			$tag = fn(string $id) => '<div>' . AutoLinkTags::create((int) $this->account->id, 'Contact', $id) . '</div>';
			$html = '<p>Hi</p><blockquote>' . $tag($contacts['quoted']) . '</blockquote>' .
				$tag($contacts['readable']) . $tag($contacts['hidden']);

			$this->serve(fn() => array_merge(
				$this->command('UID FETCH 5 BODY.PEEK[1.1]', "* 1 FETCH (UID 5 BODY[1.1] " . self::literal("Hi") . ")\r\n"),
				$this->command('UID FETCH 5 BODY.PEEK[1.2]', "* 1 FETCH (UID 5 BODY[1.2] " . self::literal($html) . ")\r\n")
			));
			$this->actAs('reader');
			$email = (new EmailController())->get(['ids' => [$this->emailId], 'properties' => ['subject', 'autoLinks']])->getArray()['list'][0];
			$this->assertReplayComplete();

			$this->assertSame('Order', $email['subject']);
			$this->assertSame([['entity' => 'Contact', 'entityId' => $contacts['readable']]], $email['autoLinks']);
			$this->assertArrayNotHasKey('bodyValues', $email);
		} finally {
			$this->actAs('admin');
			if ($books) {
				AddressBook::delete(['id' => $books]);
			}
		}
	}

	/**
	 * Headers that aren't in the index, in the forms of RFC 8621, read from the server with the body without a second
	 * search for the message
	 */
	public function testHeaderForms(): void
	{
		$header = "From: alice@example.com\r\nX-Priority: 1 (Highest)\r\nDisposition-Notification-To: =?UTF-8?Q?Al=C3=AFce?=\r\n <alice@example.com>\r\n" .
			"Received: from a\r\nReceived: from b\r\n\r\n";
		$this->serve(fn() => $this->command('UID FETCH 5 BODY.PEEK[HEADER]', "* 1 FETCH (UID 5 BODY[HEADER] " . self::literal($header) . ")\r\n"));

		$this->actAs('reader');
		$email = (new EmailController())->get([
			'ids' => [$this->emailId],
			'properties' => ['subject', 'htmlBody', 'header:X-Priority:asText', 'header:disposition-notification-to:asAddresses',
				'header:Received:all', 'header:X-Missing:asText', 'header:Message-ID:asMessageIds'],
		])->getArray()['list'][0];
		$this->assertReplayComplete();

		$this->assertSame('Order', $email['subject']);
		$this->assertSame(['1.2'], array_column($email['htmlBody'], 'partId'));
		$this->assertSame('1 (Highest)', $email['header:X-Priority:asText']);
		$this->assertSame([['name' => 'Alïce', 'email' => 'alice@example.com']], $email['header:disposition-notification-to:asAddresses']);
		$this->assertSame([' from a', ' from b'], $email['header:Received:all']);
		$this->assertNull($email['header:X-Missing:asText']);
		// from the index
		$this->assertArrayHasKey('header:Message-ID:asMessageIds', $email);
	}

	public static function invalidHeaderProperties(): array
	{
		return [
			'unknown form' => ['header:Subject:asDate'],
			'no name' => ['header::asText'],
			'too many parts' => ['header:Subject:asText:all:all'],
			'message IDs of a header not in the index' => ['header:X-Other:asMessageIds'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidHeaderProperties')]
	public function testInvalidHeaderProperty(string $property): void
	{
		$this->actAs('reader');
		$this->expectException(InvalidArguments::class);
		(new EmailController())->get(['ids' => [$this->emailId], 'properties' => [$property]]);
	}

	/**
	 * Bodies come from the IMAP server, so a list of messages doesn't get them, and only when asked for
	 */
	public function testBodiesOnlyOnRequest(): void
	{
		$this->actAs('reader');
		$email = (new EmailController())->get(['ids' => [$this->emailId]])->getArray()['list'][0];
		$this->assertArrayNotHasKey('htmlBody', $email);
		$this->assertSame('community-email-message-' . $this->emailId, $email['blobId']);

		$this->expectException(InvalidArguments::class);
		(new EmailController())->get(['properties' => ['htmlBody']]);
	}

	public function testReaderDownloadsAPart(): void
	{
		$this->serve(fn() => $this->command('UID FETCH 5 BODY.PEEK[2]', "* 1 FETCH (UID 5 BODY[2] " . self::literal(base64_encode("%PDF-1.4") . "\r\n") . ")\r\n"));

		$this->actAs('reader');
		ob_start();
		Module::get()->downloadPart($this->emailId, '2');
		$output = ob_get_clean();
		$this->assertReplayComplete();

		$this->assertSame("%PDF-1.4", $output);
	}

	/**
	 * A part that a browser could run, like HTML, is never shown on the GroupOffice origin
	 */
	public function testHtmlPartIsDownloadedAsAFile(): void
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 5);
		$message->setBodyStructure((new \go\core\imap\Tokenizer(new \go\core\imap\StringReader("* 1 FETCH (UID 5 BODYSTRUCTURE (" . self::STRUCTURE . "))\r\n")))->readResponse()->tokens[2][3]);
		$html = $message->getStructure()->getPart('1.2');
		$pdf = $message->getStructure()->getPart('2');

		$headers = Module::partHeaders($html, true, 'document');
		$this->assertSame('text/plain; charset=utf-8', $headers['Content-Type']);
		$this->assertStringStartsWith('attachment;', $headers['Content-Disposition']);
		$this->assertSame('nosniff', $headers['X-Content-Type-Options']);

		$headers = Module::partHeaders($pdf, true, 'document');
		$this->assertSame('application/pdf', $headers['Content-Type']);
		$this->assertSame('inline; filename="order.pdf"', $headers['Content-Disposition']);
		$this->assertStringStartsWith('attachment;', Module::partHeaders($pdf, false, 'document')['Content-Disposition']);
	}

	public static function strangerDownloads(): array
	{
		return [
			'part' => ['downloadPart', ['{emailId}', '2']],
			'message' => ['downloadMessage', ['{emailId}']],
			'no number' => ['downloadPart', ['1 OR 1', '2']],
			'no section' => ['downloadPart', ['{emailId}', '../1']],
		];
	}

	/**
	 * A user without access to the account gets "not found", without a connection to the server: the account points
	 * to a closed port, so a connection would throw
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('strangerDownloads')]
	public function testStrangerCantDownload(string $method, array $args): void
	{
		$this->actAs('stranger');
		$args = array_map(fn($arg) => str_replace('{emailId}', $this->emailId, $arg), $args);

		ob_start();
		Module::get()->$method(...$args);
		$this->assertSame('Not found', ob_get_clean());
	}

	public function testStrangerGetsNoBody(): void
	{
		$this->actAs('stranger');
		$result = (new EmailController())->get(['ids' => [$this->emailId], 'properties' => ['htmlBody', 'bodyValues'], 'fetchHTMLBodyValues' => true])->getArray();
		$this->assertSame([], $result['list']);
		$this->assertEquals([$this->emailId], $result['notFound']);
	}

	/**
	 * A routed blob ID stores the part as a blob, so it can be forwarded, imported or saved like other blobs
	 */
	public function testBlobOfAPart(): void
	{
		$data = "%PDF-1.4 " . uniqid();
		$this->serve(fn() => $this->command('UID FETCH 5 BODY.PEEK[2]', "* 1 FETCH (UID 5 BODY[2] " . self::literal(base64_encode($data) . "\r\n") . ")\r\n"));

		$this->actAs('reader');
		$blob = Blob::findById('community-email-part-' . $this->emailId . '-2');
		$this->assertReplayComplete();

		$this->assertInstanceOf(Blob::class, $blob);
		$this->assertSame(sha1($data), $blob->id);
		$this->assertSame($data, $blob->getFile()->getContents());
		$this->assertSame('order.pdf', $blob->name);
		$this->assertSame('application/pdf', $blob->type);
		Blob::delete(['id' => $blob->id]);
	}

	public function testBlobOfAMessage(): void
	{
		$header = "Subject: Order " . uniqid() . "\r\n\r\n";
		$this->serve(fn() => $this->command('UID FETCH 5 BODY.PEEK[]', "* 1 FETCH (UID 5 BODY[] " . self::literal($header . "Hello\r\n") . ")\r\n"));

		$this->actAs('reader');
		$blob = Blob::findById('community-email-message-' . $this->emailId);
		$this->assertReplayComplete();

		$this->assertSame($header . "Hello\r\n", $blob->getFile()->getContents());
		$this->assertSame('Order.eml', $blob->name);
		$this->assertSame('message/rfc822', $blob->type);
		Blob::delete(['id' => $blob->id]);
	}

	public static function strangerBlobs(): array
	{
		return [
			'part' => ['community-email-part-{emailId}-2'],
			'message' => ['community-email-message-{emailId}'],
			'no section' => ['community-email-part-{emailId}'],
			'bad section' => ['community-email-part-{emailId}-x'],
		];
	}

	/**
	 * A user without access to the account gets no blob, without a connection to the server
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('strangerBlobs')]
	public function testStrangerGetsNoBlob(string $id): void
	{
		$this->actAs('stranger');
		$this->assertNull(Blob::findById(str_replace('{emailId}', $this->emailId, $id)));
	}
}
