<?php

namespace go\core\imap;

/**
 * The IMAP server didn't answer the login, because it took too long or closed the connection
 *
 * That isn't a refused login, because the credentials may be right.
 */
class NoResponseException extends ConnectionLostException
{

}
