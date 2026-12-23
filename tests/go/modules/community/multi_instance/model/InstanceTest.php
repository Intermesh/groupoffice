<?php

namespace go\modules\community\multi_instance\model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InstanceTest extends TestCase
{
	public static function hostnameProvider(): array
	{
		return [
			['demo.groupoffice.net', true],
			['my-company.groupoffice.net', true],
			['my_company.groupoffice.net', true],
			['a.groupoffice.net', true],
			['123.groupoffice.net', true],
			['localhost', true],

			['-.groupoffice.net', false],
			['_.groupoffice.net', false],
			['-demo.groupoffice.net', false],
			['demo-.groupoffice.net', false],
			['demo.-groupoffice.net', false],
			['.groupoffice.net', false],
			['demo..groupoffice.net', false],
			['demo.groupoffice.net.', false],
			['', false],
			['.', false],
			['..', false],
			['_trash_', false],
			['../demo', false],
			['demo/../other', false],
			['demo groupoffice.net', false],
			["demo.groupoffice.net\n", false],
			['Demo.groupoffice.net', false],
			['démo.groupoffice.net', false],
			[str_repeat('a', 254), false],
		];
	}

	#[DataProvider('hostnameProvider')]
	public function testIsValidHostname(string $hostname, bool $valid): void
	{
		$this->assertSame($valid, Instance::isValidHostname($hostname));
	}
}
