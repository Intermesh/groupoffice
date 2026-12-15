<?php

namespace go\core\imap;

/**
 * The kind of a server response line
 */
enum ResponseType
{
	/**
	 * The final status of a command: "A1 OK ..."
	 */
	case Tagged;

	/**
	 * Data or a status that isn't the end of a command: "* 3 EXISTS", "* OK [UIDNEXT 4] ..."
	 */
	case Untagged;

	/**
	 * The server waits for more from the client: "+ Ready for literal data"
	 */
	case Continuation;
}
