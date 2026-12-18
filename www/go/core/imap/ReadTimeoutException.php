<?php

namespace go\core\imap;

/**
 * The IMAP server didn't send anything for the read timeout. The socket is closed.
 */
class ReadTimeoutException extends ConnectionLostException
{

}
