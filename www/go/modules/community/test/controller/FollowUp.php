<?php
namespace go\modules\community\test\controller;

use go\core\Controller;
use go\core\jmap\Response;

/**
 * Makes an implicit method call, like EmailSubmission/set makes Email/set (RFC 8621). Used to test that the JMAP router
 * adds its response after the response of the method.
 */
class FollowUp extends Controller
{
	/**
	 * Creates nothing, but answers like it created "c1", and adds the response of "community/test/FollowUp/implicit"
	 *
	 * @apiPermission Module access: test module. It changes nothing and returns only the given params.
	 * @param array $params "echo": returned in the implicit response, "fail": throw after adding it, "create": ignored
	 * @throws \Exception
	 */
	public function set(array $params): array
	{
		Response::get()->addFollowUp('community/test/FollowUp/implicit', ['echo' => $params['echo'] ?? null]);
		if (!empty($params['fail'])) {
			throw new \Exception("Failed on purpose");
		}
		return ['created' => ['c1' => ['id' => 'id-of-c1']]];
	}
}
