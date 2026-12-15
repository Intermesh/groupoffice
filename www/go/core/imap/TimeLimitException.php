<?php

namespace go\core\imap;

/**
 * The IMAP server didn't complete its response within the time limit. The socket is closed, because the rest of the
 * response would arrive as the answer to the next command.
 */
class TimeLimitException extends \Exception
{

}
