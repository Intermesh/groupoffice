<?php

namespace go\core\mail;

use PHPUnit\Framework\TestCase;

/**
 * A detector without network: the web, DNS and servers come from the test
 */
class FakeAccountDetector extends AccountDetector
{
	/** @var array<string, string> Body by URL without the query */
	public array $urls = [];

	/** @var array<string, array[]> Records by "<type> <name>" */
	public array $dns = [];

	/** @var string[] "host:port:encryption" of the servers that answer */
	public array $servers = [];

	/** @var string[] The URLs that were requested */
	public array $fetched = [];

	protected function fetch(string $url): ?string
	{
		$this->fetched[] = $url;
		return $this->urls[strtok($url, '?')] ?? null;
	}

	protected function dnsRecords(string $name, int $type): array
	{
		return $this->dns[$type . ' ' . $name] ?? [];
	}

	protected function probeImap(string $host, int $port, string $encryption): bool
	{
		return in_array("$host:$port:$encryption", $this->servers, true);
	}

	protected function probeSmtp(string $host, int $port, string $encryption): bool
	{
		return in_array("$host:$port:$encryption", $this->servers, true);
	}
}

class AccountDetectorTest extends TestCase
{
	private const AUTOCONFIG = <<<'XML'
<?xml version="1.0"?>
<clientConfig version="1.1">
	<emailProvider id="example.com">
		<domain>example.com</domain>
		<incomingServer type="pop3">
			<hostname>pop.example.com</hostname>
			<port>995</port>
			<socketType>SSL</socketType>
			<authentication>password-cleartext</authentication>
			<username>%EMAILADDRESS%</username>
		</incomingServer>
		<incomingServer type="imap">
			<hostname>plain.example.com</hostname>
			<port>143</port>
			<socketType>plain</socketType>
			<authentication>password-cleartext</authentication>
			<username>%EMAILADDRESS%</username>
		</incomingServer>
		<incomingServer type="imap">
			<hostname>oauth.%EMAILDOMAIN%</hostname>
			<port>993</port>
			<socketType>SSL</socketType>
			<authentication>OAuth2</authentication>
			<username>%EMAILADDRESS%</username>
		</incomingServer>
		<incomingServer type="imap">
			<hostname>IMAP.%EMAILDOMAIN%</hostname>
			<port>993</port>
			<socketType>SSL</socketType>
			<authentication>OAuth2</authentication>
			<authentication>password-cleartext</authentication>
			<username>%EMAILLOCALPART%</username>
		</incomingServer>
		<outgoingServer type="smtp">
			<hostname>smtp.example.com</hostname>
			<port>587</port>
			<socketType>STARTTLS</socketType>
			<authentication>password-cleartext</authentication>
			<username>%EMAILADDRESS%</username>
		</outgoingServer>
	</emailProvider>
</clientConfig>
XML;

	public function testParseAutoconfigPicksAnEncryptedImapServerWithAPassword(): void
	{
		$this->assertSame([
			'host' => 'imap.example.com',
			'port' => 993,
			'imapEncryption' => 'ssl',
			'username' => 'jane',
			'smtpHost' => 'smtp.example.com',
			'smtpPort' => 587,
			'smtpEncryption' => 'tls',
			'smtpUsername' => 'jane@example.com'
		], AccountDetector::parseAutoconfig(self::AUTOCONFIG, 'jane@example.com'));
	}

	public function testParseAutoconfigTakesOAuthWithoutAPasswordServer(): void
	{
		$xml = preg_replace('#<incomingServer type="imap">\s*<hostname>IMAP.*?</incomingServer>#s', '', self::AUTOCONFIG);
		$settings = AccountDetector::parseAutoconfig($xml, 'jane@example.com');
		$this->assertSame('oauth.example.com', $settings['host']);
	}

	public function testParseAutoconfigSmtpWithoutLogin(): void
	{
		$xml = str_replace('<authentication>password-cleartext</authentication>
			<username>%EMAILADDRESS%</username>
		</outgoingServer>', '<authentication>none</authentication>
		</outgoingServer>', self::AUTOCONFIG);
		$settings = AccountDetector::parseAutoconfig($xml, 'jane@example.com');
		$this->assertSame('smtp.example.com', $settings['smtpHost']);
		$this->assertNull($settings['smtpUsername']);
	}

	public static function invalidAutoconfig(): array
	{
		return [
			'not XML' => ['<html><body>Not found</body></html'],
			'no provider' => ['<?xml version="1.0"?><clientConfig/>'],
			'only unencrypted' => ['<clientConfig><emailProvider><incomingServer type="imap"><hostname>imap.example.com</hostname><port>143</port><socketType>plain</socketType></incomingServer></emailProvider></clientConfig>'],
			'invalid host' => ['<clientConfig><emailProvider><incomingServer type="imap"><hostname>imap.example.com/evil?</hostname><port>993</port><socketType>SSL</socketType></incomingServer></emailProvider></clientConfig>'],
			'invalid port' => ['<clientConfig><emailProvider><incomingServer type="imap"><hostname>imap.example.com</hostname><port>99999</port><socketType>SSL</socketType></incomingServer></emailProvider></clientConfig>'],
			'external entity' => ['<?xml version="1.0"?><!DOCTYPE c [<!ENTITY x SYSTEM "file:///etc/passwd">]><clientConfig><emailProvider><incomingServer type="imap"><hostname>&x;</hostname><port>993</port><socketType>SSL</socketType></incomingServer></emailProvider></clientConfig>'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidAutoconfig')]
	public function testParseAutoconfigRejects(string $xml): void
	{
		$this->assertNull(AccountDetector::parseAutoconfig($xml, 'jane@example.com'));
	}

	public function testAutoconfigOverHttpsOnly(): void
	{
		$detector = new FakeAccountDetector('jane@example.com');
		$detector->urls['https://example.com/.well-known/autoconfig/mail/config-v1.1.xml'] = self::AUTOCONFIG;

		$result = $detector->detect();
		$this->assertSame('autoconfig', $result['source']);
		$this->assertSame('imap.example.com', $result['host']);
		$this->assertNull($result['imapLogin'], 'no login without a password');
		$this->assertSame([
			'https://autoconfig.example.com/mail/config-v1.1.xml?emailaddress=jane%40example.com',
			'https://example.com/.well-known/autoconfig/mail/config-v1.1.xml?emailaddress=jane%40example.com'
		], $detector->fetched);
	}

	public function testSrvRecords(): void
	{
		$detector = new FakeAccountDetector('jane@example.com');
		$detector->dns[DNS_SRV . ' _imaps._tcp.example.com'] = [
			['pri' => 10, 'weight' => 0, 'port' => 993, 'target' => 'backup.example.net'],
			['pri' => 0, 'weight' => 1, 'port' => 993, 'target' => 'imap.example.net'],
		];
		// no submissions on port 465: "." means the service isn't offered
		$detector->dns[DNS_SRV . ' _submissions._tcp.example.com'] = [['pri' => 0, 'weight' => 0, 'port' => 0, 'target' => '.']];
		$detector->dns[DNS_SRV . ' _submission._tcp.example.com'] = [['pri' => 0, 'weight' => 0, 'port' => 587, 'target' => 'smtp.example.net.']];

		$result = $detector->detect();
		$this->assertSame('dns', $result['source']);
		$this->assertSame(['imap.example.net', 993, 'ssl', 'jane@example.com'], [$result['host'], $result['port'], $result['imapEncryption'], $result['username']]);
		$this->assertSame(['smtp.example.net', 587, 'tls', 'jane@example.com'], [$result['smtpHost'], $result['smtpPort'], $result['smtpEncryption'], $result['smtpUsername']]);
	}

	public function testGuessTriesHostsThatResolve(): void
	{
		$detector = new FakeAccountDetector('jane@example.com');
		$detector->dns[DNS_A . ' mail.example.com'] = [['ip' => '192.0.2.1']];
		$detector->dns[DNS_MX . ' example.com'] = [['pri' => 10, 'target' => 'mx.example.net']];
		$detector->dns[DNS_AAAA . ' mx.example.net'] = [['ipv6' => '2001:db8::1']];
		// imap.example.com doesn't resolve, so it isn't tried even though it would answer
		$detector->servers = ['imap.example.com:993:ssl', 'mx.example.net:143:tls', 'mx.example.net:587:tls'];

		$result = $detector->detect();
		$this->assertSame('guess', $result['source']);
		$this->assertSame(['mx.example.net', 143, 'tls'], [$result['host'], $result['port'], $result['imapEncryption']]);
		$this->assertSame(['mx.example.net', 587, 'tls'], [$result['smtpHost'], $result['smtpPort'], $result['smtpEncryption']]);
	}

	public function testNothingFound(): void
	{
		$this->assertNull((new FakeAccountDetector('jane@example.com'))->detect());
	}

	public function testInvalidAddress(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		new AccountDetector('jane');
	}
}
