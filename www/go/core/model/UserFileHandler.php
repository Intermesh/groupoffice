<?php
namespace go\core\model;

use go\core\orm\Mapping;
use go\core\orm\Property;
use go\core\validate\ErrorCode;

/**
 * The program that a user opens files of an extension with by default
 *
 * It's the "fileHandlers" property of a {@see User}, a map with the extension as key. The handlers are registered in
 * the client (fileHandlers in groupoffice-core), so the server only keeps the ID of the handler.
 */
class UserFileHandler extends Property
{
	public ?int $userId;

	/**
	 * File extension in lower case without the dot, like "docx"
	 */
	public string $extension;

	/**
	 * ID of the handler in the client, like "browser" or "community/documentserver"
	 */
	public string $handlerId;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('core_user_file_handler', 'fh');
	}

	protected function internalValidate()
	{
		if (!preg_match('/^[a-z0-9_-]{1,20}\z/', $this->extension)) {
			$this->setValidationError('extension', ErrorCode::MALFORMED, "A file extension in lower case without the dot");
		}

		if (!preg_match('#^[a-zA-Z0-9/_-]{1,100}\z#', $this->handlerId)) {
			$this->setValidationError('handlerId', ErrorCode::MALFORMED);
		}

		parent::internalValidate();
	}
}
