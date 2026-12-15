<?php
namespace go\modules\community\documentserver\model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The product, edition and connection limit are read from the answers to the "version" and "license" commands
 */
class BackendTest extends TestCase
{
	private static function license(int $packageType, bool $customization, int $connections, bool $advancedApi): array
	{
		return [
			'error' => 0,
			'license' => ['customization' => $customization, 'advanced_api' => $advancedApi, 'connections' => $connections],
			'server' => ['packageType' => $packageType, 'buildVersion' => '9.3.8']
		];
	}

	public static function answers(): array
	{
		return [
			'Euro-Office main' => [self::license(0, true, 99999, true), Backend::PRODUCT_EURO_OFFICE, 'Open source', null, true],
			// The image ghcr.io/euro-office/documentserver 9.3.1.37
			'Euro-Office 9.3.1' => [self::license(0, false, 99999, false), Backend::PRODUCT_EURO_OFFICE, 'Open source', null, false],
			'ONLYOFFICE Community 9.3' => [self::license(0, false, 20, false), Backend::PRODUCT_ONLYOFFICE, 'Open source', 20, false],
			'ONLYOFFICE Community 9.4' => [self::license(0, false, 2147483647, false), Backend::PRODUCT_ONLYOFFICE, 'Open source', null, false],
			'ONLYOFFICE Developer' => [self::license(2, true, 500, true), Backend::PRODUCT_ONLYOFFICE, 'Developer', 500, true],
			'license file without fields' => [['error' => 0, 'license' => ['customer_id' => 'x'], 'server' => []], null, null, null, false],
			'nothing' => [['error' => 0], null, null, null, false],
		];
	}

	#[DataProvider('answers')]
	public function testFromCommands(array $license, ?string $product, ?string $edition, ?int $connections, bool $automationApi): void
	{
		$backend = Backend::fromCommands(['error' => 0, 'version' => '9.3.8.12'], $license);

		$this->assertSame($product, $backend->product);
		$this->assertSame('9.3.8.12', $backend->version);
		$this->assertSame($edition, $backend->edition);
		$this->assertSame($connections, $backend->connections);
		$this->assertSame($automationApi, $backend->automationApi);
	}

	public function testToArrayRestores(): void
	{
		$backend = Backend::fromCommands(['error' => 0, 'version' => '9.3.8.12'], self::license(0, true, 99999, true));
		$this->assertEquals($backend, new Backend(...$backend->toArray()));
	}
}
