<?php
namespace go\modules\community\documentserver\agent;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PresentationFile.php';

/**
 * The script for the Document Builder: its commands must be at the top level, and the job is data, never code
 */
class BuilderJobTest extends TestCase
{
	private const JOB = ['kind' => 'edit', 'label' => 'Claude (for Max)', 'authorId' => 'agent-1-1', 'operations' => [], 'viewMode' => false, 'allowPlainTracking' => true];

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
		$script = BuilderJob::script('https://go.example.com/api/page.php/community/documentserver/download/7?token=a.b', 'docx', self::JOB);

		$this->assertSame([
			'builder.OpenFile("https://go.example.com/api/page.php/community/documentserver/download/7?token=a.b");',
			'builder.SaveFile("docx", "output.docx");',
			'builder.SaveFile("txt", "result.txt");',
			'builder.CloseFile();'
		], $this->commands($script));

		$this->assertMatchesRegularExpression('/^var goAssistantJob = \{"kind":"edit".*\};$/m', $script);
		// The editor plugin and the builder run the same code
		$this->assertStringContainsString('function goAssistantRunJob(job)', $script);
		$this->assertStringContainsString('var goAssistantRunner = goAssistantRunJob;', $script);
		$this->assertStringContainsString('goAssistantRunner(goAssistantJob)', $script);
		// The result is saved after the changed file
		$this->assertLessThan(strpos($script, 'builder.SaveFile("txt"'), strpos($script, 'RemoveAllElements'));
		$this->assertGreaterThan(strpos($script, 'builder.SaveFile("docx"'), strpos($script, 'RemoveAllElements'));
	}

	/**
	 * A command inside a block of JavaScript breaks the script, see BuilderJob::script()
	 */
	public function testCommandsAreAtTheTopLevel(): void
	{
		$script = BuilderJob::script('https://go.example.com/f', 'odt', self::JOB);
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

	public static function editorProvider(): array
	{
		return [
			'spreadsheet' => ['cell', 'xlsx', 'goAssistantRunCellJob', 'csv'],
			'presentation' => ['slide', 'pptx', 'goAssistantRunSlideJob', 'pptx'],
		];
	}

	/**
	 * Spreadsheets and presentations can't be saved as text: the result is saved in a file of their own type
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider('editorProvider')]
	public function testScriptOfOtherEditors(string $editor, string $format, string $function, string $resultFormat): void
	{
		$script = BuilderJob::script('https://go.example.com/f', $format, self::JOB, $editor);

		$this->assertSame([
			'builder.OpenFile("https://go.example.com/f");',
			'builder.SaveFile("' . $format . '", "output.' . $format . '");',
			'builder.SaveFile("' . $resultFormat . '", "result.' . $resultFormat . '");',
			'builder.CloseFile();'
		], $this->commands($script));
		$this->assertStringContainsString('function ' . $function . '(job)', $script);
		$this->assertStringContainsString('var goAssistantRunner = ' . $function . ';', $script);
		$this->assertStringNotContainsString('function goAssistantRunJob(job)', $script);

		// A format that the builder doesn't change is only read
		$this->assertCount(3, $this->commands(BuilderJob::script('https://go.example.com/f', 'od' . $format[0], self::JOB, $editor)));
	}

	public function testUnknownEditor(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		BuilderJob::script('https://go.example.com/f', 'pdf', self::JOB, 'pdf');
	}

	public function testResultFromCsv(): void
	{
		$json = json_encode(['ok' => true, 'data' => ['text' => 'a, "b"' . "\n" . str_repeat('x', 70000)]]);
		$csv = "\xEF\xBB\xBF";
		foreach (str_split($json, 30000) as $part) {
			$csv .= '"' . str_replace('"', '""', '#' . $part) . "\"\r\n";
		}
		// Rows after the result are ignored
		$csv .= "other,row\n";
		$path = tempnam(sys_get_temp_dir(), 'csv');
		file_put_contents($path, $csv);
		try {
			$this->assertSame($json, BuilderJob::resultFromCsv($path));
		} finally {
			unlink($path);
		}
	}

	public function testResultFromPresentation(): void
	{
		$json = json_encode(['ok' => true, 'data' => ['text' => '<b> & "c"']]);
		$path = tempnam(sys_get_temp_dir(), 'pptx');
		file_put_contents($path, PresentationFile::make($json));
		try {
			$this->assertSame($json, BuilderJob::resultFromPresentation($path));
		} finally {
			unlink($path);
		}

		$path = tempnam(sys_get_temp_dir(), 'pptx');
		file_put_contents($path, 'not a zip');
		try {
			$this->assertSame('', BuilderJob::resultFromPresentation($path));
		} finally {
			unlink($path);
		}
	}

	public function testOtherFormatsAreOnlyRead(): void
	{
		$commands = $this->commands(BuilderJob::script('https://go.example.com/f', 'rtf', self::JOB));
		$this->assertSame(['builder.OpenFile("https://go.example.com/f");', 'builder.SaveFile("txt", "result.txt");', 'builder.CloseFile();'], $commands);
	}

	public function testUrlCantBreakOutOfTheString(): void
	{
		$commands = $this->commands(BuilderJob::script("https://go.example.com/f\");\nbuilder.SaveFile(\"x\",\"y\");//'<", 'docx', self::JOB));
		$this->assertCount(4, $commands);
		// Only the quotes around the URL; the others are escaped, and so are characters that end a script or string
		$this->assertSame(2, substr_count($commands[0], '"'));
		$this->assertStringNotContainsString("'", $commands[0]);
		$this->assertStringNotContainsString('<', $commands[0]);
		$this->assertStringEndsWith('\\u003C");', $commands[0]);
	}

	/**
	 * Text in the job, from the AI client, stays data on the line of the job
	 */
	public function testJobCantAddCommands(): void
	{
		$job = self::JOB;
		$job['label'] = "Claude\nbuilder.SaveFile(\"txt\", \"x.txt\");";
		$job['operations'] = [['type' => 'insertParagraphs', 'after' => 0, 'text' => "a\u{2028}b\nbuilder.CloseFile();\n</script>'\"\\"]];
		$script = BuilderJob::script('https://go.example.com/f', 'docx', $job);

		$this->assertCount(4, $this->commands($script));
		$this->assertSame(1, preg_match('/^var goAssistantJob = (.*);$/m', $script, $m));
		$this->assertSame($job, json_decode($m[1], true));
		$this->assertStringNotContainsString("\u{2028}", $script);
	}
}

