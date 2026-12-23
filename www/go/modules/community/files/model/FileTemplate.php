<?php

namespace go\modules\community\files\model;

use go\core\acl\model\AclOwnerEntity;
use go\core\fs\Blob;
use go\core\fs\TextExtractor;
use go\core\fs\TextExtractorException;
use go\core\orm\Mapping;
use go\core\template\LegacyTemplateParser;
use go\core\util\DateTime;
use go\core\validate\ErrorCode;
use go\modules\community\files\Module;

/**
 * A file that users copy to start a new document, like a blank document or a letter with the letterhead
 *
 * Users with the right "mayManageTemplates" add templates. Who may read a template can use it, and who may write it can
 * change it.
 *
 * This module only copies a template. Another module can fill it in with {@see EVENT_FILL}, like the business module
 * documenttemplates, which replaces tags such as {{contact.name}}.
 */
class FileTemplate extends AclOwnerEntity
{
	/**
	 * Fires before a new document is saved. A listener gets the {@see \go\modules\community\files\service\NewDocument}
	 * and can change its content and name.
	 */
	const EVENT_FILL = 'fill';

	/**
	 * The parts of Word and OpenDocument files with text in them
	 */
	private const TEXT_PARTS = '#^(word/(document|header\d*|footer\d*|footnotes|endnotes)|content|styles)\.xml$#';

	public ?string $id;

	public string $name;

	/**
	 * Templates with the same group are together in the menu
	 */
	public ?string $groupName = null;

	/**
	 * The proposed name of a new document, without extension. The name of the template when it's empty. It can have
	 * tags too.
	 */
	public ?string $fileName = null;

	public ?string $blobId = null;

	/**
	 * The extension of the file, lower case, like "docx"
	 */
	protected string $extension = '';

	private bool $extensionGiven = false;

	protected bool $hasTags = false;

	public ?string $createdBy = null;
	public ?DateTime $createdAt = null;
	public ?string $modifiedBy = null;
	public ?DateTime $modifiedAt = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('files_template', 'template');
	}

	protected static function textFilterColumns(): array
	{
		return ['name', 'groupName'];
	}

	protected static function defaultSort(): array
	{
		return ['groupName' => 'ASC', 'name' => 'ASC'];
	}

	protected function canCreate(): bool
	{
		return Module::get()->getModel()->getUserRights()->mayManageTemplates;
	}

	public function getExtension(): string
	{
		return $this->extension;
	}

	/**
	 * Set the extension of a new file
	 *
	 * Without it, it's taken from the name of the blob. That can be another name than the user uploaded it with, because
	 * the same content is stored once, with the name of the first upload.
	 */
	public function setExtension(string $extension): void
	{
		$this->extension = strtolower($extension);
		$this->extensionGiven = true;
	}

	/**
	 * Whether the template has tags like {{contact.name}} or {contact:name}, which stay as they are when no module fills
	 * them in
	 */
	public function getHasTags(): bool
	{
		return $this->hasTags;
	}

	protected function internalValidate()
	{
		if ($this->isModified(['blobId'])) {
			$blob = $this->blobId === null ? null : Blob::findById($this->blobId);
			if (!$blob) {
				$this->setValidationError('blobId', ErrorCode::REQUIRED, go()->t("Select a file", "community", "files"));
			} else {
				if (!$this->extensionGiven) {
					$this->extension = strtolower(pathinfo((string) $blob->name, PATHINFO_EXTENSION));
				}
			}
		}
		if ($this->isModified(['blobId', 'extension']) && !$this->hasValidationErrors()
			&& !preg_match('/^[\p{L}\p{N}_-]{1,20}$/u', $this->extension)) {
			$this->setValidationError('blobId', ErrorCode::INVALID_INPUT, go()->t("The file has no extension", "community", "files"));
		}
		$this->groupName = trim((string) $this->groupName) ?: null;
		$this->fileName = trim((string) $this->fileName) ?: null;

		parent::internalValidate();
	}

	protected function internalSave(): bool
	{
		if ($this->isModified(['blobId', 'fileName'])) {
			$this->hasTags = self::isTagged((string) $this->fileName) || self::blobHasTags(Blob::findById($this->blobId));
		}
		return parent::internalSave();
	}

	private static function isTagged(string $text): bool
	{
		return preg_match('/\{\{.+?}}|\[(if|each)\s/', $text) || LegacyTemplateParser::hasTags($text);
	}

	private static function blobHasTags(Blob $blob): bool
	{
		$path = $blob->path();
		$extractor = new TextExtractor();
		foreach (preg_grep(self::TEXT_PARTS, TextExtractor::listEntries($path, 5000)) as $part) {
			try {
				$xml = (string) $extractor->readEntry($path, $part);
			} catch (TextExtractorException) {
				return false;
			}
			// an editor can put markup in the middle of a tag
			if (self::isTagged(html_entity_decode(strip_tags($xml), ENT_QUOTES | ENT_XML1))) {
				return true;
			}
		}
		return false;
	}
}
