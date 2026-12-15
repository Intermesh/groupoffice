<?php

namespace GO\Base\Mail;

use GO\Base\Mail\Exception\ImapConnectionLostException;
use GO\Base\Mail\Exception\ImapTimeLimitException;

abstract class ImapBase {

	var $max_read=false;

	var $imap_search_charsets = array(
					'UTF-8',
					'US-ASCII',
					'');

	var $imap_keywords = array(
					'ARRIVAL',    'DATE',    'FROM',      'SUBJECT',
					'CC',         'TO',      'SIZE',      'UNSEEN',
					'SEEN',       'FLAGGED', 'UNFLAGGED', 'ANSWERED',
					'UNANSWERED', 'DELETED', 'UNDELETED', 'TEXT',
					'ALL'
	);
	
	
	var $errors=array();

	/**
	 * The socket of the connection, or false when there is none
	 *
	 * @var resource|bool
	 */
	var $handle=false;

	/**
	 * The host name of the IMAP server
	 */
	var $server='';
	
	/*
	 * If we don't no the encoding of a filename header. Use the last charset found
	 * in a part. mb_detect_encoding doesn't work reliable.
	 */
	var $default_charset='';
	
	public $lastCommand = "";
	
	var $command_count=0;

	public static $debug = false;

	/**
	 * Seconds to wait for data from the server
	 */
	public int $timeout = 10;

	/**
	 * Seconds that the response to one command may take in total, or null for no limit
	 *
	 * Without a limit the read only stops when the server sends nothing for {@see $timeout} seconds. A server can keep
	 * a slow command going for minutes by sending progress lines, like Dovecot's "* OK Searched 20% of the mailbox"
	 * during a search in the text of all messages. When the limit passes, the connection is closed, because the server
	 * would send the rest of the reply as the answer to the next command.
	 */
	public ?int $responseTimeLimit = null;

	/**
	 * The microtime() at which the response that is being read must be complete, see {@see $responseTimeLimit}
	 */
	private ?float $responseDeadline = null;
	
	
	public function last_error($clear=true)
	{
		$count=count($this->errors);
		if($count) {
			return $clear ? array_pop($this->errors) : $this->errors[$count-1];
		} else {
			return false;
		}
	}

	public function clear_errors()
	{
		$this->errors=array();
	}


	function input_validate($val, $type)
	{
		$valid = false;
		switch ($type) {
			case 'search_str':
				if (preg_match("/^[^\r\n]+$/", $val)) {
					$valid = true;
				}
				break;
			case 'msg_part':
				if (preg_match("/^[\d\.]+$/", $val)) {
					$valid = true;
				}
				break;
			case 'charset':
				if (!$val || in_array(strtoupper($val), $this->imap_search_charsets)) {
					$valid = true;
				}
				break;
			case 'uid':
				if (preg_match("/^\d+$/", $val)) {
					$valid = true;
				}
				break;
			case 'uid_list':
				if (preg_match("/^(?:\d+:\d+|\*:\d+|\d+:\*|\d+)(?:,(?:\d+:\d+|\*:\d+|\d+:\*|\d+))*$/", $val)) {
					$valid = true;
				}
				break;
			case 'mailbox':
				if (preg_match("/^[^\r\n]+$/", $val)) {
					$valid = true;
				}
				break;
			case 'keyword':
				if (in_array(strtoupper($val), $this->imap_keywords)) {
					$valid = true;
				}
				break;
		}
		return $valid;
	}
	function clean($val, $type)
	{
		if (!$this->input_validate($val, $type)) {
			throw new \Exception("INVALID IMAP INPUT DETECTED: ".$type.': '.$val);
		}
	}


	/* break up a "line" response from imap. If we find
       a literal we read ahead on the stream and include it.
	*/
	function parse_line($line, $current_size, $max, $line_length)
	{
		$line = str_replace(')(', ') (', $line);
		$parts = array();
		$line_cont = false;
		while ($line) {
			$chunk = false;
			switch ($line[0]) {
				case "\r":
				case "\n":
					$line = false;
					break;
				case ' ':
					$line = substr($line, 1);
					break;
				case '*':
				case '[':
				case ']':
				case '(':
				case ')':
					$chunk = $line[0];
					$line = strlen($line) > 1 ? substr($line, 1) : '';
					break;
				case '"':
					if (preg_match("/^(\"[^\"\\\]*(?:\\\.[^\"\\\]*)*\")/", $line, $matches)) {
						$chunk = substr($matches[1], 1, -1);
					}
					$line = substr($line, strlen($chunk) + 2);
					break;
				case '{':
					$end = strpos($line, '}');
					if ($end !== false) {
						$literal_size  = substr($line, 1, ($end - 1));
					}
					$lit_result = $this->read_literal($literal_size, $max, $current_size, $line_length);
					$chunk = $lit_result[0];
					if ($lit_result[1]) {
						$line = str_replace(')', ' )', $lit_result[1]);
					}
					else {
						$line_cont = true;
						$line = false;
					}
					break;
				default:
					if (strpos($line, ' ') !== false) {
						$marker = strpos($line, ' ');
						$marker_adjust = $marker;
						$chunk = substr($line, 0, $marker);
						$char_check = substr($chunk, -1);
						$temp_chunk = $chunk;
						while ($temp_chunk && ($char_check == ')' || $char_check == ']')) {
							$marker_adjust--;
							$temp_chunk = substr($temp_chunk, 0, -1);
							$char_check = substr($temp_chunk, -1);
						}
						if ($marker_adjust != $marker) {
							$marker = $marker_adjust;
						}
						$chunk = substr($line, 0, $marker);
						$line = substr($line, strlen($chunk));
					} else {
						$chunk = trim($line);
						$line = false;
						$marker = strlen($chunk);
						$marker_adjust = $marker;
						$temp_chunk = trim($chunk);
						$char_check = substr($temp_chunk, -1);
						while ($temp_chunk && ($char_check == ')' || $char_check == ']')) {
							$marker_adjust--;
							$temp_chunk = substr($temp_chunk, 0, -1);
							$char_check = substr($temp_chunk, -1);
						}
						if ($marker_adjust != $marker) {
							$marker = $marker_adjust;
							$line = $chunk;
							$chunk = substr($line, 0, $marker);
							$line = substr($line, strlen($chunk));
						}
					}
					break;
			}
			if (is_string($chunk)) {
				$parts[] = $chunk;
			}
		}
		return array($line_cont, $parts);
	}
	/* Read literal found during parse_line().
	*/
	function read_literal($size, $max, $current, $line_length)
	{
		$left_over = false;
		$literal_data = $this->readLiteralLine($line_length, 0, $size);
		$current += strlen($literal_data);
		while (strlen($literal_data) < $size) {
			$chunk = $this->readLiteralLine($line_length, strlen($literal_data), $size);
			$current += strlen($chunk);
			$literal_data .= $chunk;
			if ($max && $current > $max) {
				$this->max_read = true;
				break;
			}
		}
		if ($size < strlen($literal_data)) {
			$left_over = substr($literal_data, $size);
			$literal_data = substr($literal_data, 0, $size);
		}
		return array($literal_data, $left_over);
	}

	function get_response($max=false, $chunked=false, $line_length=8192, $sort=false)
	{
		$result = array();
		$current_size = 0;
		$chunked_result = array();
		$last_line_cont = false;
		$line_cont = false;
		$c = -1;
		$n = -1;
		$deadline = isset($this->responseTimeLimit) ? microtime(true) + $this->responseTimeLimit : null;
		$this->responseDeadline = $deadline;
		// The server ends the session with BYE. That's only expected as the answer to LOGOUT.
		$byeExpected = (bool) preg_match('/^A\d+ LOGOUT\r\n$/', $this->lastCommand);
		$bye = false;
		do {
			$n++;
			if (!is_resource($this->handle) || feof($this->handle)) {
				break;
			}
			$result[$n] = $this->readLine($line_length, $deadline);

			if( !$result[$n] ) {
				if( $error = error_get_last()) {
					$this->errors[] = $error;
				}
				break;
			}

			$current_size += strlen($result[$n]);
			if ($max && $current_size > $max) {
				$this->max_read = true;
				break;
			}
			if (!$byeExpected && strncasecmp($result[$n], '* BYE', 5) === 0) {
				$bye = true;
			}
			while(substr($result[$n], -2) != "\r\n") {
				if (!is_resource($this->handle)) {
					break;
				}
				$chunk = $this->readLine($line_length, $deadline);
				if($chunk === false) {
					break 2;
				}
				$result[$n] .= $chunk;
				$current_size += strlen($result[$n]);
				if ($max && $current_size > $max) {
					$this->max_read = true;		
					break 2;
				}
			}
			if ($line_cont) {
				$last_line_cont = true;
				$pres = $n - 1;
				if (isset($chunks)) {
					$pchunk = $c;
				}
			}
			if ($sort) {
				$line_cont = false;
				$chunks = explode(' ', trim($result[$n]));
			} else {
				list($line_cont, $chunks) = $this->parse_line($result[$n], $current_size, $max, $line_length);
			}
			if ($chunks && !$last_line_cont) {
				$c++;
			}
			if ($last_line_cont) {
				$result[$pres] .= ' '.implode(' ', $chunks);
				if ($chunks) {
					if (!isset($chunked_result[$pchunk])) {
						$chunked_result[$pchunk] = array();
					}
					$line_bits = array_merge($chunked_result[$pchunk], $chunks);
					$chunked_result[$pchunk] = $line_bits;
				}
				$last_line_cont = false;
			} else {
				$result[$n] = join(' ', $chunks);
				if ($chunked) {
					$chunked_result[$c] = $chunks;
				}
			}
        } while (!$bye && !feof($this->handle) && substr($result[$n], 0, strlen('A'.$this->command_count.' ')) != 'A'.$this->command_count.' ');

		if ($bye) {
			// the server closes the connection after BYE, so the next command must not use it
			$this->closeSocket();
		} else if (isset($deadline) && is_resource($this->handle)) {
			stream_set_timeout($this->handle, $this->timeout);
		}

		$this->responses[] = $result;
		if ($chunked) {
			if(!empty(\GO::session()->values['debugSql']) || self::$debug){
				foreach($chunked_result as $chunks) {
					\GO::debug("R: " . implode(" ", $chunks));
				}
			}
			$result = $chunked_result;
		} else {
			if(!empty(\GO::session()->values['debugSql']) || self::$debug){
				foreach($result as $line) {
					\GO::debug("R: " . $line);
				}
			}
		}

		// \GO::debug($result); // TODO: Recomment this out!
		return $result;
	}
	/**
	 * Read a line of a literal in the response
	 *
	 * @param int $length See {@see fgets()}
	 * @param int $read The bytes of the literal that were read already
	 * @param int $size The size of the literal
	 * @throws ImapConnectionLostException When nothing could be read, because the rest of the literal didn't come
	 * @throws ImapTimeLimitException
	 */
	private function readLiteralLine(int $length, int $read, int $size): string
	{
		$line = is_resource($this->handle) ? $this->readLine($length, $this->responseDeadline) : false;
		if ($line === false) {
			$this->closeSocket();
			throw new ImapConnectionLostException("The connection to " . $this->server . " broke off after " . $read . " of " . $size . " bytes of a literal");
		}
		return $line;
	}

	/**
	 * Read a line of the response
	 *
	 * @param int $length See {@see fgets()}
	 * @param float|null $deadline The microtime() at which the response must be complete, see {@see $responseTimeLimit}
	 * @return string|false False when nothing could be read
	 * @throws ImapTimeLimitException
	 */
	private function readLine(int $length, ?float $deadline): string|false
	{
		if (!isset($deadline)) {
			return fgets($this->handle, $length);
		}

		$this->assertDeadline($deadline);
		// don't wait longer for the next line than the time that is left
		$left = $deadline - microtime(true);
		$wait = min($this->timeout, $left);
		stream_set_timeout($this->handle, (int) $wait, (int) (fmod($wait, 1) * 1000000));

		$line = fgets($this->handle, $length);
		if ($line === false) {
			// The socket timeout can end a moment before the clock reaches the deadline. When the wait was the time
			// that was left, a timeout means the deadline has passed.
			if ($wait == $left && stream_get_meta_data($this->handle)['timed_out']) {
				$this->exceedTimeLimit();
			}
			$this->assertDeadline($deadline);
		}
		return $line;
	}

	/**
	 * Close the connection when the response took too long
	 *
	 * @throws ImapTimeLimitException
	 */
	private function assertDeadline(float $deadline): void
	{
		if (microtime(true) < $deadline) {
			return;
		}
		$this->exceedTimeLimit();
	}

	/**
	 * Close the connection, because the response took too long
	 *
	 * @throws ImapTimeLimitException
	 */
	private function exceedTimeLimit(): never
	{
		$this->closeSocket();
		throw new ImapTimeLimitException("The IMAP server didn't complete its response within " . $this->responseTimeLimit . " seconds");
	}

	/**
	 * Close the socket without the LOGOUT exchange
	 */
	protected function closeSocket(): void
	{
		if (is_resource($this->handle)) {
			@fclose($this->handle);
		}
		$this->handle = false;
	}

	/* increment the imap command prefix such that it counts
       up on each command sent. ('A1', 'A2', ...) */
	function command_number() :int
	{
		$this->command_count += 1;
		return $this->command_count;
	}
	/**
	 * Make sure a command is exactly one line terminated by CRLF.
	 *
	 * Values like search queries and mailbox names are concatenated into commands. A CR, LF or NUL
	 * inside such a value would end the command and start a new one on the authenticated
	 * connection (IMAP command injection), so they are rejected.
	 *
	 * @param string $command
	 * @throws \Exception
	 */
	protected function assertSingleLineCommand(string $command): void
	{
		if (substr($command, -2) !== "\r\n" || strpbrk(substr($command, 0, -2), "\r\n\0") !== false) {
			throw new \Exception("INVALID IMAP INPUT DETECTED: command contains line breaks");
		}
	}

	/**
	 * put a prefix on a command and send it to the server
	 *
	 * @param string $command
	 * @param bool|null $piped
	 * @throws \Exception
	 */
	function send_command(string $command, ?bool $piped=false)
	{
		if ($piped) {
			$final_command = '';
			foreach ($command as $v) {
				$this->assertSingleLineCommand($v);
				$final_command .= 'A'.$this->command_number().' '.$v;
			}
			$command = $final_command;
		} else {
			$this->assertSingleLineCommand($command);
			$command = 'A'.$this->command_number().' '.$command;
		}
		if (!is_resource($this->handle)){
			throw new ImapConnectionLostException("Lost connection to ".$this->server);
		}
		
		$this->lastCommand=$command;

		stream_set_timeout($this->handle, 30);

		if(!@fputs($this->handle, $command)){
			$this->closeSocket();
			throw new ImapConnectionLostException("Lost connection to ".$this->server);
		}
		

		if(!empty(\GO::session()->values['debugSql']) || self::$debug) {
			\GO::debug("S: " . $command);
		}
		
		$this->commands[trim($command)] = \GO\Base\Util\Date::getmicrotime();
	}


	/**
	 * determine if an imap response returned an "OK", returns true or false
	 *
	 * @param $data
	 * @param false $chunked
	 * @param bool $trackErrors
	 * @return bool
	 */
	function check_response($data, $chunked=false, $trackErrors=true) :bool
	{
		$result = false;
		if ($chunked) {
			if (!empty($data)) {
				$vals = $data[(count($data) - 1)];
				if ($vals[0] == 'A'.$this->command_count) {
					if (strtoupper($vals[1]) == 'OK') {
						$result = true;
					}
				}
				
				if(!$result && $trackErrors){
					foreach($data as $vals){
						if (strtoupper($vals[1]) != 'OK') {
							$this->errors[]=implode(' ', $vals).", Last command: ".trim($this->lastCommand);
						}
					}
				}
			}
		} else {
			$line = array_pop($data);
			if (preg_match("/^A".$this->command_count." OK/i", $line)) {
				$result = true;
			}
			if(!$result && $trackErrors) {
				// Strip command count
				$line = preg_replace("/^A".$this->command_count." NO( \[.*?\])? /i", "", $line);
				$line = preg_replace("/ \(.*\)?/i", "", $line);
//				$this->errors[] = $line;
				$this->errors[]=$line.", Last command: ". trim($this->lastCommand);
			}
		}	
		
		return $result;
	}

	function utf7_decode(string $str) {
		$Index_64 = array(
						-1,-1,-1,-1, -1,-1,-1,-1, -1,-1,-1,-1, -1,-1,-1,-1,
						-1,-1,-1,-1, -1,-1,-1,-1, -1,-1,-1,-1, -1,-1,-1,-1,
						-1,-1,-1,-1, -1,-1,-1,-1, -1,-1,-1,62, 63,-1,-1,-1,
						52,53,54,55, 56,57,58,59, 60,61,-1,-1, -1,-1,-1,-1,
						-1, 0, 1, 2,  3, 4, 5, 6,  7, 8, 9,10, 11,12,13,14,
						15,16,17,18, 19,20,21,22, 23,24,25,-1, -1,-1,-1,-1,
						-1,26,27,28, 29,30,31,32, 33,34,35,36, 37,38,39,40,
						41,42,43,44, 45,46,47,48, 49,50,51,-1, -1,-1,-1,-1
		);

		$u7len = strlen($str);
		$str = strval($str);
		$p = $err = '';

		for ($i=0; $u7len > 0; $i++, $u7len--) {
			$u7 = $str[$i];
			if ($u7 == '&') {
				$i++;
				$u7len--;
				$u7 = isset($str[$i]) ? $str[$i] : '';

				if ($u7len && $u7 == '-') {
					$p .= '&';
					continue;
				}

				$ch = 0;
				$k = 10;
				for (; $u7len > 0; $i++, $u7len--) {
					$u7 = $str[$i];

					if ((ord($u7) & 0x80) || ($b = $Index_64[ord($u7)]) == -1) {
						break;
					}

					if ($k > 0) {
						$ch |= $b << $k;
						$k -= 6;
					}
					else {
						$ch |= $b >> (-$k);
						if ($ch < 0x80) {
							/* Printable US-ASCII */
							if (0x20 <= $ch && $ch < 0x7f) {
								return $err;
							}
							$p .= chr($ch);
						}
						else if ($ch < 0x800) {
							$p .= chr(0xc0 | ($ch >> 6));
							$p .= chr(0x80 | ($ch & 0x3f));
						}
						else {
							$p .= chr(0xe0 | ($ch >> 12));
							$p .= chr(0x80 | (($ch >> 6) & 0x3f));
							$p .= chr(0x80 | ($ch & 0x3f));
						}

						$ch = ($b << (16 + $k)) & 0xffff;
						$k += 10;
					}
				}

				/* Non-zero or too many extra bits */
				if ($ch || $k < 6) {
					return $err;
				}

				/* BASE64 not properly terminated */
				if (!$u7len || $u7 != '-') {
					return $err;
				}

				/* Adjacent BASE64 sections */
				if ($u7len > 2 && $str[$i+1] == '&' && $str[$i+2] != '-') {
					return $err;
				}
			} else if (ord($u7) < 0x20 || ord($u7) >= 0x7f) {
				/* Not printable US-ASCII */
				return $err;
			} else {
				$p .= $u7;
			}
		}

		return $p;
	}


	/**
	 * Convert the data ($str) from UTF-8 to RFC 2060's UTF-7.
	 * Unicode characters above U+FFFF are replaced by U+FFFE.
	 * If input data is invalid, return an empty string.
	 */
	function utf7_encode(string $str) {
		$B64Chars = array(
						'A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N', 'O',
						'P', 'Q', 'R', 'S', 'T', 'U', 'V', 'W', 'X', 'Y', 'Z', 'a', 'b', 'c', 'd',
						'e', 'f', 'g', 'h', 'i', 'j', 'k', 'l', 'm', 'n', 'o', 'p', 'q', 'r', 's',
						't', 'u', 'v', 'w', 'x', 'y', 'z', '0', '1', '2', '3', '4', '5', '6', '7',
						'8', '9', '+', ','
		);

		$u8len = strlen($str);
		$base64 = $i = 0;
		$p = $err = '';

		while ($u8len) {
			$u8 = $str[$i];
			$c = ord($u8);

			if ($c < 0x80) {
				$ch = $c;
				$n = 0;
			}
			else if ($c < 0xc2)
				return $err;
			else if ($c < 0xe0) {
				$ch = $c & 0x1f;
				$n = 1;
			}
			else if ($c < 0xf0) {
				$ch = $c & 0x0f;
				$n = 2;
			}
			else if ($c < 0xf8) {
				$ch = $c & 0x07;
				$n = 3;
			}
			else if ($c < 0xfc) {
				$ch = $c & 0x03;
				$n = 4;
			}
			else if ($c < 0xfe) {
				$ch = $c & 0x01;
				$n = 5;
			}
			else
				return $err;

			$i++;
			$u8len--;

			if ($n > $u8len)
				return $err;

			for ($j=0; $j < $n; $j++) {
				$o = ord($str[$i+$j]);
				if (($o & 0xc0) != 0x80)
					return $err;
				$ch = ($ch << 6) | ($o & 0x3f);
			}

			if ($n > 1 && !($ch >> ($n * 5 + 1)))
				return $err;

			$i += $n;
			$u8len -= $n;

			if ($ch < 0x20 || $ch >= 0x7f) {
				if (!$base64) {
					$p .= '&';
					$base64 = 1;
					$b = 0;
					$k = 10;
				}
				if ($ch & ~0xffff)
					$ch = 0xfffe;

				$p .= $B64Chars[($b | $ch >> $k)];
				$k -= 6;
				for (; $k >= 0; $k -= 6)
					$p .= $B64Chars[(($ch >> $k) & 0x3f)];

				$b = ($ch << (-$k)) & 0x3f;
				$k += 16;
			}
			else {
				if ($base64) {
					if ($k > 10)
						$p .= $B64Chars[$b];
					$p .= '-';
					$base64 = 0;
				}

				$p .= chr($ch);
				if (chr($ch) == '&')
					$p .= '-';
			}
		}

		if ($base64) {
			if ($k > 10)
				$p .= $B64Chars[$b];
			$p .= '-';
		}

		return $p;
	}


	function mime_header_decode(string $string)
	{
		return Utils::mimeHeaderDecode($string, $this->default_charset);
	}
}
