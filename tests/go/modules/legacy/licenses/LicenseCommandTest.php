<?php
namespace go\modules\legacy\licenses;

use GO\Licenses\Model\LicensePackage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The license file is made with a program that is started in a shell. The host and IP address of a license are typed
 * by a user, so they may never be read by the shell as a command.
 */
class LicenseCommandTest extends TestCase
{
	private string $marker;

	protected function setUp(): void
	{
		$this->marker = sys_get_temp_dir() . '/' . uniqid('licensecommand');
	}

	protected function tearDown(): void
	{
		if (file_exists($this->marker)) {
			unlink($this->marker);
		}
	}

	private function command(string $passphrase, ?string $host, ?string $ip): string
	{
		$method = new \ReflectionMethod(LicensePackage::class, 'buildLicenseCommand');
		$method->setAccessible(true);

		// "echo" as the program shows the arguments like the program gets them
		return $method->invoke(null, 'echo', $passphrase, $host, $ip, mktime(0, 0, 0, 5, 1, 2030), 12, '/tmp/license.txt');
	}

	public function testArguments(): void
	{
		exec($this->command('secret', 'example.com', '192.0.2.1'), $output);

		$this->assertSame(['--passphrase secret --allowed-server example.com@192.0.2.1 --expire-on 2030-05-01 --property licenseid=12 -o /tmp/license.txt'], $output);

		exec($this->command('secret', null, '192.0.2.1'), $ipOnly);
		$this->assertStringContainsString('--allowed-server 192.0.2.1 ', $ipOnly[0]);

		exec($this->command('secret', '', ''), $none);
		$this->assertStringNotContainsString('--allowed-server', $none[0]);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function injections(): array
	{
		return [
			'semicolon' => ['example.com; touch %s'],
			'subshell' => ['$(touch %s)'],
			'backticks' => ['`touch %s`'],
			'pipe' => ['example.com | touch %s'],
			'and' => ['example.com && touch %s'],
			'quote' => ['example.com\'; touch %s; \''],
			'double quote' => ['example.com"; touch %s; "'],
			'new line' => ["example.com\ntouch %s"],
		];
	}

	#[DataProvider('injections')]
	public function testValuesAreNotRunByTheShell(string $value): void
	{
		$value = sprintf($value, $this->marker);

		foreach ([[$value, null, 'secret'], [null, $value, 'secret'], ['example.com', null, $value]] as [$host, $ip, $passphrase]) {
			exec($this->command($passphrase, $host, $ip), $output);
			$this->assertFileDoesNotExist($this->marker);
		}

		// the value arrives as one argument
		$this->assertStringContainsString($value, implode("\n", $output));
	}
}
