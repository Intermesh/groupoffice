<?php

namespace go\core\orm;

use go\modules\community\test\model\AHasOne;
use go\modules\community\test\model\B;
use PHPUnit\Framework\TestCase;

/**
 * The statements that fetch relations are cached per request. A relation fetched for a read only entity has read only
 * models and lacks the primary keys that saving needs, so an entity fetched to change later in the same request, like
 * Foo/get and Foo/set in one JMAP request, must not get those.
 */
class RelationStatementCacheTest extends TestCase
{
	private ?string $id = null;

	protected function setUp(): void
	{
		$entity = new B();
		$entity->propA = 'relation cache';
		$entity->propB = 'b';
		$entity->hasOne = new AHasOne($entity);
		$entity->hasOne->propA = 'before';
		$this->assertTrue($entity->save(), $entity->getValidationErrorsAsString());
		$this->id = (string) $entity->id;
		Property::clearCachedRelationStmts();
	}

	protected function tearDown(): void
	{
		if (isset($this->id)) {
			B::delete(['id' => $this->id]);
		}
		Property::clearCachedRelationStmts();
	}

	public function testRelationOfAReadOnlyFetchCanBeSavedLater(): void
	{
		$readOnly = B::findById($this->id, [], true);
		$this->assertSame('before', $readOnly->hasOne->propA);

		$entity = B::findById($this->id);
		$entity->hasOne->propA = 'after';
		$this->assertTrue($entity->save(), $entity->getValidationErrorsAsString());

		Property::clearCachedRelationStmts();
		$this->assertSame('after', B::findById($this->id, [], true)->hasOne->propA);
	}

	public function testReadOnlyFetchAfterAWritableOneIsReadOnly(): void
	{
		B::findById($this->id)->hasOne;
		$this->assertTrue(B::findById($this->id, [], true)->hasOne->isReadOnly());
	}
}
