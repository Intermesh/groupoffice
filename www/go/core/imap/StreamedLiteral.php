<?php

namespace go\core\imap;

/**
 * Takes the place of a literal in the tokens when its data went to the handler of {@see Tokenizer::setLiteralHandler()}
 */
final readonly class StreamedLiteral
{
	public function __construct(public int $size)
	{
	}
}
