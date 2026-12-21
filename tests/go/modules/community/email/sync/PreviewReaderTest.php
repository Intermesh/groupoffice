<?php

namespace go\modules\community\email\sync;

use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\imap\SinglePart;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\ImapReplayTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../fixtures/ImapReplayTrait.php';

/**
 * The preview of a message: the start of its text, read from the first bytes of a part
 */
class PreviewReaderTest extends TestCase
{
	use AccountFixtureTrait;
	use ImapReplayTrait;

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
	}

	protected function tearDown(): void
	{
		$this->stopServer();
		$this->tearDownAccount();
	}

	private static function part(string $subtype, string $encoding = '7bit', string $charset = 'utf-8'): SinglePart
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), 1);
		return new SinglePart($message, '1', ['text', $subtype, ['charset', $charset], null, null, $encoding, '100', '3']);
	}

	public static function parts(): array
	{
		$long = str_repeat('word ', 100);
		return [
			'plain, on one line' => ["Hello Anne,\r\n\r\n  the  invoice\tis attached.", self::part('plain'), 'Hello Anne, the invoice is attached.'],
			'at most 256 characters' => [$long, self::part('plain'), mb_substr(trim($long), 0, 256)],
			// 18 characters: 4 groups of 4 are 12 bytes, the rest is left out
			'base64, cut off' => [substr(base64_encode('Héllo wörld, this goes on'), 0, 18), self::part('plain', 'base64'), 'Héllo wörl'],
			'base64, cut off in a character' => [base64_encode("Caf\xC3"), self::part('plain', 'base64'), 'Caf'],
			'quoted-printable, cut off in an escape' => ["Caf=C3=A9 au lait =\r\nis ready =C3", self::part('plain', 'quoted-printable'), 'Café au lait is ready'],
			'without autolink tags' => ["[link:bG9jYWxob3N0LDIsQ29udGFjdCwxNw==]\r\nSee you", self::part('plain'), 'See you'],
			'charset' => ["Gr\xFC\xDFe", self::part('plain', '8bit', 'iso-8859-1'), 'Grüße'],
			'html without head, style and script' => [
				'<html><head><title>News</title><style>p { color: red }</style></head><body><script>x()</script><p>Dear <b>Bob</b>,</p><p>Welcome</p>',
				self::part('html'), 'Dear Bob, Welcome'],
			'html cut off in a tag' => ['<p>Short text</p><a href="https://exam', self::part('html'), 'Short text'],
			'html cut off in a style' => ['<style>p { color: red; ', self::part('html'), ''],
		];
	}

	#[DataProvider('parts')]
	public function testPreview(string $raw, SinglePart $part, string $preview): void
	{
		$this->assertSame($preview, PreviewReader::preview($raw, $part));
	}

	private static function message(int $uid, array $structure): Message
	{
		$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
		$message->setBodyStructure($structure);
		return $message;
	}

	/**
	 * One FETCH per part number and size. A message without text, like an encrypted one, has an empty preview, and one
	 * the server didn't return none, so it's tried again.
	 */
	public function testReadsThePartsOfManyMessagesAtOnce(): void
	{
		$plain = ['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1'];
		$html = ['TEXT', 'HTML', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1'];
		$messages = [
			self::message(5, $plain),
			// text and HTML: the text is part 1
			self::message(6, [$plain, $html, 'ALTERNATIVE']),
			// HTML only
			self::message(7, $html),
			// S/MIME encrypted
			self::message(8, ['APPLICATION', 'PKCS7-MIME', ['SMIME-TYPE', 'enveloped-data', 'NAME', 'smime.p7m'], null, null, 'BASE64', '1000']),
			self::message(9, $plain),
		];

		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			// UID 9 was expunged in the meantime
			$this->command('UID FETCH 5,6,9 (BODY.PEEK[1]<0.2048>)',
				"* 1 FETCH (UID 5 BODY[1]<0> {5}\r\nFirst)\r\n* 2 FETCH (UID 6 BODY[1]<0> \"Second\")\r\n"),
			$this->command('UID FETCH 7 (BODY.PEEK[1]<0.16384>)', "* 3 FETCH (UID 7 BODY[1]<0> {12}\r\n<p>Third</p>)\r\n"),
		));
		$connection = \go\modules\community\email\model\EmailAccount::findById($this->account->id)->connectImap();
		$previews = PreviewReader::read(ImapMailbox::forName($connection, 'INBOX'), $messages);
		$connection->disconnect();
		$this->assertReplayComplete();

		ksort($previews);
		$this->assertSame([5 => 'First', 6 => 'Second', 7 => 'Third', 8 => ''], $previews);
	}
}
