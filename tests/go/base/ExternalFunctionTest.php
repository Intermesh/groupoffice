<?php
namespace go\base;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A URL with the "f" parameter makes the web client launch a function for the user who opens it. Anybody can make
 * such a URL, so only the functions of GO::EXTERNAL_FUNCTIONS may be launched.
 */
class ExternalFunctionTest extends TestCase
{
	/**
	 * @return array<string, array{mixed, mixed}>
	 */
	public static function notAllowed(): array
	{
		return [
			'popup' => ['util', 'popup'],
			'assistant' => ['assistant', 'launch'],
			'other function of an allowed module' => ['email', 'unlink'],
			'code as module' => ['email.showComposer;alert(1);GO.email', 'showComposer'],
			'code as function' => ['email', 'showComposer(alert(1))'],
			'upper case' => ['EMAIL', 'showComposer'],
			'array' => [['email'], 'showComposer'],
			'null' => [null, null],
		];
	}

	#[DataProvider('notAllowed')]
	public function testOtherFunctionsAreRefused(mixed $module, mixed $function): void
	{
		$this->assertFalse(\GO::isExternalFunction($module, $function));
	}

	public function testKnownFunctionsAreAllowed(): void
	{
		$this->assertTrue(\GO::isExternalFunction('email', 'showComposer'));
		$this->assertTrue(\GO::isExternalFunction('links', 'openModelLink'));
		$this->assertTrue(\GO::isExternalFunction('tickets', 'showTicket'));

		$this->assertStringContainsString('&f=', \GO::createExternalUrl('tickets', 'showTicket', [1]));
	}

	public function testUrlForOtherFunctionCantBeMade(): void
	{
		$this->expectExceptionMessage('EXTERNAL_FUNCTIONS');
		\GO::createExternalUrl('util', 'popup', ['url' => 'javascript:alert(1)']);
	}

	public function testExternalViewRefusesOtherFunction(): void
	{
		$data = ['m' => 'util', 'f' => 'popup', 'p' => ['url' => 'javascript:alert(1)']];

		$this->expectException(\GO\Base\Exception\NotFound::class);
		ob_start();
		try {
			require \GO::config()->root_path . 'views/Extjs3/external.php';
		} finally {
			ob_end_clean();
		}
	}

	public function testExternalViewDoesNotExtractData(): void
	{
		// "module" would overwrite the checked variable if the data was extracted
		$data = ['m' => 'tickets', 'f' => 'showTicket', 'p' => [1], 'module' => 'util', 'function' => 'popup'];

		ob_start();
		try {
			require \GO::config()->root_path . 'views/Extjs3/external.php';
		} finally {
			$output = ob_get_clean();
		}

		$this->assertStringContainsString('win.GO.tickets.showTicket.call(', $output);
		$this->assertStringNotContainsString('GO.util', $output);
	}
}
