<?php
/*
 * Copyright Intermesh BV.
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 *
 */

/**
 * The JsonResonse object can be used as any normal array but will output json when echoed
 * 
 * @version $Id: JsonResponse.php 19117 2015-05-21 07:18:29Z mschering $
 * @copyright Copyright Intermesh BV.
 * @author Michael de Hart <mdhart@intermesh.nl>
 * @package GO.base.data
 */

namespace GO\Base\Data;

use go\core\util\JSON;
use go\core\util\StringUtil;

class JsonResponse implements \ArrayAccess {
	
	/**
	 * The json data in an array
	 * @var array
	 */
	public $data;
	
	public function __construct($data=array()) {
		$this->data = $data;
	}
	
	public function __toString() {
		
		$this->setHeaders();

		return self::encode($this->data);
	}

	/**
	 * The marker of this request for values that hold JavaScript code
	 */
	private static ?string $javascriptMarker = null;

	/**
	 * Mark JavaScript code, so {@see encode()} puts it in the output as code instead of as a string.
	 *
	 * Only use it for code that the server makes, and encode data that goes into that code. The marker is random for
	 * every request, so text that comes from users or from outside, like the subject of an e-mail, can't contain it.
	 *
	 * @param string $code For example "function(){GO.files.downloadFile(1);}"
	 * @return string
	 */
	public static function javascript(string $code): string
	{
		if (self::$javascriptMarker === null) {
			self::$javascriptMarker = 'startjs:' . StringUtil::random(16) . ':';
		}

		return self::$javascriptMarker . $code . ':endjs';
	}

	/**
	 * Encode data as JSON for the ExtJS client.
	 *
	 * Values made with {@see javascript()} are put in the output as code. All other values stay strings.
	 *
	 * @param mixed $data
	 * @return string
	 */
	public static function encode(mixed $data): string
	{
		$string = JSON::encode($data);

		if (self::$javascriptMarker === null) {
			return $string;
		}

		$pattern = '/"' . preg_quote(self::$javascriptMarker, '/') . '(.*?):endjs"/us';

		return preg_replace_callback($pattern, function (array $matches) {
			return stripslashes(str_replace(array('\t', '\n'), '', $matches[1]));
		}, $string) ?? $string;
	}
	
	/**
	 * Render the headers of the generated response
	 * If headers are not set already. Set them to application/json
	 */
	protected function setHeaders() {
		if (headers_sent())
			return;

		header('Cache-Control: no-cache, must-revalidate, post-check=0, pre-check=0'); //prevent caching
		header('Expires: Mon, 26 Jul 1997 05:00:00 GMT'); //resolves problem with IE GET requests
		
		// Iframe hack, weird Content-Type crap is happening here
		if(\GO\Base\Util\Http::isMultipartRequest()){
			header('Content-Type: text/html; charset=UTF-8');
		}else{
			header('Content-type: application/json; charset=UTF-8'); //tell the browser we are returning json
		}
	}

	#[\ReturnTypeWillChange]
	public function offsetGet($offset) {
		return $this->data[$offset];
	}

	public function offsetSet($offset, $value) : void {
		if (is_null($offset)) {
        $this->data[] = $value;
    } else {
        $this->data[$offset] = $value;
    }
	}

	public function offsetExists($offset) : bool {
		return isset($this->data[$offset]);
	}

	public function offsetUnset($offset) : void {
		unset($this->data[$offset]);
	}
	
	public function &getData(){
		return $this->data;
	}
	
	public function mergeWith(JsonResponse $response){
		$this->data = array_merge($this->data, $response->getData());
	}
	
}
