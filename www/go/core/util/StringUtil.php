<?php /** @noinspection RegExpSimplifiable */
/** @noinspection PhpUnused */

/** @noinspection PhpMultipleClassDeclarationsInspection */

namespace go\core\util;

use Exception;
use go\core\App;
use go\core\ErrorHandler;
use Html2Text\Html2Text;
use Normalizer;
use Throwable;
use Transliterator;

/**
 * Collection of string functions
 * 
 * @copyright (c) 2014, Intermesh BV http://www.intermesh.nl
 * @author Merijn Schering <mschering@intermesh.nl>
 * @license http://www.gnu.org/licenses/agpl-3.0.html AGPLv3
 *
 */
class StringUtil {

	/**
	 * Convert a boolean value to something a human understands in their mother tongue
	 *
	 * @param bool $value
	 * @return string
	 */
	public static function booleanToYesNo(bool $value): string
	{
		return $value ? go()->t("Yes") : go()->t("No");
	}

  /**
   * Normalize the line end style of text.
   *
   * @param string|null $text
   * @param string $crlf
   * @return string
   */
	public static function normalizeCrlf(?string $text, string $crlf = "\r\n"): ?string
	{
		if(empty($text)) {
			return $text;
		}
		
		$normalized =  preg_replace('/\R/u', $crlf, $text);
		if(empty($normalized)) {
			//fallback on str_replace in case of bad utf8
			return (string) preg_replace("/\r\n|\r|\n/", $crlf, $text);
			//throw new \Exception(array_flip(get_defined_constants(true)['pcre'])[preg_last_error()]. ': while normalizing crlf for: '. $text);
		}
		return $normalized;
	}

  /**
   * Normalize UTF-8 to form C
   *
   * @param string $text
   * @return string
   */
	public static function normalize(string $text): string
	{
		if(empty($text)) {
			return $text;
		}

		$normalized = Normalizer::normalize($text, Normalizer::FORM_C);
		if($normalized === false) {

			//try to clean the string
			$normalized = static::cleanUtf8($text);
		}

		return $normalized;
	}

  /**
   * Check if UTF-8 string is in FORM_C
   *
   * @param string $text
   * @return bool
   */
	public static function isNormalized($text): bool
	{
		return Normalizer::isNormalized($text, Normalizer::FORM_C);
	}

  /**
   * Converts any "CamelCased" into an "underscored_word".
   * @param string $camelCasedString the word(s) to underscore
   * @return string
   */
	public static function camelCaseToUnderscore(string $camelCasedString): string
	{
		return strtolower(preg_replace('/(?<=\\w)([A-Z][a-z])/', '_\\1', $camelCasedString));
	}

  /**
   * Converts and cleans a string to valid UTF-8
   *
   * @param ?string $str
   * @param string|null $sourceCharset
   * @return string
   */
	public static function cleanUtf8(?string $str, string|null $sourceCharset = null): string
	{
		if(empty($str)) {
			return $str;
		}
		
		if (!isset($sourceCharset)) {
			$sourceCharset = mb_detect_encoding($str);
			if(!$sourceCharset){
				$sourceCharset = 'UTF-8';
			}
		}
		
		$str = self::convertToUTF8($str, $sourceCharset);

		//Check if preg validates it as UTF8
		if (!mb_check_encoding($str, 'utf8')) {

			//remove non utf8. taken from http://stackoverflow.com/questions/1401317/remove-non-utf8-characters-from-string
			$regex = <<<'END'
/
  (
    (?: [\x00-\x7F]                 # single-byte sequences   0xxxxxxx
    |   [\xC0-\xDF][\x80-\xBF]      # double-byte sequences   110xxxxx 10xxxxxx
    |   [\xE0-\xEF][\x80-\xBF]{2}   # triple-byte sequences   1110xxxx 10xxxxxx * 2
    |   [\xF0-\xF7][\x80-\xBF]{3}   # quadruple-byte sequence 11110xxx 10xxxxxx * 3 
    ){1,100}                        # ...one or more times
  )
| .                                 # anything else
/x
END;

			$str = preg_replace($regex, '$1', $str);
		}

		$normalized = Normalizer::normalize($str, Normalizer::FORM_C);
		if($normalized === false) {
			return $str;
		} else{
			return $normalized;
		}

	}


	/**
	 * Charset Aliases
	 *
	 * Borrrowed from: https://github.com/php-mime-mail-parser/php-mime-mail-parser
	 */
	private static $charsetAliases = array (
		'ascii' => 'us-ascii',
		'us-ascii' => 'us-ascii',
		'ansi_x3.4-1968' => 'us-ascii',
		'646' => 'us-ascii',
		'iso-8859-1' => 'ISO-8859-1',
		'iso-8859-2' => 'ISO-8859-2',
		'iso-8859-3' => 'ISO-8859-3',
		'iso-8859-4' => 'ISO-8859-4',
		'iso-8859-5' => 'ISO-8859-5',
		'iso-8859-6' => 'ISO-8859-6',
		'iso-8859-6-i' => 'ISO-8859-6-I',
		'iso-8859-6-e' => 'ISO-8859-6-E',
		'iso-8859-7' => 'ISO-8859-7',
		'iso-8859-8' => 'ISO-8859-8',
		'iso-8859-8-i' => 'ISO-8859-8-I',
		'iso-8859-8-e' => 'ISO-8859-8-E',
		'iso-8859-9' => 'ISO-8859-9',
		'iso-8859-10' => 'ISO-8859-10',
		'iso-8859-11' => 'ISO-8859-11',
		'iso-8859-13' => 'ISO-8859-13',
		'iso-8859-14' => 'ISO-8859-14',
		'iso-8859-15' => 'ISO-8859-15',
		'iso-8859-16' => 'ISO-8859-16',
		'iso-ir-111' => 'ISO-IR-111',
		'iso-2022-cn' => 'ISO-2022-CN',
		'iso-2022-cn-ext' => 'ISO-2022-CN',
		'iso-2022-kr' => 'ISO-2022-KR',
		'iso-2022-jp' => 'ISO-2022-JP',
		'utf-16be' => 'UTF-16BE',
		'utf-16le' => 'UTF-16LE',
		'utf-16' => 'UTF-16',
		'windows-1250' => 'windows-1250',
		'windows-1251' => 'windows-1251',
		'windows-1252' => 'windows-1252',
		'windows-1253' => 'windows-1253',
		'windows-1254' => 'windows-1254',
		'windows-1255' => 'windows-1255',
		'windows-1256' => 'windows-1256',
		'windows-1257' => 'windows-1257',
		'windows-1258' => 'windows-1258',
		'ibm866' => 'IBM866',
		'ibm850' => 'IBM850',
		'ibm852' => 'IBM852',
		'ibm855' => 'IBM855',
		'ibm857' => 'IBM857',
		'ibm862' => 'IBM862',
		'ibm864' => 'IBM864',
		'utf-8' => 'UTF-8',
		'utf-7' => 'UTF-7',
		'shift_jis' => 'Shift_JIS',
		'big5' => 'Big5',
		'euc-jp' => 'EUC-JP',
		'euc-kr' => 'EUC-KR',
		'gb2312' => 'GB2312',
		'gb18030' => 'gb18030',
		'viscii' => 'VISCII',
		'koi8-r' => 'KOI8-R',
		'koi8_r' => 'KOI8-R',
		'cskoi8r' => 'KOI8-R',
		'koi' => 'KOI8-R',
		'koi8' => 'KOI8-R',
		'koi8-u' => 'KOI8-U',
		'tis-620' => 'TIS-620',
		't.61-8bit' => 'T.61-8bit',
		'hz-gb-2312' => 'HZ-GB-2312',
		'big5-hkscs' => 'Big5-HKSCS',
		'gbk' => 'gbk',
		'cns11643' => 'x-euc-tw',
		'x-imap4-modified-utf7' => 'x-imap4-modified-utf7',
		'x-euc-tw' => 'x-euc-tw',
		'x-mac-ce' => 'x-mac-ce',
		'x-mac-turkish' => 'x-mac-turkish',
		'x-mac-greek' => 'x-mac-greek',
		'x-mac-icelandic' => 'x-mac-icelandic',
		'x-mac-croatian' => 'x-mac-croatian',
		'x-mac-romanian' => 'x-mac-romanian',
		'x-mac-cyrillic' => 'x-mac-cyrillic',
		'x-mac-ukrainian' => 'x-mac-cyrillic',
		'x-mac-hebrew' => 'x-mac-hebrew',
		'x-mac-arabic' => 'x-mac-arabic',
		'x-mac-farsi' => 'x-mac-farsi',
		'x-mac-devanagari' => 'x-mac-devanagari',
		'x-mac-gujarati' => 'x-mac-gujarati',
		'x-mac-gurmukhi' => 'x-mac-gurmukhi',
		'armscii-8' => 'armscii-8',
		'x-viet-tcvn5712' => 'x-viet-tcvn5712',
		'x-viet-vps' => 'x-viet-vps',
		'iso-10646-ucs-2' => 'UTF-16BE',
		'x-iso-10646-ucs-2-be' => 'UTF-16BE',
		'x-iso-10646-ucs-2-le' => 'UTF-16LE',
		'x-user-defined' => 'x-user-defined',
		'x-johab' => 'x-johab',
		'latin1' => 'ISO-8859-1',
		'iso_8859-1' => 'ISO-8859-1',
		'iso8859-1' => 'ISO-8859-1',
		'iso8859-2' => 'ISO-8859-2',
		'iso8859-3' => 'ISO-8859-3',
		'iso8859-4' => 'ISO-8859-4',
		'iso8859-5' => 'ISO-8859-5',
		'iso8859-6' => 'ISO-8859-6',
		'iso8859-7' => 'ISO-8859-7',
		'iso8859-8' => 'ISO-8859-8',
		'iso8859-9' => 'ISO-8859-9',
		'iso8859-10' => 'ISO-8859-10',
		'iso8859-11' => 'ISO-8859-11',
		'iso8859-13' => 'ISO-8859-13',
		'iso8859-14' => 'ISO-8859-14',
		'iso8859-15' => 'ISO-8859-15',
		'iso_8859-1:1987' => 'ISO-8859-1',
		'iso-ir-100' => 'ISO-8859-1',
		'l1' => 'ISO-8859-1',
		'ibm819' => 'ISO-8859-1',
		'cp819' => 'ISO-8859-1',
		'csisolatin1' => 'ISO-8859-1',
		'latin2' => 'ISO-8859-2',
		'iso_8859-2' => 'ISO-8859-2',
		'iso_8859-2:1987' => 'ISO-8859-2',
		'iso-ir-101' => 'ISO-8859-2',
		'l2' => 'ISO-8859-2',
		'csisolatin2' => 'ISO-8859-2',
		'latin3' => 'ISO-8859-3',
		'iso_8859-3' => 'ISO-8859-3',
		'iso_8859-3:1988' => 'ISO-8859-3',
		'iso-ir-109' => 'ISO-8859-3',
		'l3' => 'ISO-8859-3',
		'csisolatin3' => 'ISO-8859-3',
		'latin4' => 'ISO-8859-4',
		'iso_8859-4' => 'ISO-8859-4',
		'iso_8859-4:1988' => 'ISO-8859-4',
		'iso-ir-110' => 'ISO-8859-4',
		'l4' => 'ISO-8859-4',
		'csisolatin4' => 'ISO-8859-4',
		'cyrillic' => 'ISO-8859-5',
		'iso_8859-5' => 'ISO-8859-5',
		'iso_8859-5:1988' => 'ISO-8859-5',
		'iso-ir-144' => 'ISO-8859-5',
		'csisolatincyrillic' => 'ISO-8859-5',
		'arabic' => 'ISO-8859-6',
		'iso_8859-6' => 'ISO-8859-6',
		'iso_8859-6:1987' => 'ISO-8859-6',
		'iso-ir-127' => 'ISO-8859-6',
		'ecma-114' => 'ISO-8859-6',
		'asmo-708' => 'ISO-8859-6',
		'csisolatinarabic' => 'ISO-8859-6',
		'csiso88596i' => 'ISO-8859-6-I',
		'csiso88596e' => 'ISO-8859-6-E',
		'greek' => 'ISO-8859-7',
		'greek8' => 'ISO-8859-7',
		'sun_eu_greek' => 'ISO-8859-7',
		'iso_8859-7' => 'ISO-8859-7',
		'iso_8859-7:1987' => 'ISO-8859-7',
		'iso-ir-126' => 'ISO-8859-7',
		'elot_928' => 'ISO-8859-7',
		'ecma-118' => 'ISO-8859-7',
		'csisolatingreek' => 'ISO-8859-7',
		'hebrew' => 'ISO-8859-8',
		'iso_8859-8' => 'ISO-8859-8',
		'visual' => 'ISO-8859-8',
		'iso_8859-8:1988' => 'ISO-8859-8',
		'iso-ir-138' => 'ISO-8859-8',
		'csisolatinhebrew' => 'ISO-8859-8',
		'csiso88598i' => 'ISO-8859-8-I',
		'iso-8859-8i' => 'ISO-8859-8-I',
		'logical' => 'ISO-8859-8-I',
		'csiso88598e' => 'ISO-8859-8-E',
		'latin5' => 'ISO-8859-9',
		'iso_8859-9' => 'ISO-8859-9',
		'iso_8859-9:1989' => 'ISO-8859-9',
		'iso-ir-148' => 'ISO-8859-9',
		'l5' => 'ISO-8859-9',
		'csisolatin5' => 'ISO-8859-9',
		'unicode-1-1-utf-8' => 'UTF-8',
		'utf8' => 'UTF-8',
		'x-sjis' => 'Shift_JIS',
		'shift-jis' => 'Shift_JIS',
		'ms_kanji' => 'Shift_JIS',
		'csshiftjis' => 'Shift_JIS',
		'windows-31j' => 'Shift_JIS',
		'cp932' => 'Shift_JIS',
		'sjis' => 'Shift_JIS',
		'cseucpkdfmtjapanese' => 'EUC-JP',
		'x-euc-jp' => 'EUC-JP',
		'csiso2022jp' => 'ISO-2022-JP',
		'iso-2022-jp-2' => 'ISO-2022-JP',
		'csiso2022jp2' => 'ISO-2022-JP',
		'csbig5' => 'Big5',
		'cn-big5' => 'Big5',
		'x-x-big5' => 'Big5',
		'zh_tw-big5' => 'Big5',
		'cseuckr' => 'EUC-KR',
		'ks_c_5601-1987' => 'EUC-KR',
		'iso-ir-149' => 'EUC-KR',
		'ks_c_5601-1989' => 'EUC-KR',
		'ksc_5601' => 'EUC-KR',
		'ksc5601' => 'EUC-KR',
		'korean' => 'EUC-KR',
		'csksc56011987' => 'EUC-KR',
		'5601' => 'EUC-KR',
		'windows-949' => 'EUC-KR',
		'gb_2312-80' => 'GB2312',
		'iso-ir-58' => 'GB2312',
		'chinese' => 'GB2312',
		'csiso58gb231280' => 'GB2312',
		'csgb2312' => 'GB2312',
		'zh_cn.euc' => 'GB2312',
		'gb_2312' => 'GB2312',
		'x-cp1250' => 'windows-1250',
		'x-cp1251' => 'windows-1251',
		'x-cp1252' => 'windows-1252',
		'x-cp1253' => 'windows-1253',
		'x-cp1254' => 'windows-1254',
		'x-cp1255' => 'windows-1255',
		'x-cp1256' => 'windows-1256',
		'x-cp1257' => 'windows-1257',
		'x-cp1258' => 'windows-1258',
		'windows-874' => 'windows-874',
		'ibm874' => 'windows-874',
		'dos-874' => 'windows-874',
		'macintosh' => 'macintosh',
		'x-mac-roman' => 'macintosh',
		'mac' => 'macintosh',
		'csmacintosh' => 'macintosh',
		'cp866' => 'IBM866',
		'cp-866' => 'IBM866',
		'866' => 'IBM866',
		'csibm866' => 'IBM866',
		'cp850' => 'IBM850',
		'850' => 'IBM850',
		'csibm850' => 'IBM850',
		'cp852' => 'IBM852',
		'852' => 'IBM852',
		'csibm852' => 'IBM852',
		'cp855' => 'IBM855',
		'855' => 'IBM855',
		'csibm855' => 'IBM855',
		'cp857' => 'IBM857',
		'857' => 'IBM857',
		'csibm857' => 'IBM857',
		'cp862' => 'IBM862',
		'862' => 'IBM862',
		'csibm862' => 'IBM862',
		'cp864' => 'IBM864',
		'864' => 'IBM864',
		'csibm864' => 'IBM864',
		'ibm-864' => 'IBM864',
		't.61' => 'T.61-8bit',
		'iso-ir-103' => 'T.61-8bit',
		'csiso103t618bit' => 'T.61-8bit',
		'x-unicode-2-0-utf-7' => 'UTF-7',
		'unicode-2-0-utf-7' => 'UTF-7',
		'unicode-1-1-utf-7' => 'UTF-7',
		'csunicode11utf7' => 'UTF-7',
		'csunicode' => 'UTF-16BE',
		'csunicode11' => 'UTF-16BE',
		'iso-10646-ucs-basic' => 'UTF-16BE',
		'csunicodeascii' => 'UTF-16BE',
		'iso-10646-unicode-latin1' => 'UTF-16BE',
		'csunicodelatin1' => 'UTF-16BE',
		'iso-10646' => 'UTF-16BE',
		'iso-10646-j-1' => 'UTF-16BE',
		'latin6' => 'ISO-8859-10',
		'iso-ir-157' => 'ISO-8859-10',
		'l6' => 'ISO-8859-10',
		'csisolatin6' => 'ISO-8859-10',
		'iso_8859-15' => 'ISO-8859-15',
		'csisolatin9' => 'ISO-8859-15',
		'l9' => 'ISO-8859-15',
		'ecma-cyrillic' => 'ISO-IR-111',
		'csiso111ecmacyrillic' => 'ISO-IR-111',
		'csiso2022kr' => 'ISO-2022-KR',
		'csviscii' => 'VISCII',
		'zh_tw-euc' => 'x-euc-tw',
		'iso88591' => 'ISO-8859-1',
		'iso88592' => 'ISO-8859-2',
		'iso88593' => 'ISO-8859-3',
		'iso88594' => 'ISO-8859-4',
		'iso88595' => 'ISO-8859-5',
		'iso88596' => 'ISO-8859-6',
		'iso88597' => 'ISO-8859-7',
		'iso88598' => 'ISO-8859-8',
		'iso88599' => 'ISO-8859-9',
		'iso885910' => 'ISO-8859-10',
		'iso885911' => 'ISO-8859-11',
		'iso885912' => 'ISO-8859-12',
		'iso885913' => 'ISO-8859-13',
		'iso885914' => 'ISO-8859-14',
		'iso885915' => 'ISO-8859-15',
		'tis620' => 'TIS-620',
		'cp1250' => 'windows-1250',
		'cp1251' => 'windows-1251',
		'cp1252' => 'windows-1252',
		'cp1253' => 'windows-1253',
		'cp1254' => 'windows-1254',
		'cp1255' => 'windows-1255',
		'cp1256' => 'windows-1256',
		'cp1257' => 'windows-1257',
		'cp1258' => 'windows-1258',
		'x-gbk' => 'gbk',
		'windows-936' => 'gbk',
		'ansi-1251' => 'windows-1251'
	);


	private static function convertToUTF8($str, $fromCharset) {
		$fromCharset = strtolower($fromCharset);

		if(isset(self::$charsetAliases[$fromCharset])) {
			$fromCharset = strtolower(self::$charsetAliases[$fromCharset]);
		}

		$toCharset = 'UTF-8';
		
		if ($fromCharset == $toCharset) {
			// cleanup invalid chars
			return mb_convert_encoding($str, 'UTF-8', 'UTF-8');
		}
		try {
			if(in_array($fromCharset, array_map("strtolower", mb_list_encodings()))) {
				$str = mb_convert_encoding($str, 'UTF-8', $fromCharset);			
			} else
			{
				$str = iconv($fromCharset, 'UTF-8//TRANSLIT//IGNORE', $str);
			}
		}catch (Throwable $e) {
			App::get()->debug("Could not convert from ".$fromCharset." to UTF8 ".$e->getMessage());
		}
		
		return $str;
	}
	
	

	/**
	 * Check if string has UTF8 characters
	 * 
	 * @param string $str
	 * @return boolean
	 */
	public static function isUtf8(string $str): bool
	{
		return strlen($str) != mb_strlen($str);
	}

  /**
   * Replace a string within a string once.
   *
   * @param string $search
   * @param string $replace
   * @param string $subject
   * @param bool $found Pass this to check if an occurence was replaced or not
   * @return string
   */
	public static function replaceOnce(string $search, string $replace, string $subject, bool &$found = false): string
	{
		$firstChar = strpos($subject, $search);
		if ($firstChar !== false) {
			$found = true;
			$beforeStr = substr($subject, 0, $firstChar);
			$afterStr = substr($subject, $firstChar + strlen($search));
			return $beforeStr . $replace . $afterStr;
		} else {
			$found = false;
			return $subject;
		}
	}

	/**
	 * Cut's off a string if it exceeds a given length
	 *
	 * @param ?string $str The string to chop
	 * @param int $maxLength The maximum number of characters in the string
	 * @param bool $cutWholeWords
	 * @param string $append
	 * @return string
	 */
	public static function cutString(?string $str, int $maxLength, bool $cutWholeWords = true, string $append = '...'): string
	{
		if(!isset($str)) {
			return "";
		}

		if (strlen($str) <= $maxLength) {
			return $str;
		}
		
		$substrFunc = function_exists('mb_substr') ? 'mb_substr' : 'substr';

		$maxLength -= strlen($append);

		$temp = $substrFunc($str, 0, $maxLength);

		if ($cutWholeWords) {
			if (($pos = strrpos($temp, ' '))) {
				return $substrFunc($temp, 0, $pos) . $append;
			} else {
				return $substrFunc($str, 0, $maxLength) . $append;
			}
		} else {
			return $temp . $append;
		}
		
	}


  /**
   * Convert plain text to HTML
   *
   * All text is escaped. URLs and e-mail addresses become links when $convertLinks is true.
   *
   * @param string $text Plain text string
   * @param bool $convertLinks Whether to convert URLs to links
   * @param string|null $linkClass CSS class for the links
   * @return string
   */
	public static function textToHtml(string $text, $convertLinks = true, ?string $linkClass = null): string
	{
		// Links are matched in the raw text, because escaping first breaks addresses like <mschering@intermesh.nl>.
		// The text around them and the links themselves are escaped separately, so no part of the text can become markup.
		$html = '';
		$pos = 0;

		if ($convertLinks && preg_match_all(
				"/\b(https?:\/\/[\pL0-9.&\-\/@#;`~=%?:_+,)(]+)\b|\b([\pL0-9._\-]+@[\pL0-9.\-_]+\.[a-z]{2,4})(?=\s|$)/ui",
				$text,
				$matches,
				PREG_SET_ORDER | PREG_OFFSET_CAPTURE
			)) {
			$classAttr = isset($linkClass) ? ' class="' . self::escapeHtml($linkClass) . '"' : '';
			foreach ($matches as $match) {
				[$link, $offset] = $match[0];
				$html .= self::escapeHtml(substr($text, $pos, $offset - $pos));
				$escapedLink = self::escapeHtml($link);
				if (isset($match[2]) && $match[2][1] > -1) {
					$html .= '<a href="mailto:' . $escapedLink . '"' . $classAttr . '>' . $escapedLink . '</a>';
				} else {
					$html .= '<a href="' . $escapedLink . '" target="_blank"' . $classAttr . '>' . $escapedLink . '</a>';
				}
				$pos = $offset + strlen($link);
			}
		}
		$html .= self::escapeHtml(substr($text, $pos));

		//replace repeating spaces with &nbsp;. Links don't contain spaces.
		$html = str_replace('  ', '&nbsp;&nbsp;', $html);

		return nl2br(trim($html));
	}

	private static function escapeHtml(string $text): string
	{
		return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
	}
	
	/**
	 * Convert HTML to plain text
	 * 
	 * @param string $html
	 * @return string
	 */
	public static function htmlToText(string $html): string
	{
		
		//normalize html and remove line breaks
		$html = StringUtil::normalizeCrlf($html);
		
		$html = new Html2Text($html, ['width' => 0]);
		
		return trim($html->getText());
	}

	/**
	 * Detect known XSS attacks.
	 *
	 * @param string $string
	 * @param bool|null $withStyle
	 * @return bool
	 * @throws Exception 
	 */
	public static function detectXSS(string $string, ?bool $withStyle = false): bool
	{
		if($withStyle) {
			// remove GO injected style. It's at the start, see sanitizeHtml(). Only up to the first end tag so a copy of
			// the opening tag in the content can't hide what comes after it.
			$string = preg_replace('/^<style id="groupoffice-extracted-style">.*?<\/style>/usi', '', $string, 1);
		}
// Keep a copy of the original string before cleaning up
		$orig = $string;

// URL decode
		$string = urldecode($string);

// Convert Hexadecimals
		$string = preg_replace_callback('!(&#|\\\)[xX]([0-9a-fA-F]+);?!', function ($matches) {
			// hexdec() returns a float when the number is too large for an integer. Browsers show U+FFFD for invalid code
			// points. Don't use chr(): it makes invalid UTF-8 of non ASCII characters, and then the patterns with /u never match.
			$codePoint = hexdec($matches[2]);
			$char = is_int($codePoint) ? mb_chr($codePoint, 'UTF-8') : false;
			return $char === false ? "\u{FFFD}" : $char;
		}, $string);

// Clean up entities
		$string = preg_replace('!(&#+[0-9]+)!', '$1;', $string);

// Decode entities not needed because they won't be decoded for display.
		$string = html_entity_decode($string, ENT_QUOTES|ENT_HTML5, 'UTF-8');

// Strip whitespace characters
		$string = preg_replace('!\s!', '', $string);

		$tags = 'applet|meta|xml|blink|link\s|script|embed|object|iframe|frame|frameset|ilayer|layer|bgsound|title|base';

		if($withStyle) {
			$tags .= '|style';
		}


// Set the patterns we'll test against
		$patterns = array(
// Match any attribute starting with "on" or xmlns
			'#(<[^>]+[\x00-\x20\"\'\/])(on|xmlns)[a-z]+\s*=[^>]*>?#iUu',
//			'#(<[^>]+[\s])(on|xmlns)[^>]*>?#iUu',
// Match javascript:, livescript:, vbscript: and mocha: protocols
			'!((java|live|vb)script|mocha):(\w)*!iUu',
			'#-moz-binding[\x00-\x20]*:#u',
// Match style attributes
			'#(<[^>]*+[\x00-\x20\"\'\/])*style=[^>]*(expression|behavior)[^>]*>?#iUu',
// Match unneeded tags
			'#</*('.$tags .')[^>]*>?#i'
		);

		foreach ($patterns as $pattern) {
// Test both the original string and clean string
			if (preg_match($pattern, $string, $matches) || preg_match($pattern, $orig, $matches)) {
				go()->debug("XSS detected: ");
				go()->debug($pattern);
				go()->debug($matches);
				return true;
			}
		}

		// The patterns can't see everything. For example, they can't see an event handler after a ">" in a quoted
		// attribute value, like <img alt=">" onerror=...>. Parse the HTML like a browser to find those.
		if (self::containsActiveContent($orig, (bool) $withStyle)) {
			go()->debug("XSS detected by parsing the HTML");
			return true;
		}

		return false;
	}

	/**
	 * Check the length of a string. Works with UTF8 too.
	 * 
	 * @param string $str
	 * @return int 
	 */
	public static function length(string $str): int
	{
		return mb_strlen($str, 'UTF-8');
	}

  /**
   * Turn string with underscores into lowerCamelCase
   *
   * eg. message_id or message-id will become messageId
   *
   * @param string $str
   * @return string
   */
	public static function lowerCamelCasify(string $str): string
	{
		
		$str = str_replace('-','_', strtolower($str));		
		$parts = explode('_', $str);		
		$str = array_shift($parts);		
		$str .= implode('', array_map('ucfirst', $parts));
		
		return $str;		
	}


  /**
   * Turn string with underscores into UpperCamelCase
   *
   * eg. message_id or message-id will become MessageId
   *
   * @param string $str
   * @return string
   */
	public static function upperCamelCasify(string $str): string
	{
		$str = str_replace('-','_', strtolower($str));		
		$parts = explode('_', $str);
		return implode('', array_map('ucfirst', $parts));
	}
	
	/**
	 * Explode a search expression in to tokens
	 * 
	 * For example:
	 * 
	 * $expression = "apple bear \"Tom Cruise\" or 'Mickey Mouse' another word";
	 * 
	 * $tokens = StringUtil::explodeSearchExpression($expression);
	 * 
	 * The result will be:
	 * Array
	 * (
	 *     [0] => apple
	 *     [1] => bear
	 *     [2] => Tom Cruise
	 *     [3] => or
	 *     [4] => Mickey Mouse
	 *     [5] => another
	 *     [6] => word
	 * )
	 * 
	 * 1. Accepted delimiters: white spaces (space, tab, new line etc.) and commas.
	 * 
	 * 2. You can use either simple (') or double (") quotes for expressions which contains more than one word.
	 * 
	 * @param string $expression
	 * @return string[]
	 */
	public static function explodeSearchExpression(string $expression): array
	{
		return preg_split("/[\s,]*\\\"([^\\\"]+)\\\"[\s,]*|" . "[\s,]*'([^']+)'[\s,]*|" . "[\s,]+/", $expression, 0, PREG_SPLIT_NO_EMPTY | PREG_SPLIT_DELIM_CAPTURE);
	}
	
	
	public static function debugUTF8($str): string
	{
		$ord = "";
		for ( $pos=0, $l = strlen($str); $pos < $l; $pos ++ ) {
		 $byte = substr($str, $pos);
		 $ord .= " U+" . ord($byte);
		}
		
		return $ord;
	}

  /**
   * Generate random string
   *
   * @param int $length
   * @return string
   * @throws Exception
   */
	public static function random(int $length): string
	{
		return bin2hex(random_bytes($length));
	}

	/**
	 * Converts to ASCII.
	 * @param  string $str  UTF-8 encoding
	 * @return string  ASCII
	 *
	 * @see https://3v4l.org/CiH8j
	 */
	public static function toAscii($str): string
	{
		static $transliterator = null;
		if ($transliterator === null && class_exists('Transliterator', false)) {
			$transliterator = Transliterator::create('Any-Latin; Latin-ASCII');
		}

		$str = preg_replace('#[^\x09\x0A\x0D\x20-\x7E\xA0-\x{2FF}\x{370}-\x{10FFFF}]#u', '', $str);
		$str = strtr($str, '`\'"^~?', "\x01\x02\x03\x04\x05\x06");
		$str = str_replace(
			["\xE2\x80\x9E", "\xE2\x80\x9C", "\xE2\x80\x9D", "\xE2\x80\x9A", "\xE2\x80\x98", "\xE2\x80\x99", "\xC2\xB0"],
			["\x03", "\x03", "\x03", "\x02", "\x02", "\x02", "\x04"], $str
		);
		if ($transliterator !== null) {
			$str = $transliterator->transliterate($str);
		}
		if (ICONV_IMPL === 'glibc') {
			$str = str_replace(
				["\xC2\xBB", "\xC2\xAB", "\xE2\x80\xA6", "\xE2\x84\xA2", "\xC2\xA9", "\xC2\xAE"],
				['>>', '<<', '...', 'TM', '(c)', '(R)'], $str
			);
			$str = iconv('UTF-8', 'WINDOWS-1250//TRANSLIT//IGNORE', $str);
			$str = strtr($str, "\xa5\xa3\xbc\x8c\xa7\x8a\xaa\x8d\x8f\x8e\xaf\xb9\xb3\xbe\x9c\x9a\xba\x9d\x9f\x9e"
				. "\xbf\xc0\xc1\xc2\xc3\xc4\xc5\xc6\xc7\xc8\xc9\xca\xcb\xcc\xcd\xce\xcf\xd0\xd1\xd2\xd3"
				. "\xd4\xd5\xd6\xd7\xd8\xd9\xda\xdb\xdc\xdd\xde\xdf\xe0\xe1\xe2\xe3\xe4\xe5\xe6\xe7\xe8"
				. "\xe9\xea\xeb\xec\xed\xee\xef\xf0\xf1\xf2\xf3\xf4\xf5\xf6\xf8\xf9\xfa\xfb\xfc\xfd\xfe"
				. "\x96\xa0\x8b\x97\x9b\xa6\xad\xb7",
				'ALLSSSSTZZZallssstzzzRAAAALCCCEEEEIIDDNNOOOOxRUUUUYTsraaaalccceeeeiiddnnooooruuuuyt- <->|-.');
			$str = preg_replace('#[^\x00-\x7F]++#', '', $str);
		} else {
			$str = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str);
		}
		$str = str_replace(['`', "'", '"', '^', '~', '?'], '', $str);
		return strtr($str, "\x01\x02\x03\x04\x05\x06", '`\'"^~?');
	}


	/**
	 * Split text by non word characters to get useful search keywords.
	 *
	 * @param ?string $text
	 * @param bool $forSave Split differently on save then when searching
	 *
	 * Case "Jansen-Pietersen"
	 *
	 * For save store:
	 * - Jansen-Pietersen
	 * - Jansen
	 * - Pietersen
	 *
	 * On search do:
	 * - Jansen-Pietersen"%
	 *
	 * @return string[]
	 */
	public static function splitTextKeywords(?string $text, bool $forSave = true): array
	{

		if(empty($text)) {
			return [];
		}

		//remove all characters we don't care about
		$text = preg_replace('/[^\w\-_+\\\\\/\s:@,;.]/u', '', mb_strtolower($text));

		// TODO transliterate to ascii so utf8 chars can be found with their ascii
		// counterparts too ??? (NFKD)

		// FNV-1a hash?
		//
//		$text = StringUtil::toAscii($text);

		//split on white space
		$keywords = mb_split("[\s,;/\\\\]+", $text);

		if($forSave) {
			// Add words separated too when they are joined with -, /, \ or _. eg. Jansen-Pietersen or test/foo
			// so they can be found with Jansen-Pietersen but also with Pietersen
			$secondPassKeywords = [];
			foreach ($keywords as $keyword) {
				// handle email differently. We want info@group-office.com split in
				// info and group-office.com. With names like Jansen-Pietersen we want
				// Jansen and Pietersen.
				$emailParts = explode('@', $keyword);
				if (count($emailParts) === 2) {
					foreach ($emailParts as $emailPart) {
						//also split domains on . and words on -,\,/ for searching
						$split = mb_split('[_\-\\\\\/.]', $emailPart);
						$secondPassKeywords = array_merge($secondPassKeywords, $split);
					}
				} elseif (strpos($keyword, '-') > 0 || strpos($keyword, '_') > 0) {
					// Split strings with a dash or underscore anyway, e.g. as in double surnames or
					// file names like CV_John_Smith.pdf
					$split = mb_split('[\-_]', $keyword);
					$secondPassKeywords = array_merge($secondPassKeywords, $split);
				}
			}

			$keywords = array_merge($keywords, $secondPassKeywords);
		}

		//remove empty stuff.
		return array_filter($keywords, function($keyword) {
			$word = preg_replace("/[^\w]/u", "", $keyword);
			return !empty($word);
		});


	}

	// todo:
//	private function normalizeToken(string $input): string
//	{
//		// 1. NFKD: decompose to base + combining marks, fold compatibility variants
//		$normalized = Normalizer::normalize($input, Normalizer::FORM_KD);
//		if ($normalized === false) {
//			// normalize() returns false on invalid UTF-8 input
//			$normalized = $input;
//		}
//
//		// 2. Strip combining marks (Unicode category Mn = "Mark, nonspacing")
//		//    These are what NFKD split OFF the base characters (accents, diacritics)
//		$normalized = preg_replace('/\p{Mn}/u', '', $normalized);
//
//		// 3. Strip zero-width characters that don't get caught by \p{Mn}
//		//    ZWSP, ZWNJ, ZWJ, BOM/ZWNBSP
//		$normalized = preg_replace('/[\x{200B}\x{200C}\x{200D}\x{FEFF}]/u', '', $normalized);
//
//		// 4. Case-fold. mb_strtolower is close enough for practical purposes;
//		//    true Unicode case-folding (mb_convert_case with MB_CASE_FOLD) is stricter
//		$normalized = mb_convert_case($normalized, MB_CASE_FOLD, 'UTF-8');
//
//		return $normalized;
//	}


	/**
	 * Filter out words that are already in the beginning of other words.
	 *
	 * We search for:
	 *
	 * where word like 'foo%'
	 *
	 * So if we store a word 'foobar' we don't need to store 'foo' as 'foobar'
	 * will already cover that.
	 *
	 * @param array $keywords
	 * @return array
	 */
	public static function filterRedundantSearchWords(array $keywords) : array {
		$keywords = array_unique($keywords);

		return array_values(array_filter($keywords, function($word) use ($keywords) {
			foreach($keywords as $keyword) {
				//don't check the same
				if($keyword === $word) {
					continue;
				}

				if(mb_strpos($keyword, $word) === 0) {
					return false;
				}
			}
			return true;
		}));
	}

	/**
	 * Split numbers into multipe partials so we can match them using an index
	 * eg.
	 *
	 * ticket no
	 *
	 * 2002-12341234
	 *
	 * Will be found on:
	 *
	 * 002-12341234
	 * 02-12341234
	 * 2-12341234
	 * -12341234
	 * 12341234
	 * 2341234
	 * 341234
	 * 41234
	 * 1234
	 * 234
	 *
	 * this is faster then searching for
	 *
	 * %234 because it can't use an index
	 *
	 *
	 * TODO: store/search it reversed and normal
	 *
	 * @param string|int|null $number
	 * @param int $minSearchLength
	 * @return string[]
	 */
	public static function numberToKeywords($number, int $minSearchLength = 3): array
	{
		if(!isset($number)) {
			return [];
		}
		$keywords = [$number];

		while (strlen($number) > $minSearchLength) {
			$number = substr($number, 1);
			$keywords[] = $number;
		}

		return $keywords;

	}

	/**
	 * Convert Dangerous HTML to safe HTML for display inside of Group-Office
	 *
	 * This also removes everything outside the body and replaces mailto links
	 *
	 * @todo do this all client side in the next email module. Using DomParser api?
	 * @param	string $html Plain text string
	 * @access public
	 * @return string HTML formatted string
	 */
	public static function sanitizeHtml(string $html, bool $preserveHtmlStyle = true): string
	{
		//needed for very large strings when data is embedded in the html with an img tag
		ini_set('pcre.backtrack_limit',  3000000 );


		//remove strange white spaces and attributes in end tags first
		//sometimes things like this happen <style> </ style >. Browsers also end an element at </style x> or </style/>.
		$html = preg_replace("'</[\s]*([\w]*)(?:[\s/][^>]*)?>'u","</$1>", $html);

		// extract style before removing comments because sometimes style is wrapped in a comment
		// <style><!-- body{} --></style>
		if($preserveHtmlStyle) {
			$prefix =  uniqid();
			$html = $html ?? "";
			$styles = self::extractStyles($html, $prefix);
		}

		// remove comments because they might interfere. Some commands  in style tags may be improperly formatted
		// because the user appears to paste from Word
		$html = preg_replace(["'<style[^>]*>[\s]*<!--'u", "'-->[\s*]</style>'u"], ['<style>','</style>'], $html);
		$html = preg_replace("'<!--.*-->'Uusi", "", $html);
		$html = preg_replace('!/\*.*?\*/!s', '', $html);

		$to_removed_array = array (
			"'<!DOCTYPE[^>]*>'usi",
			"'<html[^>]*>'usi",
			"'</html>'usi",
			"'<body[^>]*>'usi",
			"'</body>'usi",
			"'<meta[^>]*>'usi",
			"'<link\s[^>]*>'usi",
			"'<title[^>]*>.*?</title>'usi",
//		"'<head[^>]*>.*?</head>'usi", //Amazon had body inside the head !?
			"'<head[^>]*>'usi",
			"'</head[^>]*>'usi",
			"'<base[^>]*>'usi",
			"'<meta[^>]*>'usi",
			"'<bgsound[^>]*>'usi",

			/* MS Word junk */
			"'<xml[^>]*>.*?</xml>'usi",
			"'<\/?o:[^>]*>'usi",
			"'<\/?v:[^>]*>'usi",
			"'<\/?st1:[^>]*>'usi",
			"'<\?xml[^>]*>'usi",

			"'<style[^>]*>.*?</style>'usi",
			"'<script[^>]*>.*?</script>'usi",
			"'<iframe[^>]*>.*?</iframe>'usi",
			"'<object[^>]*>.*?</object>'usi",
			"'<embed[^>]*>.*?</embed>'usi",
			"'<applet[^>]*>.*?</applet>'usi",
			"'<form[^>]*>'usi",
			//"'<input[^>]*>'usi",
			//"'<select[^>]*>.*?</select>'usi",
			//"'<textarea[^>]*>.*?</textarea>'usi",
			"'</form>'usi",

		);

//		 $html = "<div onclick=\"yo\" online='1' test='onclick' onclick=\"yo\"></div>\n\n\n" . $html;

		$html = preg_replace($to_removed_array, '', $html);
		//Remove any attribute starting with "on" or xmlns. Had to do this always because many mails contain weird tags like online="1".
		//These were detected as xss attacks by detectXSS().

//		$regex = '#(<[^>\s]*)\s(?:on|xmlns)[^>\s]+#iu';
//		preg_match_all($regex, $html, $matched_tags, PREG_SET_ORDER);
//		preg_replace($regex, '$1', $html);

		// Remove event handlers like onerror, javascript: URLs etc. This parses the HTML, because regular expressions can
		// be fooled. For example by <svg/onload=...> or by a ">" in a quoted attribute value.
		$html = self::removeActiveContent($html);


		//remove high z-indexes
		$matched_tags = array();
		preg_match_all( "/(z-index)[\s]*:[\s]*([0-9]+)[\s]*/u", $html, $matched_tags, PREG_SET_ORDER );
		foreach ($matched_tags as $tag) {
			if ($tag[2]>8000) {
				$html = str_replace($tag[0],'z-index:8000',$html);
			}
		}



		if(!empty($styles)) {
			$styles = self::escapeStyleContent($styles);

			if(str_contains($styles, $prefix)) {
				$html = '<style id="groupoffice-extracted-style">' . $styles . '</style><div class="groupoffice-msg-' . $prefix . '">' . $html . '</div>';
			} else {
				$html = '<style id="groupoffice-extracted-style">' . $styles . '</style>' . $html;
			}
		} else if($preserveHtmlStyle) {
//			$html = trim($html);
//			if(substr($html,0, 17) !== '<div class="msg">') {
//				$html = '<div class="msg">'. $html .'</div>';
//			}
		}

		return $html;
	}

	/**
	 * Elements that are removed with their content by removeActiveContent(). SVG and MathML are removed because their
	 * content is parsed differently by browsers, which can bring back removed scripts.
	 */
	const ACTIVE_CONTENT_ELEMENTS = ['script', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet', 'base', 'svg',
		'math', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext', 'template', 'meta', 'link'];

	/**
	 * Elements whose content browsers read as text, while libxml parses elements in it
	 */
	const RCDATA_ELEMENTS = ['textarea', 'title'];

	/**
	 * Attributes that may contain a URL
	 */
	const URL_ATTRIBUTES = ['href', 'src', 'action', 'formaction', 'background', 'lowsrc', 'dynsrc', 'data', 'poster',
		'srcset', 'cite', 'longdesc', 'usemap', 'xlink:href'];

	/**
	 * Remove everything from HTML that can run scripts: script elements, event handler attributes like onerror,
	 * javascript: URLs and CSS expressions.
	 *
	 * The HTML is parsed with DOMDocument and written again, so all attributes are properly quoted. Regular expressions
	 * can't do this safely. For example in <img alt=">" onerror=...> the first ">" is part of the attribute value.
	 *
	 * @param string $html
	 * @return string
	 */
	public static function removeActiveContent(string $html): string
	{
		if (trim($html) === '') {
			return $html;
		}

		$root = self::parseHtmlFragment($html);
		if (!$root) {
			// Can't be parsed. Don't return something that wasn't checked.
			return htmlspecialchars($html, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}

		self::walkActiveContent($root, true);

		$result = '';
		foreach ($root->childNodes as $child) {
			$result .= $root->ownerDocument->saveHTML($child);
		}
		return $result;
	}

	/**
	 * Check if HTML contains something that can run scripts: script elements, event handler attributes like onerror,
	 * javascript: URLs and CSS expressions. It finds what removeActiveContent() removes.
	 *
	 * The HTML is parsed with DOMDocument, so it isn't fooled by a ">" in a quoted attribute value like regular
	 * expressions are.
	 *
	 * @param string $html
	 * @param bool $withStyle Also count <style> elements as active content
	 * @return bool
	 */
	public static function containsActiveContent(string $html, bool $withStyle = false): bool
	{
		if (trim($html) === '') {
			return false;
		}

		$root = self::parseHtmlFragment($html);
		if (!$root) {
			// Can't be parsed, so it can't be checked
			return true;
		}

		return self::walkActiveContent($root, false, $withStyle);
	}

	/**
	 * Parse an HTML fragment and return the element that holds it
	 */
	private static function parseHtmlFragment(string $html): ?\DOMElement
	{
		// Word and Outlook write "downlevel-revealed" conditional markers like <![if !supportLists]> ... <![endif]>.
		// Browsers ignore the markers and show what's between them, but libxml reads them as text. Remove them before
		// parsing, so what they join is checked as well. #1641
		$html = preg_replace('/<!\[(?:if\b[^\]>]*|endif)\]>/i', '', $html) ?? $html;

		$doc = new \DOMDocument();
		$useErrors = libxml_use_internal_errors(true);
		// The XML declaration makes libxml read the HTML as UTF-8. The wrapper element gives one root to read back.
		$loaded = $doc->loadHTML('<?xml encoding="UTF-8"><div id="go-active-content-root">' . $html . '</div>',
			LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET | LIBXML_PARSEHUGE);
		libxml_clear_errors();
		libxml_use_internal_errors($useErrors);

		$root = $loaded ? $doc->getElementById('go-active-content-root') : null;

		// A stray </div> in the HTML closes the wrapper element, and what follows ends up next to it. Move that back, so it's
		// checked as well and doesn't get lost.
		while ($root?->nextSibling) {
			$root->appendChild($root->nextSibling);
		}

		return $root;
	}

	/**
	 * Find active content in the parsed HTML
	 *
	 * @param \DOMElement $root
	 * @param bool $remove Remove the active content. When false it stops at the first that is found.
	 * @param bool $withStyle Count <style> elements as active content
	 * @return bool True if active content was found
	 */
	private static function walkActiveContent(\DOMElement $root, bool $remove, bool $withStyle = false): bool
	{
		$xpath = new \DOMXPath($root->ownerDocument);
		$found = false;

		if ($remove) {
			// Comments can contain conditional comments for old browsers
			foreach (iterator_to_array($xpath->query('//comment()', $root)) as $comment) {
				$comment->parentNode->removeChild($comment);
			}
		}

		foreach (iterator_to_array($xpath->query('.//*', $root)) as $element) {
			/** @var \DOMElement $element */
			if (!$element->parentNode) {
				continue; // inside an element that was removed
			}

			$elementName = strtolower($element->localName ?? $element->nodeName);
			if (in_array($elementName, self::ACTIVE_CONTENT_ELEMENTS) || ($withStyle && $elementName === 'style')) {
				if (!$remove) {
					return true;
				}
				$found = true;
				$element->parentNode->removeChild($element);
				continue;
			}

			if ($remove && $elementName === 'style') {
				$element->textContent = self::escapeStyleContent($element->textContent);
			}

			// Browsers read the content of these elements as text, but libxml parses the elements in it. When that is
			// written back, an attribute value can end the element in the browser and the rest becomes HTML, eg.
			// <textarea><p title="&{</textarea><img onerror=...>}">. Keep only the text, like the browser shows it.
			if (in_array($elementName, self::RCDATA_ELEMENTS) && $xpath->query('*', $element)->length > 0) {
				if (!$remove) {
					return true;
				}
				$found = true;
				$element->textContent = $element->textContent;
			}

			foreach (iterator_to_array($element->attributes) as $attribute) {
				/** @var \DOMAttr $attribute */
				$name = strtolower($attribute->nodeName);
				if (self::isActiveAttribute($name, $attribute->value)) {
					if (!$remove) {
						return true;
					}
					$found = true;
					$element->removeAttributeNode($attribute);
				}
			}
		}

		return $found;
	}

	/**
	 * Make CSS safe to put inside a <style> element.
	 *
	 * The browser ends a style element at the first "</style", also inside a CSS string or comment, and parses the
	 * rest as HTML. "<" isn't needed in CSS outside strings, so it's replaced with the CSS escape "\3c ", which is still
	 * "<" inside a CSS string.
	 *
	 * @param string $css
	 * @return string
	 */
	public static function escapeStyleContent(string $css): string
	{
		return str_replace('<', '\\3c ', $css);
	}

	private static function isActiveAttribute(string $name, string $value): bool
	{
		// Event handlers and namespaces
		if (str_starts_with($name, 'on') || str_starts_with($name, 'xmlns') || $name === 'formaction') {
			return true;
		}

		// The ExtJS client reads attributes like ext:qtip and ext:qtitle from every element in the page and shows their
		// value as HTML in a tooltip, so they would bring back what was removed from the HTML itself.
		if (str_starts_with($name, 'ext:')) {
			return true;
		}

		// libxml writes the HTML 4 script macro "&{...}" in an attribute value without escaping "<" and ">"
		if (str_contains($value, '&{') && preg_match('/[<>]/', $value)) {
			return true;
		}

		// Browsers ignore control characters and white space in the protocol, eg. "java\tscript:"
		$normalized = strtolower(preg_replace('/[\x00-\x20]+/', '', $value));

		if (in_array($name, self::URL_ATTRIBUTES) || str_contains($name, ':')) {
			if (preg_match('/(?:^|,)(?:java|vb|live)script:|^mocha:|^data:(?!image\/(?:png|gif|jpe?g|webp|bmp);)/', $normalized)) {
				return true;
			}
		}

		if ($name === 'style' && preg_match('/expression\(|javascript:|vbscript:|behavior:|-moz-binding/', $normalized)) {
			return true;
		}

		return false;
	}

	private static function extractStyles(string $html, string $prefixId): string
	{

		preg_match_all("'<style[^>]*>(.*?)</style>'usi", $html, $matches);
		$css = "";
		for($i = 0, $l = count($matches[0]); $i < $l; $i++) {

			//don't add the style added by group-office inline because it will double up.
			if(strstr($matches[0][$i], 'groupoffice-email-style')) {
				continue;
			}

			$tmpCss = $matches[1][$i];
			$tmpCss = preg_replace(["'<!--'", "'-->'"], "", $tmpCss);
			$css .= $tmpCss. "\n\n"; // $matches[1][$i]

		}

		$style = self::prefixCSSSelectors($css, '.groupoffice-msg-'.$prefixId);

		//apply body style on root element
		$bodyStyle = self::extractBodyStyle($html);
		if(!empty($bodyStyle)) {
			$style = '.groupoffice-msg-'.$prefixId . ' {' . $bodyStyle . "};\n";
		}

		return $style;
	}

	private static function prefixCSSSelectors(string $css, string $prefix): string
	{
		# Wipe all block comments
		$css = preg_replace('!/\*.*?\*/!s', '', $css);

		$parts = explode('}', $css);
		$keyframeStarted = false;
		$mediaQueryStarted = false;

		foreach($parts as $key => &$part) {
			$part = trim($part);
			if(empty($part)) {
				$keyframeStarted = false;
				continue;
			} else { # This else is also required
				$partDetails = explode('{', $part);

				if (strpos($part, 'keyframes') !== false) {
					$keyframeStarted = true;
					continue;
				}

				if($keyframeStarted) {
					continue;
				}

				if(substr_count($part, "{")==2) {
					$mediaQuery = $partDetails[0]."{";
					$partDetails[0] = $partDetails[1];
					$mediaQueryStarted = true;
				}

				$subParts = explode(',', $partDetails[0]);
				foreach($subParts as &$subPart) {
					if(trim($subPart)==="@font-face") {
						continue;
					} else {
						// check if not prefixed already when saving drafts multiple times for example.
						if(!str_contains($subPart, 'groupoffice-msg')) {
							$subPart = $prefix . ' ' . trim($subPart);
						}
					}
				}

				if(substr_count($part,"{")==2) {
					$part = $mediaQuery."\n".implode(', ', $subParts)."{".$partDetails[2];
				} elseif(empty($part[0]) && $mediaQueryStarted) {
					$mediaQueryStarted = false;
					// Shitty CSS. Looking at you, Outlook...
					if(count($partDetails) < 3) {
						continue;
					}

					$part = implode(', ', $subParts)."{".$partDetails[2]."}\n"; //finish media query
				} else {
					if(isset($partDetails[1])) {
						# Sometimes, without this check,
						# there is an error-notice, we don't need that..
						$part = implode(', ', $subParts)."{".$partDetails[1];
					}
				}

				unset($partDetails, $mediaQuery, $subParts); # Kill those three ..
			}
			unset($part); # Kill this one as well
		}

		# Finish with the whole new prefixed string/file in one line
		return(preg_replace('/\s+/',' ',implode("} ", $parts)));

	}

	private static function extractBodyStyle(string $html): string
	{
		$style = "";

		if(!preg_match("'<body [^>]*>'usi", $html, $matches)) {
			return $style;
		}

		try {
			$d = new \DOMDocument();
			$d->loadHTML("<html>" . $matches[0] . '</body></html>');
			$bodyEls = $d->getElementsByTagName('body');
			if(!$bodyEls->length) {
				return $style;
			}
			$bodyEl = $bodyEls->item(0);
		} catch (\Throwable $e) {
			ErrorHandler::logException($e);
			return $style;
		}

		if($bodyEl->hasAttribute("bgcolor")) {
			$style .= "background-color: " . $bodyEl->getAttribute("bgcolor").";";
		}

		if($bodyEl->hasAttribute("style")) {
			$style .= $bodyEl->getAttribute("style");
		}

		return $style;
	}


	public static function sanitizeHtmlEditor(?string $html): ?string {
		if(!isset($html)) {
			return null;
		}
		$html = preg_replace('#<(div|p)><br( /)?></\1>#', '<br>', $html);
//		$html = preg_replace('#<div>(.*)</div>#U', "$1", $html);
		$html = preg_replace("#<div>(<ol.*</ol>.*)</div>#", "$1", $html);

		return $html;
	}


	/**
	 * Format a number by using the user preferences
	 *
	 * @param ?float $number The number
	 * @param int $decimals Number of decimals to display
	 * @access public
	 * @return string
	 */
	public static function localizeNumber(?float $number = null, int $decimals = 2): string
	{
		if ($number === null) {
			return "";
		}
		$user = go()->getAuthState()->getUser(['thousandsSeparator', 'decimalSeparator']);

		$ts = $user ? $user->thousandsSeparator : go()->getConfig()['default_thousands_separator'];
		$ds = $user ? $user->decimalSeparator : GO()->getConfig()['default_decimal_separator'];

		return number_format(floatval($number), $decimals, $ds, $ts);
	}

	/**
	 * Convert a number formatted by using the user preferences to a number understood by PHP
	 *
	 * @param string $number The number
	 * @access public
	 * @return float|null|bool
	 */
	public static function unlocalizeNumber(string $number = "", string|null $decimalSeparator = null, string|null $thousandsSeparator = null)
	{
		if ($number == "") {
			return null;
		}

		if(!isset($decimalSeparator) || !isset($thousandsSeparator)) {
			$user = go()->getAuthState()->getUser(['thousandsSeparator', 'decimalSeparator']);
		}

		if(!isset($thousandsSeparator)) {
			$thousandsSeparator = $user ? $user->thousandsSeparator : go()->getConfig()['default_thousands_separator'];
		}
		if(!isset($decimalSeparator)) {
			$decimalSeparator = $user ? $user->decimalSeparator : go()->getConfig()['default_decimal_separator'];
		}

		$number = str_replace($thousandsSeparator, '', $number);
		$number = str_replace($decimalSeparator, '.', $number);

		if (!empty($number) && !is_numeric($number)) {
			return false;
		}

		return floatval($number);
	}

	/**
	 * Make a value safe for a CSV file that may be opened in a spreadsheet application
	 *
	 * Spreadsheet applications run text that starts with "=", "+", "-", "@", a tab or a carriage return as a
	 * formula (CSV injection), for example to open a link or start a program. Such text gets a "'" in front so it's
	 * shown as text. Numbers, also formatted ones like "-1.234,56", and phone numbers like "+31 (0)20 1234567" are
	 * kept as they are, because they can't call a function. Values that are not a string are returned unchanged.
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function escapeCsvFormula(mixed $value): mixed
	{
		if (!is_string($value) || $value === '' || strpbrk($value[0], "=+-@\t\r") === false) {
			return $value;
		}

		if (preg_match("/^[+-]?[0-9][0-9.,' ()\\/-]*$/", $value)) {
			return $value;
		}

		return "'" . $value;
	}

	/**
	 * Remove the "'" that {@see escapeCsvFormula()} added, so exported data can be imported again unchanged
	 *
	 * @param mixed $value
	 * @return mixed
	 */
	public static function unescapeCsvFormula(mixed $value): mixed
	{
		if (!is_string($value) || !str_starts_with($value, "'")) {
			return $value;
		}

		$unescaped = substr($value, 1);
		return self::escapeCsvFormula($unescaped) === $value ? $unescaped : $value;
	}

}
