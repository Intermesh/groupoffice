<?php
namespace go\modules\community\documentserver\model;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The editor follows the colour scheme of the user, and the page around it has the colour of the editor's header
 */
class EditorThemeTest extends TestCase
{
	public static function schemes(): array
	{
		return [
			'light' => ['light', 'theme-white', '#f3f3f3'],
			'dark' => ['dark', 'theme-night', '#222222'],
		];
	}

	#[DataProvider('schemes')]
	public function testSchemeOfTheUser(string $scheme, string $uiTheme, string $color): void
	{
		$this->assertSame($uiTheme, EditorTheme::uiTheme($scheme));

		$head = EditorTheme::head($scheme);
		$this->assertStringContainsString('<meta name="theme-color" content="' . $color . '">', $head);
		$this->assertStringContainsString('<meta name="color-scheme" content="' . $scheme . '">', $head);
		$this->assertStringContainsString('background-color:' . $color, $head);
		$this->assertStringNotContainsString('prefers-color-scheme', $head);
	}

	public static function systemSchemes(): array
	{
		return ['system' => ['system'], 'guest' => [null], 'unknown' => ['purple']];
	}

	#[DataProvider('systemSchemes')]
	public function testSchemeOfTheSystem(?string $scheme): void
	{
		$this->assertSame('theme-system', EditorTheme::uiTheme($scheme));

		$head = EditorTheme::head($scheme);
		$this->assertStringContainsString('<meta name="theme-color" media="(prefers-color-scheme: light)" content="#f3f3f3">', $head);
		$this->assertStringContainsString('<meta name="theme-color" media="(prefers-color-scheme: dark)" content="#222222">', $head);
		$this->assertStringContainsString('<meta name="color-scheme" content="light dark">', $head);
	}
}
