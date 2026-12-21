<?php

namespace go\modules\community\smime;

use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\imap\SourceMessage;
use go\core\mail\Address;
use go\core\mail\Smime;
use go\core\mail\SmimeTestCertificates;
use go\core\util\DateTime;
use go\modules\community\email\controller\EmailSubmission;
use go\modules\community\email\model\Email;
use go\modules\community\email\sync\EmailIndex;
use go\modules\community\email\write\OutgoingMessage;
use go\modules\community\smime\model\SmimePublicCertificate;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SmimeFixtureTrait.php';

/**
 * Messages are signed and encrypted when the submission asks for it, with the certificate of the account
 */
class SignerTest extends TestCase
{
	use SmimeFixtureTrait;

	const SOURCE = "From: Owner <owner@example.com>\r\nTo: Bob <bob@example.com>\r\nCc: carol@example.com\r\n"
		. "Bcc: hidden@example.com\r\nSubject: Secret\r\nMessage-ID: <secret@example.com>\r\n"
		. "Content-Type: text/plain; charset=utf-8\r\n\r\nThe secret\r\n";

	private static string $authorityFile;

	private bool $draftRead = false;

	public static function setUpBeforeClass(): void
	{
		self::setUpSmime();
		self::$authorityFile = SmimeTestCertificates::authorityFile();
	}

	public static function tearDownAfterClass(): void
	{
		unlink(self::$authorityFile);
		self::tearDownSmime();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
		$this->addOwnerCertificate();
		$this->draftRead = false;
	}

	protected function tearDown(): void
	{
		Passwords::forget((int) $this->account->id);
		$this->actAs('admin');
		SmimePublicCertificate::delete(['user_id' => array_map(fn($user) => $user->id, self::$users)]);
		$this->tearDownAccount();
	}

	private function outgoing(mixed $smime): OutgoingMessage
	{
		return new OutgoingMessage($this->account, $this->identity, new Email(), function () {
			$this->draftRead = true;
			return self::SOURCE;
		}, ['smime' => $smime]);
	}

	private function unlock(): void
	{
		Passwords::set((int) $this->account->id, SmimeTestCertificates::PASSWORD);
	}

	public function testSign(): void
	{
		$this->actAs('user');
		$this->unlock();
		$message = $this->outgoing(['sign' => true, 'encrypt' => false]);
		Signer::onBeforeSend($message);
		$this->assertNull($message->getError());
		$this->assertSame([], $message->getUnknownProperties());
		$this->assertTrue($message->isChanged());

		$signed = $message->getSource();
		$this->assertStringStartsWith("From: Owner <owner@example.com>\r\nTo: Bob <bob@example.com>\r\n", $signed);
		$signature = Smime::verify($signed, [self::$authorityFile]);
		$this->assertTrue($signature->valid, $signature->error);
		$this->assertSame(['owner@example.com'], $signature->getEmailAddresses());
	}

	/**
	 * Encrypted for every recipient, also Bcc, and for the sender, so the sent copy can be read
	 */
	public function testEncrypt(): void
	{
		$this->actAs('user');
		$this->unlock();
		$message = $this->outgoing(['sign' => true, 'encrypt' => true]);
		Signer::onBeforeSend($message);
		$this->assertSame(Signer::CERTIFICATE_MISSING, $message->getError()?->type);
		$this->assertStringContainsString('bob@example.com, carol@example.com, hidden@example.com', $message->getError()->description);

		foreach (['bob', 'carol', 'hidden'] as $name) {
			SmimePublicCertificate::store($name . '@example.com', SmimeTestCertificates::for($name . '@example.com')['cert']);
		}
		$message = $this->outgoing(['sign' => true, 'encrypt' => true]);
		Signer::onBeforeSend($message);
		$this->assertNull($message->getError());
		$encrypted = $message->getSource();
		$this->assertStringNotContainsString('The secret', $encrypted);

		foreach (['bob', 'hidden', 'owner'] as $name) {
			$keys = SmimeTestCertificates::for($name . '@example.com');
			$decrypted = Smime::decrypt($encrypted, $keys['cert'], $keys['pkey']);
			$this->assertTrue(Smime::verify($decrypted, [self::$authorityFile])->valid, $name);
		}
	}

	public function testRefusals(): void
	{
		$this->actAs('user');
		// locked: nothing is read from the mail server
		$message = $this->outgoing(['sign' => true]);
		Signer::onBeforeSend($message);
		$this->assertSame(SmimeReader::PASSWORD_REQUIRED, $message->getError()?->type);
		$this->assertFalse($this->draftRead);

		// a password that is no longer right is forgotten
		Passwords::set((int) $this->account->id, 'Guess-1234');
		$message = $this->outgoing(['sign' => true]);
		Signer::onBeforeSend($message);
		$this->assertSame(SmimeReader::PASSWORD_REQUIRED, $message->getError()?->type);
		$this->assertNull(Passwords::get((int) $this->account->id));

		foreach (['yes', ['sign' => 'yes'], ['sign' => true, 'compress' => true]] as $invalid) {
			$message = $this->outgoing($invalid);
			Signer::onBeforeSend($message);
			$this->assertSame('invalidProperties', $message->getError()?->type, json_encode($invalid));
		}

		// nothing asked
		$message = $this->outgoing(['sign' => false, 'encrypt' => false]);
		Signer::onBeforeSend($message);
		$this->assertNull($message->getError());
		$this->assertFalse($message->isChanged());
	}

	/**
	 * The module handles "smime" of EmailSubmission/set, before anything connects: the account's port is closed
	 */
	public function testSubmission(): void
	{
		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'Drafts', 'imapName' => 'Drafts', 'role' => 'drafts',
		])->execute();
		$mailboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();
		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		$message = new Message(ImapMailbox::forName(new Connection(), 'Drafts'), 5);
		$message->flags = ['\Draft', '\Seen'];
		$message->internaldate = new DateTime('2026-12-01 10:00:00');
		$message->subject = 'Secret';
		$message->from = new Address('owner@example.com', 'Owner');
		$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '9', '1']);
		$draftId = (string) $index->addMessage($mailboxId, $message);
		$index->flush();

		$this->actAs('user');
		$result = (new EmailSubmission())->set(['create' => ['s1' => [
			'identityId' => (string) $this->identity->id,
			'emailId' => $draftId,
			'smime' => ['sign' => true],
		]]])->getArrayCopy();
		$this->assertSame(SmimeReader::PASSWORD_REQUIRED, $result['notCreated']['s1']->type ?? null, var_export($result, true));
	}

	/**
	 * The addresses are read from the draft like the composer wrote them
	 */
	public function testRecipientsOfTheDraft(): void
	{
		$parsed = new SourceMessage(self::SOURCE);
		$this->assertSame(['carol@example.com'], array_map(fn($a) => $a->getEmail(), $parsed->cc));
	}
}
