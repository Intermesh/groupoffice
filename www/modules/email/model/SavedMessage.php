<?php

namespace GO\Email\Model;


use GO\Base\Fs\File;
use go\core\ErrorHandler;
use GO\Base\Util\StringHelper;
use go\modules\community\files\service\FilesService;

class SavedMessage extends ComposerMessage
{
	
	private $_loadedBody;
	
	private $_tmpDir;
	/**
	 * Returns the static model of the specified AR class.
	 * Every child of this class must override it.
	 * 
	 * @return SavedMessage the static model class
	 */
	public static function model($className=__CLASS__)
	{		
		return parent::model($className);
	}

	/**
	 * Get a model instance loaded from  MIME data string.
	 *
	 * @param ?string $mimeData MIME data string
	 * @param bool $preserveHtmlStyle
	 * @return SavedMessage
	 * @throws \Exception
	 */
	public function createFromMimeData(?string $mimeData = "", bool $preserveHtmlStyle = true): SavedMessage
	{
		$mimeData = $mimeData ?? '';
		$m = new SavedMessage();		
		$m->setMimeData($mimeData, $preserveHtmlStyle);
		return $m;
	}

	/**
	 * Reads a MIME file and creates a SavedMessage model from it.
	 * 
	 * @param string $path Relative path from file_storage_path or tmpdir where the MIME file is stored
	 * @param bookean $isTempFile Indicates if path it relative from tmpdir or file_storage_path
	 * @return SavedMessage
	 */
	public function createFromMimeFile($path, $isTempFile=false, $preserveHtmlStyle = true)
	{
		$fullPath = $isTempFile ? \GO::config()->tmpdir.$path : \GO::config()->file_storage_path.$path;
		
		$file = new \GO\Base\Fs\File($fullPath);
		
		if(!$file->exists()){
			return null; //throw new \Exception("E-mail message file does not exist!");
		}
		
		$mimeData = $file->contents();
		
		return $this->createFromMimeData($mimeData, $preserveHtmlStyle);
	}

	/**
	 * Reads a MIME file that the client asked for and creates a SavedMessage model from it.
	 *
	 * A file in the file storage must be either a file in the files module or a linked e-mail (savemailas module, stored
	 * in file_storage_path/email) that the current user may read. A temporary file is always in the current user's own
	 * temporary folder, because \GO::config()->tmpdir is that folder.
	 *
	 * Use {@see createFromMimeFile()} for paths that don't come from the client.
	 *
	 * @param mixed $path Relative path from file_storage_path or tmpdir where the MIME file is stored
	 * @param bool $isTempFile Indicates if path it relative from tmpdir or file_storage_path
	 * @param bool $preserveHtmlStyle
	 * @return SavedMessage|null
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	public function createFromReadableMimeFile($path, bool $isTempFile = false, bool $preserveHtmlStyle = true): ?SavedMessage
	{
		if(!is_string($path) || $path === '') {
			throw new \GO\Base\Exception\AccessDenied();
		}

		if(!$isTempFile) {
			$mimeData = $this->readableFilesModuleContents($path);
			if ($mimeData !== null) {
				return $this->createFromMimeData($mimeData, $preserveHtmlStyle);
			}
			$path = $this->findReadableLinkedEmailPath($path);
			(new \GO\Base\Fs\File(\GO::config()->file_storage_path . $path))->checkFileStoragePath();
		}

		return $this->createFromMimeFile($path, $isTempFile, $preserveHtmlStyle);
	}

	/**
	 * The content of a file in the files module that the current user may read
	 *
	 * @param string $path Path in the files module
	 * @return string|null Null when it isn't such a file, like a linked e-mail
	 */
	private function readableFilesModuleContents(string $path): ?string
	{
		if(!FilesService::isAvailable()) {
			return null;
		}

		$files = FilesService::get();
		try {
			return $files->contents($files->findFileByPath($path)->id);
		} catch(\go\core\exception\NotFound|\go\core\exception\Forbidden $e) {
			return null;
		}
	}

	/**
	 * Get the path of a linked e-mail (savemailas module) that the current user may read
	 *
	 * @param string $path Relative path from file_storage_path
	 * @return string The path of the linked e-mail, relative from file_storage_path
	 * @throws \GO\Base\Exception\AccessDenied Also when the file doesn't exist, so it can't be used to find files
	 */
	private function findReadableLinkedEmailPath(string $path): string
	{

		// The same message can be linked more than once with different permissions. findByAttribute() ignores them, so
		// check every link.
		if(\GO::modules()->isInstalled('savemailas')) {
			$linkedEmails = \GO\Savemailas\Model\LinkedEmail::model()->findByAttribute('path', $path);
			foreach($linkedEmails as $linkedEmail) {
				if($linkedEmail->checkPermissionLevel(\GO\Base\Model\Acl::READ_PERMISSION)) {
					return $linkedEmail->path;
				}
			}
		}

		throw new \GO\Base\Exception\AccessDenied();
	}

	/**
	 * Reads MIME data and creates a SavedMessage model from it.
	 * @param string $mimeData The MIME data string.
	 * @param bool $preserveHtmlStyle
	 * @return void
	 * @throws \Exception
	 */
	public function setMimeData(string $mimeData = "", bool $preserveHtmlStyle = true): void
	{
		$decoder = new \GO\Base\Mail\MimeDecode($mimeData);
		$structure = $decoder->decode(array(
			'include_bodies' => true,
			'decode_headers' => true,
			'decode_bodies' => true,
			'rfc_822bodies' => true
		));
		
		if (!$structure) {
			throw new \Exception("Could not decode mime data:\n\n $mimeData");
		}

		$attributes=array();
		
		if (!empty($structure->headers['subject'])) {
			$attributes['subject'] = $structure->headers['subject'];
		}

		$attributes['to']=isset($structure->headers['to']) && strpos($structure->headers['to'], 'undisclosed') === false ? $structure->headers['to'] : '';
		$attributes['cc'] = isset($structure->headers['cc']) && strpos($structure->headers['cc'], 'undisclosed') === false ? $structure->headers['cc'] : '';
		$attributes['bcc'] = isset($structure->headers['bcc']) && strpos($structure->headers['bcc'], 'undisclosed') === false ? $structure->headers['bcc'] : '';		
		$attributes['from'] = isset($structure->headers['from']) ? $structure->headers['from'] : '';

		$attributes['date'] = isset($structure->headers['date']) ? preg_replace('/\([^\)]*\)/', '', $structure->headers['date']) : date('c');
		try {
			$attributes['udate'] = strtotime($attributes['date']);
		} catch (Exception $e) {
			ErrorHandler::logException($e);
			$attributes['udate'] = time();
		}

		$attributes['size']=strlen($mimeData);
		
		$attributes['message_id']=isset($structure->headers['message-id']) ? $structure->headers['message-id'] : "";

		if(isset($structure->headers['content-type']) && preg_match("/([^\/]*\/[^;]*)(.*)/", $structure->headers['content-type'], $matches)){
			$attributes['content_type_attributes']=array();
			$attributes['content_type']=$matches[1];
			$atts = trim($matches[2], ' ;');							
			$atts=explode(';', $atts);

			for($i=0;$i<count($atts);$i++){
				$keyvalue=explode('=', $atts[$i]);
				if(isset($keyvalue[1]) && $keyvalue[0]!='boundary')
					$attributes['content_type_attributes'][trim($keyvalue[0])]=trim($keyvalue[1],' "');
			}
		}
		
		
		$this->setAttributes($attributes);
		
		$this->_getParts($structure, "", $preserveHtmlStyle);
	}
	
	private function _getTempDir()
	{
		if(!isset($this->_tmpDir)) {
			$this->_tmpDir=\GO::config()->tmpdir.'saved_messages/'.md5(serialize($this->attributes)).'/';

			$dir = new \GO\Base\Fs\Folder($this->_tmpDir);
			$old = File::setAllowDeletes(true);
			$dir->delete();
			File::setAllowDeletes($old);
			$dir->create();
		}
		
		return $this->_tmpDir;
	}
	
	public function getHtmlBody()
	{
		return $this->_loadedBody;
	}
	
	public function getPlainBody()
	{
		return \GO\Base\Util\StringHelper::html_to_text($this->_loadedBody);
	}
	
	public function getSource()
	{
		return '';
	}

	public function getDeleteAllAttachmentsUrl(): string
	{
		return '';
	}


	public function getZipOfAttachmentsUrl(): string
	{
		return \GO::url("savemailas/linkedEmail/zipOfAttachments", array("tmpdir"=>str_replace(\GO::config()->tmpdir, '', $this->_getTempDir())));
	}

	private function _getParts($structure, $part_number_prefix='', $preserveHtmlStyle = true)
	{
		$this->_loadedBody = "";
		if (isset($structure->parts)) {
			$structure->ctype_primary = strtolower($structure->ctype_primary);
			$structure->ctype_secondary = strtolower($structure->ctype_secondary);
			//$part_number=0;
			foreach ($structure->parts as $part_number => $part) {
			
				$part->ctype_primary = !empty($part->ctype_primary) ? strtolower($part->ctype_primary) : "text";
				$part->ctype_secondary = !empty($part->ctype_secondary) ? strtolower($part->ctype_secondary) : "plain";
				
				//text part and no attachment so it must be the body
				if ($structure->ctype_primary == 'multipart' && $structure->ctype_secondary == 'alternative' &&
								$part->ctype_primary == 'text' && $part->ctype_secondary == 'plain') {
					//check if html part is there					
					if ($this->_hasHtmlPart($structure)) {
						continue;
					}
				}

				if ($part->ctype_primary == 'text' && ($part->ctype_secondary == 'plain' || $part->ctype_secondary == 'html') && (!isset($part->disposition) || $part->disposition != 'attachment') && empty($part->d_parameters['filename'])) {
					$charset = isset($part->ctype_parameters['charset']) ? $part->ctype_parameters['charset'] : 'UTF-8';
					$body = \GO\Base\Util\StringHelper::clean_utf8($part->body, $charset);
					
					if (stripos($part->ctype_secondary, 'plain') !== false) {
						$body = nl2br($body);
					} else {
						$body = \GO\Base\Util\StringHelper::convertLinks($body);
						$body = \GO\Base\Util\StringHelper::sanitizeHtml($body, $preserveHtmlStyle);
					}
					$this->_loadedBody .= $body;
				} elseif ($part->ctype_primary == 'multipart') {
					
				} else {
					//attachment
					$this->_parseAtachment($part, $part_number_prefix.$part_number);
					
				}

				//$part_number++;
				if (isset($part->parts)) {
					$this->_getParts($part, $part_number_prefix . $part_number . '.', $preserveHtmlStyle);
				}
			}
		} elseif (isset($structure->body)) {			
			$charset = isset($structure->ctype_parameters['charset']) ? $structure->ctype_parameters['charset'] : 'UTF-8';
			$text_part = \GO\Base\Util\StringHelper::clean_utf8( $structure->body,$charset);
			//convert text to html
			if(stripos($structure->ctype_primary, 'text') === false){
				$this->_parseAtachment($structure, '1');
				$text_part = '';
			} else if (stripos($structure->ctype_secondary, 'plain') !== false) {
				$this->extractUuencodedAttachments($text_part);
				$text_part = nl2br($text_part);
			}else{
				$text_part = \GO\Base\Util\StringHelper::convertLinks($text_part);
				$text_part = \GO\Base\Util\StringHelper::sanitizeHtml($text_part, $preserveHtmlStyle);
			}
			
			$this->_loadedBody .= $text_part;
		}
	}

	private function _parseAtachment($part , $number) {
		if (!empty($part->ctype_parameters['name'])) {
			$filename = $part->ctype_parameters['name'];
		} elseif (!empty($part->d_parameters['filename'])) {
			$filename = $part->d_parameters['filename'];
		} elseif (!empty($part->d_parameters['filename*'])) {
			$filename = $part->d_parameters['filename*'];
		} else {
			$filename = uniqid(time());
		}

		$mime_type = $part->ctype_primary . '/' . $part->ctype_secondary;

		if (isset($part->headers['content-id'])) {
			$content_id = trim($part->headers['content-id']);
			if (strpos($content_id, '>')) {
				$content_id = substr($part->headers['content-id'], 1, strlen($part->headers['content-id']) - 2);
			}
		} else {
			$content_id='';
		}

		$filename = File::stripInvalidChars($filename);

		$f = new \GO\Base\Fs\File($filename);

		$a = new MessageAttachment();
		$a->name=$filename;
		$a->number=$number;
		$a->content_id=$content_id;
		$a->mime=$mime_type;
		if(!empty($part->body)){
			$tmp_file = new \GO\Base\Fs\File($this->_getTempDir(). \GO\Base\Fs\File::stripInvalidChars($filename));
			$tmp_file->appendNumberToNameIfExists();
			$tmp_file->putContents($part->body);

			$a->setTempFile($tmp_file);
		}

		$a->index=count($this->attachments);
		$a->encoding = isset($part->headers['content-transfer-encoding']) ? $part->headers['content-transfer-encoding'] : '';
		$a->disposition = isset($part->disposition) ? $part->disposition : '';

		$this->addAttachment($a);
	}

	private function _hasHtmlPart($structure)
	{
		if (isset($structure->parts)) {
			foreach ($structure->parts as $part) {
				if ($part->ctype_primary == 'text' && $part->ctype_secondary == 'html') {
					return true;
				} else if ($this->_hasHtmlPart($part)) {
					return true;
				}
			}
		}
		return false;
	}
}
