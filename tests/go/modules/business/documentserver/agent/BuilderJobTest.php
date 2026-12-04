<?php
namespace go\modules\business\documentserver\agent;

use PHPUnit\Framework\TestCase;

/**
 * The script for the Document Builder: its commands must be at the top level, and the job is data, never code
 */
class BuilderJobTest extends TestCase
{
	/**
	 * The lines of the script that are commands of the Document Builder
	 *
	 * @return string[]
	 */
	private function commands(string $script): array
	{
		return array_values(array_filter(explode("\n", $script), fn(string $line) => str_starts_with(ltrim($line), 'builder.')));
	}

	public function testScriptOfAChangeableFile(): void
	{
		$script = BuilderJob::script('https://go.example.com/api/page.php/business/documentserver/download/7?token=a.b', 'docx');

		$this->assertSame([
			'builder.OpenFile("https://go.example.com/api/page.php/business/documentserver/download/7?token=a.b");',
			'builder.SaveFile("docx", "output.docx");',
			'builder.SaveFile("txt", "result.txt");',
			'builder.CloseFile();'
		], $this->commands($script));

		// The editor plugin and the builder run the same code
		$this->assertStringContainsString('function goAssistantRunJob(job)', $script);
		$this->assertStringContainsString('goAssistantRunJob(Argument.job)', $script);
		// The result is saved after the changed file
		$this->assertLessThan(strpos($script, 'builder.SaveFile("txt"'), strpos($script, 'RemoveAllElements'));
		$this->assertGreaterThan(strpos($script, 'builder.SaveFile("docx"'), strpos($script, 'RemoveAllElements'));
	}

	/**
	 * A command inside a block of JavaScript breaks the script, see BuilderJob::script()
	 */
	public function testCommandsAreAtTheTopLevel(): void
	{
		$script = BuilderJob::script('https://go.example.com/f', 'odt');
		$depth = 0;
		foreach (explode("\n", $script) as $i => $line) {
			if (str_starts_with($line, 'builder.')) {
				$this->assertSame(0, $depth, 'Command on line ' . ($i + 1) . ' is inside a block');
			}
			$depth += substr_count($line, '{') - substr_count($line, '}');
			$depth += substr_count($line, '(') - substr_count($line, ')');
		}
		$this->assertSame(0, $depth);
	}

	public function testOtherFormatsAreOnlyRead(): void
	{
		$commands = $this->commands(BuilderJob::script('https://go.example.com/f', 'rtf'));
		$this->assertSame(['builder.OpenFile("https://go.example.com/f");', 'builder.SaveFile("txt", "result.txt");', 'builder.CloseFile();'], $commands);
	}

	public function testUrlCantBreakOutOfTheString(): void
	{
		$commands = $this->commands(BuilderJob::script("https://go.example.com/f\");\nbuilder.SaveFile(\"x\",\"y\");//'<", 'docx'));
		$this->assertCount(4, $commands);
		// Only the quotes around the URL; the others are escaped, and so are characters that end a script or string
		$this->assertSame(2, substr_count($commands[0], '"'));
		$this->assertStringNotContainsString("'", $commands[0]);
		$this->assertStringNotContainsString('<', $commands[0]);
		$this->assertStringEndsWith('\\u003C");', $commands[0]);
	}
}
