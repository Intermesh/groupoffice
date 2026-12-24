<?php

namespace go\core\util;

use PHPUnit\Framework\TestCase;

class ProgramTest extends TestCase
{
	public function testArgumentsAreNotInterpreted(): void
	{
		$result = Program::run(['printf', '%s', '$(id); "x" *'], 5);
		$this->assertSame('$(id); "x" *', $result->output);
		$this->assertSame(0, $result->exitCode);
		$this->assertFalse($result->truncated);
	}

	public function testLimits(): void
	{
		$this->assertSame(Program::EXIT_TIMEOUT, Program::run(['sleep', '5'], 1)->exitCode);

		$result = Program::run(['yes'], 5, 1000);
		$this->assertSame(1000, strlen($result->output));
		$this->assertTrue($result->truncated);
	}

	public function testAProgramThatDoesNotExist(): void
	{
		$this->assertNull(Program::find('no-such-program'));
		$this->assertNull(Program::run(['no-such-program'], 5));
	}
}
