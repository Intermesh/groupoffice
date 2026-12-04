<?php

namespace go\modules\community\documentserver\controller;

use go\core\exception\Forbidden;
use go\modules\community\documentserver\model\Backend;
use go\core\Controller;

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
}
