<?php

namespace go\core\mail;

use PHPMailer\PHPMailer\Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A login on a server that doesn't offer authentication is a misconfiguration and must give a clear error #38444
 */
class PHPMailerSMTPTest extends TestCase
{
	/** @var resource|null */
	private $process;
	private array $pipes = [];
	private string $logFile;

	protected function tearDown(): void
	{
		if (isset($this->process)) {
			foreach ($this->pipes as $pipe) {
				fclose($pipe);
			}
			proc_terminate($this->process);
			proc_close($this->process);
			$this->process = null;
		}
		if (isset($this->logFile) && file_exists($this->logFile)) {
			unlink($this->logFile);
		}
	}

	/**
	 * Start the fake SMTP server with the given EHLO extensions and return its port
	 */
	private function startServer(array $extensions): int
	{
		$this->logFile = tempnam(sys_get_temp_dir(), 'fakesmtp');
		$this->process = proc_open(
			array_merge([PHP_BINARY, __DIR__ . '/fixtures/fake-smtp-server.php', $this->logFile], $extensions),
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$this->pipes
		);
		$port = (int) fgets($this->pipes[1]);
		$this->assertGreaterThan(0, $port, 'The fake SMTP server did not start');
		return $port;
	}

	/**
	 * Send a message with a login, set up like {@see Mailer} does
	 */
	private function send(int $port): void
	{
		$mail = new PHPMailer();
		$mail->setSMTPInstance(new PHPMailerSMTP());
		$mail->isSMTP();
		$mail->SMTPAutoTLS = false;
		$mail->Host = '127.0.0.1';
		$mail->Port = $port;
		$mail->Timeout = 5;
		$mail->SMTPAuth = true;
		$mail->Username = 'user';
		$mail->Password = 'secret';
		$mail->setFrom('from@example.com');
		$mail->addAddress('to@example.com');
		$mail->Subject = 'Test';
		$mail->Body = 'Test';
		$mail->send();
	}

	public static function noAuthProvider(): array
	{
		return [
			'no AUTH' => [[], "doesn't offer authentication. Turn off authentication"],
			'no AUTH before STARTTLS' => [['STARTTLS'], "on an unencrypted connection. Set the encryption to TLS"],
		];
	}

	#[DataProvider('noAuthProvider')]
	public function testLoginWithoutAuthThrowsClearError(array $extensions, string $expected): void
	{
		$port = $this->startServer($extensions);

		try {
			$this->send($port);
			$this->fail("Sending with a login to a server without AUTH must fail");
		} catch (Exception $e) {
			$this->assertStringContainsString($expected, $e->getMessage());
		}

		$this->assertStringNotContainsString("MAIL FROM", file_get_contents($this->logFile), "Nothing is sent");
	}

	public function testLoginWithAuthSends(): void
	{
		$port = $this->startServer(['AUTH PLAIN']);

		$this->send($port);

		$log = file_get_contents($this->logFile);
		$this->assertStringContainsString("AUTH PLAIN", $log);
		$this->assertStringContainsString("MAIL FROM:<from@example.com>", $log);
	}
}
