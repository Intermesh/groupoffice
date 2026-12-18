<?php

namespace go\core\imap;

/**
 * The connection to the IMAP server broke off, or the server stopped answering. The socket is closed, because the
 * rest of a response that was cut off can't be read anymore.
 */
class ConnectionLostException extends \Exception
{

}
