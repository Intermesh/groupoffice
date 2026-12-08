<?php
namespace go\core\jmap;

use go\core\controller\User as UserController;
use go\core\jmap\exception\InvalidArguments;
use go\modules\community\test\controller\B as BController;
use go\modules\community\test\model\B;
use PHPUnit\Framework\TestCase;

class EntityControllerTest extends TestCase {	

  public function testOtherModelSave() {

    $bController = new BController();

    $result = $bController->set([
      "create" => [
        "client-id" => [
          'propA' => 'testOtherA',
          'propB' => 'testOtherB',
	        'propE' => 'testOtherE',
          'testSaveOtherModel' => true //this will make it create a second model
        ],
	      "client-id2" => [
		      'propA' => 'testOtherA',
		      'propB' => 'testOtherB',
		      'propE' => 'testOtherE',
		      'testSaveOtherModel' => true //this will make it create a second model
	      ]
      ]
    ]);


    $this->assertEquals(4, isset($result['created']) ? count($result['created']) : false);

    $createdIds = array_map(function($mod){return $mod['id'];}, $result['created']);
    sort($createdIds);

    $result = $bController->changes([
      "sinceState" => $result['oldState']
    ]);

    sort($result['changed']);

    $this->assertEquals(4, isset($result['changed']) ? count($result['changed']) : false);
    $this->assertEquals($createdIds, $result['changed']);


	  $bController = new BController();

		$id = $createdIds[0];
	  $result = $bController->set([
		  "update" => [
			  "$id" => [
				  'map' => [
						$createdIds[1] => ['description' => 'link'],
				    $createdIds[2] => ['description' => 'link']
				  ]
			  ]
		  ]
	  ]);

		$this->assertArrayHasKey($id, $result['updated']);


		// With JSON Patch object
	  $result = $bController->set([
		  "update" => [
			  "$id" => [
				  '/map/' .  $createdIds[2] . '/description' => 'patched link'
				  ]
			  ]
	  ]);

	  $this->assertArrayHasKey($id, $result['updated']);


		$model = B::findById($id);

		$this->assertEquals('patched link', $model->map[$createdIds[2]]->description);
		$this->assertCount(2, $model->map);
  }

	/**
	 * A user may be allowed to create an item they can't read. The item is saved, so the create must succeed with only
	 * its ID instead of an error, which would make the client create it again.
	 */
	public function testCreateWithoutReadPermissionReturnsOnlyId(): void
	{
		$bController = new class extends BController {
			protected function canRead(Entity $entity): bool
			{
				return false;
			}
		};

		$result = $bController->set([
			'create' => [
				'b' => ['propA' => 'unreadableA', 'propB' => 'unreadableB', 'propE' => 'unreadableE']
			]
		]);

		$this->assertEmpty($result['notCreated'] ?? null, json_encode($result));
		$this->assertSame(['id'], array_keys($result['created']['b']), json_encode($result));

		$id = $result['created']['b']['id'];
		$this->assertNotNull(B::findById($id), 'The item was saved');
		B::delete(['id' => $id]);
	}

	/**
	 * Clients that read "destroyed", like the GOUI data sources, must see entities that were destroyed elsewhere
	 */
	public function testChangesReturnDestroyed(): void
	{
		$controller = new BController();
		$set = $controller->set(['create' => ['c1' => ['propA' => 'destroyedA', 'propB' => 'destroyedB', 'propE' => 'destroyedE']]])->getArray();
		$id = $set['created']['c1']['id'];

		$destroy = $controller->set(['destroy' => [$id]])->getArray();
		$this->assertContains($id, $destroy['destroyed']);

		$changes = $controller->changes(['sinceState' => $destroy['oldState']])->getArray();
		$this->assertContains($id, $changes['destroyed']);
		$this->assertContains($id, $changes['removed']);
		$this->assertNotContains($id, $changes['updated']);
	}

	public function testResultReference() {

		$router = new Router();
		$router->run([
			['B/query', ["limit" => 3], "r1"],
			['B/get', ["#ids" => ["resultOf"=> "r1", "path" => "/ids"]], "r2"]
		], false);

		$data = Response::get()->getData();

		$this->assertEquals("B/get", $data[1][0]);
		$this->assertIsArray($data[1][1]['list']);

	}


	public function testGetWithReadableProperties(): void
	{
		$result = (new UserController())->get(['ids' => [1], 'properties' => ['id', 'username']]);

		$this->assertCount(1, $result['list']);
		$this->assertSame([], $result['notFound']);
		$this->assertArrayHasKey('username', $result['list'][0]);
	}

	/**
	 * A property that doesn't exist must fail the call with "invalidArguments", not return the existing entity as
	 * "notFound"
	 */
	public function testGetWithUnknownPropertyIsInvalidArguments(): void
	{
		$this->expectException(InvalidArguments::class);
		$this->expectExceptionMessage('doesNotExist');

		(new UserController())->get(['ids' => [1], 'properties' => ['username', 'doesNotExist']]);
	}

	public function testGetWithPropertiesNotAnArrayIsInvalidArguments(): void
	{
		$this->expectException(InvalidArguments::class);

		(new UserController())->get(['ids' => [1], 'properties' => 'username']);
	}

	/**
	 * A value of the wrong type fails for that entity only, like a creation ID reference that couldn't be resolved
	 */
	public function testWrongValueTypeIsInvalidProperty(): void
	{
		$controller = new \go\modules\community\notes\controller\NoteBook();

		// A typed property
		$result = $controller->set(['create' => [
			'bad' => ['name' => ['not', 'a', 'string']],
			'good' => ['name' => 'Value type test'],
		]]);
		$goodId = $result['created']['good']['id'] ?? null;

		try {
			$this->assertNotNull($goodId, 'The other entity of the call is still created');
			$this->assertSame('invalidProperties', $result['notCreated']['bad']->type);
			$this->assertSame(['name'], $result['notCreated']['bad']->properties);
			$this->assertStringNotContainsString('/', (string) $result['notCreated']['bad']->description, 'No server paths');

			$result = $controller->set(['update' => [$goodId => ['name' => ['x']]]]);
			$this->assertSame(['name'], $result['notUpdated'][$goodId]->properties);
		} finally {
			if ($goodId) {
				\go\modules\community\notes\model\NoteBook::delete(['id' => $goodId]);
			}
		}

		// A setter with a typed parameter
		$result = (new \go\core\controller\Link())->set(['create' => ['bad' => ['fromEntity' => ['x']]]]);
		$this->assertSame(['fromEntity'], $result['notCreated']['bad']->properties);
	}
}
