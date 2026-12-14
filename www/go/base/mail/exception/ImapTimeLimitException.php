<?php

namespace GO\Base\Mail\Exception;

/**
 * The IMAP server didn't complete a response within {@see \GO\Base\Mail\ImapBase::$responseTimeLimit}. The connection
 * was closed.
 */
class ImapTimeLimitException extends \Exception
{

}
