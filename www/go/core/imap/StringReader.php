<?php

namespace go\core\imap;

/**
 * Reads the responses from a string, for example a recorded session
 */
final class StringReader implements Reader
{
	private int $offset = 0;

	private bool $closed = false;

	public function __construct(private readonly string $data)
	{
	}

	public function readLine(): string|false
	{
		if ($this->closed || $this->offset >= strlen($this->data)) {
			return false;
		}
		$end = strpos($this->data, "\n", $this->offset);
		$end = $end === false ? strlen($this->data) : $end + 1;
		$line = substr($this->data, $this->offset, $end - $this->offset);
		$this->offset = $end;
		return $line;
	}

	public function read(int $length): string|false
	{
		if ($this->closed || $this->offset >= strlen($this->data)) {
			return false;
		}
		$data = substr($this->data, $this->offset, $length);
		$this->offset += strlen($data);
		return $data;
	}

	public function close(): void
	{
		$this->closed = true;
	}

	/**
	 * Whether everything was read
	 */
	public function isAtEnd(): bool
	{
		return $this->offset >= strlen($this->data);
	}
}
