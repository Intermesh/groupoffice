<?php

namespace go\base\mail\imap;

use GO\Base\Mail\CoreImap;
use GO\Base\Mail\Imap;

/**
 * Creates the IMAP client the tests run against: {@see CoreImap} when the environment variable IMAP_CLIENT is "core",
 * otherwise {@see Imap}
 */
final class ImapClient
{
	public static function create(): Imap
	{
		return getenv('IMAP_CLIENT') === 'core' ? new CoreImap() : new Imap();
	}
}
