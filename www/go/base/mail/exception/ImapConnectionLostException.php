<?php

namespace GO\Base\Mail\Exception;

/**
 * The connection to the IMAP server broke off, or the server ended the session. The client closed the socket, because
 * the rest of a response that was cut off can't be read anymore.
 */
class ImapConnectionLostException extends \Exception
{

}
