<?php

namespace go\core\util;

/**
 * Runs a program of the server, like pdftotext, with limits on its time and output
 *
 * @example
 * ```
 * if (Program::find('pdftotext')) {
 *   $result = Program::run(['pdftotext', '-enc', 'UTF-8', $path, '-'], 30);
 *   if ($result->exitCode === 0) {
 *     echo $result->output;
 *   }
 * }
 * ```
 */
class Program
{
	/**
	 * The exit code when the program took too long
	 */
	const EXIT_TIMEOUT = 124;

	private function __construct(
		public readonly string $output,
		public readonly int $exitCode,
		/** Whether the output was longer than the maximum, so only the first part is there */
		public readonly bool $truncated
	)
	{
	}

	/**
	 * Find a program in the PATH
	 *
	 * @return string|null The full path, null when it isn't installed
	 */
	public static function find(string $name): ?string
	{
		$path = getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin';
		foreach (explode(PATH_SEPARATOR, $path) as $dir) {
			if ($dir !== '' && is_executable($dir . '/' . $name)) {
				return $dir . '/' . $name;
			}
		}
		return null;
	}

	/**
	 * Run a program and get what it writes to its standard output
	 *
	 * It runs without a shell, so the arguments need no escaping. An argument that comes from a user must not be able to
	 * start with "-", which the program would take for an option: pass full paths of files.
	 *
	 * @param string[] $command The name of the program and its arguments
	 * @param int $timeout Seconds that it may run, when "timeout" of coreutils is installed
	 * @param int $maxOutput Bytes to read. The program is stopped when it writes more.
	 * @return self|null Null when the program isn't installed or can't be started
	 */
	public static function run(array $command, int $timeout, int $maxOutput = 20971520): ?self
	{
		$program = self::find($command[0]);
		if ($program === null) {
			return null;
		}
		$command[0] = $program;
		$timeoutProgram = self::find('timeout');
		if ($timeoutProgram !== null) {
			array_unshift($command, $timeoutProgram, (string) $timeout);
		}

		// An array runs the command without a shell
		$process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
		if (!is_resource($process)) {
			return null;
		}

		$output = '';
		while (!feof($pipes[1]) && strlen($output) <= $maxOutput) {
			$chunk = fread($pipes[1], 65536);
			if ($chunk === false || $chunk === '') {
				break;
			}
			$output .= $chunk;
		}
		// Closing the pipe stops the program when the output is too large
		fclose($pipes[1]);
		$exitCode = proc_close($process);

		$truncated = strlen($output) > $maxOutput;
		return new self($truncated ? substr($output, 0, $maxOutput) : $output, $exitCode, $truncated);
	}
}
