<?php

namespace go\core\imap;

use go\core\mail\Util;


/**
 * IMAP Functions
 *
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 */
class Utils {

	/**
	 * Escape a value for a quoted string in an IMAP command
	 */
	public static function escape(string $str): string {
		return str_replace(['\\', '"'], ['\\\\', '\"'], $str);
	}

	/**
	 * Decodes MIME message header extensions that are non ASCII text (see RFC2047).
	 *
	 * {@see http://www.faqs.org/rfcs/rfc2047}
	 */
	public static function mimeHeaderDecode(?string $string, string $defaultCharset = 'UTF-8'): string {
		return Util::mimeHeaderDecode($string, $defaultCharset);
	}

	/**
	 * Decodes a mailbox name in modified UTF-7 (RFC 3501) into UTF-8
	 */
	public static function utf7Decode(?string $str): string {
		if (empty($str)) {
			return "";
		}
		return mb_convert_encoding($str, "UTF-8", "UTF7-IMAP");
	}

	/**
	 * Encodes a mailbox name in UTF-8 into modified UTF-7 (RFC 3501)
	 */
	public static function utf7Encode(?string $str): string {
		if (empty($str)) {
			return "";
		}
		return mb_convert_encoding($str, "UTF7-IMAP", "UTF-8");
	}

}
