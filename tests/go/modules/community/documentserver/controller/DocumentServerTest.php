<?php
namespace go\modules\community\documentserver\controller;

use go\core\exception\Forbidden;
use PHPUnit\Framework\TestCase;

/**
 * Only users with the "mayManage" right of the module may ask which document server is configured
 *
 * The controller requires a license, which the tests don't have, so it's created without its constructor.
 */
class DocumentServerTest extends TestCase
{
	private function controller(bool $mayManage): DocumentServer
	{
		$controller = (new \ReflectionClass(DocumentServer::class))->newInstanceWithoutConstructor();
		$rights = new \ReflectionProperty(\go\core\Controller::class, 'rights');
		$rights->setValue($controller, (object) ['mayRead' => true, 'mayEdit' => true, 'mayManage' => $mayManage]);
		return $controller;
	}

	public function testBackendNeedsMayManage(): void
	{
		$this->expectException(Forbidden::class);
		$this->controller(false)->backend([]);
	}
}
