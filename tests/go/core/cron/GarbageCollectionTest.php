<?php

namespace go\core\cron;

use go\core\db\Query;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

class GarbageCollectionTest extends TestCase
{
	/**
	 * The changes are removed in chunks of 1000, until none older than syncChangesMaxAge are left
	 */
	public function testOldChangesAreRemovedInChunks(): void
	{
		$entityTypeId = User::entityType()->getId();
		$db = go()->getDbConnection();
		$gcModSeqBefore = (int) $db->selectSingleValue('changesGcModSeq')->from('core_entity')
			->where('id', '=', $entityTypeId)->single();
		// a mod sequence far above the real ones, so these changes can be told apart
		$modSeq = 2000000000;

		try {
			$values = [];
			for ($i = 1; $i <= 2500; $i++) {
				$values[] = "('gc-test-" . $i . "', " . $entityTypeId . ", " . ($modSeq + $i) . ", '2000-01-01 00:00:00')";
			}
			$values[] = "('gc-test-new', " . $entityTypeId . ", " . ($modSeq + 2501) . ", UTC_TIMESTAMP())";
			$db->exec("INSERT INTO core_change (entityId, entityTypeId, modSeq, createdAt) VALUES " . implode(',', $values));

			$gc = new GarbageCollection();
			(new \ReflectionMethod($gc, 'change'))->invoke($gc);

			$left = (new Query())->selectSingleValue('entityId')->from('core_change')
				->where('entityTypeId', '=', $entityTypeId)->andWhere('modSeq', '>', $modSeq)->all();
			$this->assertSame(['gc-test-new'], $left);
			$this->assertSame($modSeq + 2500, (int) $db->selectSingleValue('changesGcModSeq')->from('core_entity')
				->where('id', '=', $entityTypeId)->single());
		} finally {
			$db->delete('core_change', (new Query())->where('entityTypeId', '=', $entityTypeId)
				->andWhere('modSeq', '>', $modSeq))->execute();
			$db->update('core_entity', ['changesGcModSeq' => $gcModSeqBefore], ['id' => $entityTypeId])->execute();
		}
	}
}
