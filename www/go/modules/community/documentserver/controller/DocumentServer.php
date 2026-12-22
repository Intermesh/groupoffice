<?php

namespace go\modules\community\documentserver\controller;

use go\core\exception\Forbidden;
use go\core\exception\NotFound;
use go\core\fs\Blob;
use go\modules\community\documentserver\model\Backend;
use go\core\Controller;
use go\modules\community\documentserver\service\DocumentPreview;

/**
 * The document server that is configured
 */
class DocumentServer extends Controller
{
	/**
	 * Detect the configured document server, like Euro-Office or ONLYOFFICE, with its version and connection limit
	 *
	 * Returns "product", "version", "edition", "connections" (null when unlimited or unknown) and "automationApi". On
	 * failure "error" has the reason, for example when the document server can't be reached.
	 *
	 * @apiPermission The "mayManage" right of the documentserver module, because it asks the document server
	 * @apiReadOnly
	 * @param array{refresh?: bool} $params "refresh" asks the document server again instead of using the cached result
	 * @throws Forbidden
	 */
	public function backend(array $params): array
	{
		if (!$this->rights->mayManage) {
			throw new Forbidden();
		}

		try {
			return Backend::detect(!empty($params['refresh']))->toArray();
		} catch (\Exception $e) {
			return ['error' => $e->getMessage()];
		}
	}

	/**
	 * An image of the first page of a document, to show what's in it without opening the editor
	 *
	 * @apiPermission Checked in Blob::findReadable(): read permission on the blob
	 * @apiReadOnly
	 * @apiParam string blobId Required. The content of the document
	 * @apiParam string name Required. The file name. Its extension decides how the content is read.
	 * @apiResponse {blobId: string} The image, which the user may download for an hour
	 * @param array{blobId: string, name: string} $params
	 * @return array{blobId: string}
	 * @throws NotFound When the user may not read the blob, or the document server can't open this type of file
	 * @throws \Exception When the document server can't convert it
	 */
	public function preview(array $params): array
	{
		$blob = Blob::findReadable($params['blobId'] ?? null);
		$name = $params['name'] ?? null;
		if (!$blob || !is_string($name) || !DocumentPreview::supports($blob, $name)) {
			throw new NotFound();
		}
		return ['blobId' => (new DocumentPreview())->create($blob, $name)->id];
	}
}
