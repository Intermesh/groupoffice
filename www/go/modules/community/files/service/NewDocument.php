<?php

namespace go\modules\community\files\service;

use go\core\fs\Blob;
use go\modules\community\files\model\FileTemplate;

/**
 * A document that's made from a template, before it's saved. Listeners of {@see FileTemplate::EVENT_FILL} fill it in.
 */
final class NewDocument
{
	/**
	 * The content of the document: the file of the template, or the new content as a string
	 */
	public Blob|string $content;

	/**
	 * @param FileTemplate $template The current user may read it
	 * @param int $folderId The folder where the document is saved. The current user may add files to it.
	 * @param array<array{entity: string, entityId: string}> $sources The items to fill the template with, as the client
	 *   sent them. A listener must check that the user may read them.
	 * @param string|null $name The name that the user gave, or null to use the one of the template. It can be without
	 *   extension.
	 */
	public function __construct(
		public readonly FileTemplate $template,
		public readonly int $folderId,
		public readonly array $sources,
		public ?string $name = null
	) {
		$this->content = Blob::findById($template->blobId);
	}

	/**
	 * The name to save the document with, with the extension of the template
	 */
	public function fullName(): string
	{
		$name = $this->name ?? \go\core\fs\File::stripInvalidChars($this->template->fileName ?? $this->template->name);
		$extension = '.' . $this->template->getExtension();
		return str_ends_with(strtolower($name), $extension) ? $name : $name . $extension;
	}
}
