<?php
namespace GO\Base\Data;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The ExtJS client evaluates the JSON of the old framework. Text that comes from users or from outside, like the
 * subject of an e-mail, may never end up in it as code.
 */
class JsonResponseTest extends TestCase
{
	/**
	 * @return array<string, array{string}>
	 */
	public static function untrustedValues(): array
	{
		return [
			'old marker' => ['startjs:alert(document.domain):endjs'],
			'old marker with function' => ['startjs:function(){alert(1)}:endjs'],
			'marker with a guessed code' => ['startjs:00000000000000000000000000000000:alert(1):endjs'],
			'upper case marker' => ['STARTJS:alert(1):ENDJS'],
		];
	}

	#[DataProvider('untrustedValues')]
	public function testTextWithMarkerStaysString(string $value): void
	{
		$this->assertSame(json_encode(['subject' => $value]), JsonResponse::encode(['subject' => $value]));
	}

	#[DataProvider('untrustedValues')]
	public function testTextWithMarkerStaysStringNextToCode(string $value): void
	{
		$json = JsonResponse::encode([
			'handler' => JsonResponse::javascript('function(){GO.files.downloadFile("1");}'),
			'subject' => $value
		]);

		$this->assertSame(
			'{"handler":function(){GO.files.downloadFile("1");},"subject":' . json_encode($value) . '}',
			$json
		);
	}

	public function testResponseObjectKeepsTextAsString(): void
	{
		$value = 'startjs:alert(1):endjs';
		$response = new JsonResponse(['results' => [['subject' => $value]]]);

		// headers can't be sent in a test, the output of the object is what counts
		$this->assertSame(json_encode(['results' => [['subject' => $value]]]), @(string) $response);
	}

	public function testDefaultViewKeepsTextAsString(): void
	{
		$data = ['results' => [['subject' => 'startjs:alert(1):endjs']]];

		ob_start();
		try {
			require \GO::config()->root_path . 'views/Extjs3/Default.php';
		} finally {
			$output = ob_get_clean();
		}

		$this->assertSame(json_encode($data), $output);
	}
}
