<?php
namespace go\modules\community\webpush;

use go\core\exception\Forbidden;
use go\modules\community\webpush\model\WebPush;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The endpoint of a push subscription comes from the user, and the server posts to it. It may only be a public https
 * address, otherwise a user could make the server send requests into the internal network.
 */
class WebPushEndpointTest extends TestCase
{
	public static function refused(): array
	{
		return [
			'http' => ['http://93.184.216.34/push'],
			'loopback' => ['https://127.0.0.1/push'],
			'loopback port' => ['https://127.0.0.1:9200/_search'],
			'loopback IPv6' => ['https://[::1]/push'],
			'private' => ['https://10.0.0.5/push'],
			'private 192' => ['https://192.168.1.1/push'],
			'metadata service' => ['https://169.254.169.254/latest/meta-data/'],
			'mapped IPv4' => ['https://[::ffff:127.0.0.1]/push'],
			'NAT64' => ['https://[64:ff9b::7f00:1]/push'],
			'number as host' => ['https://2130706433/push'],
			'file' => ['file:///etc/passwd'],
			'gopher' => ['gopher://127.0.0.1:25/x'],
			'no scheme' => ['127.0.0.1/push'],
			'empty' => [''],
		];
	}

	#[DataProvider('refused')]
	public function testRefusesEndpoint(string $url): void
	{
		$this->expectException(Forbidden::class);
		WebPush::checkEndpoint($url);
	}

	public function testAcceptsPublicHttpsAddress(): void
	{
		// An IP address, so the test doesn't need DNS. Nothing connects to it.
		$this->assertSame('::93.184.216.34:443', WebPush::checkEndpoint('https://93.184.216.34/push'));
	}
}
