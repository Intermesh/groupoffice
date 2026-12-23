<?php

namespace go\modules\community\files\controller;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\exception\UserMessage;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
use go\core\util\ArrayObject;
use go\modules\community\files\model;
use go\modules\community\files\service\FilesService;
use go\modules\community\files\service\NewDocument;

/**
 * Templates for new documents. See {@see model\FileTemplate}.
 *
 * @extends EntityController<model\FileTemplate>
 */
class FileTemplate extends EntityController
{
	protected function entityClass(): string
	{
		return model\FileTemplate::class;
	}

	/**
	 * Handles FileTemplate/query
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles FileTemplate/get
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles FileTemplate/set
	 */
	public function set(array $params): ArrayObject
	{
		return $this->defaultSet($params);
	}

	/**
	 * Handles FileTemplate/changes
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * The template as a file, to edit it with a program that opens files. Saving the file changes the template.
	 *
	 * @apiParam string id Required. The ID of the template
	 * @apiResponse {id: string, name: string} The FileNode to edit
	 * @apiPermission Write permission on the template
	 */
	public function editableFile(array $params): ArrayObject
	{
		if (!isset($params['id']) || !is_scalar($params['id'])) {
			throw new InvalidArguments("id is required");
		}
		/** @var model\FileTemplate|null $template */
		$template = $this->getEntity((string) $params['id']);
		if (!$template) {
			throw new NotFound();
		}
		if (!$template->hasPermissionLevel(Acl::LEVEL_WRITE)) {
			throw new Forbidden();
		}
		$file = $template->editableFile();

		return new ArrayObject(['id' => (string) $file->id, 'name' => $file->name]);
	}

	/**
	 * Make a new document from a template
	 *
	 * The document gets a number in its name when the folder has a file with the name already. Modules can fill in the
	 * document, see {@see model\FileTemplate::EVENT_FILL}. Without such a module it's a copy of the template.
	 *
	 * @apiParam string id Required. The ID of the template
	 * @apiParam string parentId Required. The ID of the folder for the document
	 * @apiParam string|null name The name of the document. The extension of the template is added. Default the name of the template.
	 * @apiParam object[] sources {entity: string, entityId: string} of the items to fill the document with, for modules that do so
	 * @apiResponse {id: string, name: string} The new file
	 * @apiPermission Read permission on the template, and create permission on the folder. Modules check that the user may read the sources
	 */
	public function createDocument(array $params): ArrayObject
	{
		foreach (['id', 'parentId'] as $required) {
			if (!isset($params[$required]) || !is_scalar($params[$required])) {
				throw new InvalidArguments($required . " is required");
			}
		}
		$sources = [];
		foreach ((array) ($params['sources'] ?? []) as $source) {
			if (!is_array($source) || !is_string($source['entity'] ?? null) || !is_scalar($source['entityId'] ?? null)) {
				throw new InvalidArguments("A source needs an entity and entityId");
			}
			$sources[] = ['entity' => $source['entity'], 'entityId' => (string) $source['entityId']];
		}

		/** @var model\FileTemplate|null $template */
		$template = $this->getEntity((string) $params['id']);
		if (!$template) {
			throw new NotFound();
		}
		$service = FilesService::get();
		$folderId = (int) $params['parentId'];
		// add() checks this too, but filling in the template can take a while
		if ($service->folderPermissionLevel($folderId) < Acl::LEVEL_CREATE) {
			throw new Forbidden();
		}

		$name = trim((string) ($params['name'] ?? ''));
		$document = new NewDocument($template, $folderId, $sources, $name === '' ? null : $name);
		model\FileTemplate::fireEvent(model\FileTemplate::EVENT_FILL, $document);
		if (!model\FileNode::isValidName($document->fullName())) {
			throw new UserMessage(go()->t("This name can't be used for a file or folder", "community", "files"));
		}

		$file = $service->add($folderId, $document->content, $document->fullName());

		return new ArrayObject(['id' => (string) $file->id, 'name' => $file->name]);
	}
}
