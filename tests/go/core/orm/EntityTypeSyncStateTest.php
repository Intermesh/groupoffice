<?php

namespace go\core\orm;

use go\core\db\Query;
use PHPUnit\Framework\TestCase;

/**
 * The modSeqs per ACL in core_acl_modseq are reset together with the modSeq of the entity type. Otherwise the state of a
 * user could be higher than the state of the entity type.
 */
class EntityTypeSyncStateTest extends TestCase
{
	private EntityType $typeA;
	private EntityType $typeB;
	private int $aclId;

	protected function setUp(): void
	{
		$this->typeA = EntityType::findByName('A');
		$this->typeB = EntityType::findByName('B');
		$this->aclId = (int) (new Query())->selectSingleValue('id')->from('core_acl')->orderBy(['id' => 'ASC'])->single();

		$this->deleteRows();
		go()->getDbConnection()->insert('core_acl_modseq', [
			['entityTypeId' => $this->typeA->getId(), 'aclId' => $this->aclId, 'modSeq' => 5],
			['entityTypeId' => $this->typeB->getId(), 'aclId' => $this->aclId, 'modSeq' => 7],
		])->execute();
	}

	protected function tearDown(): void
	{
		$this->deleteRows();
	}

	private function deleteRows(): void
	{
		go()->getDbConnection()->delete('core_acl_modseq', (new Query())
			->where('entityTypeId', 'IN', [$this->typeA->getId(), $this->typeB->getId()]))
			->execute();
	}

	private function modSeqs(): array
	{
		return (new Query())
			->select('entityTypeId, modSeq')
			->from('core_acl_modseq')
			->where('entityTypeId', 'IN', [$this->typeA->getId(), $this->typeB->getId()])
			->fetchMode(\PDO::FETCH_KEY_PAIR)
			->all();
	}

	public function testResetSyncStateDeletesOnlyItsOwnAclModSeqs(): void
	{
		$this->typeA->resetSyncState();

		$this->assertSame([$this->typeB->getId() => 7], $this->modSeqs());
	}

	public function testResetSyncStateWithoutTableDoesNotFail(): void
	{
		// An update that runs before the table is created can reset the sync state
		go()->getDbConnection()->exec('RENAME TABLE core_acl_modseq TO core_acl_modseq_test_backup');
		try {
			$this->typeA->resetSyncState();
		} finally {
			go()->getDbConnection()->exec('RENAME TABLE core_acl_modseq_test_backup TO core_acl_modseq');
		}

		$this->assertSame([$this->typeA->getId() => 5, $this->typeB->getId() => 7], $this->modSeqs());
	}

	private function gcModSeq(EntityType $type): int
	{
		return (int) (new Query())->selectSingleValue('changesGcModSeq')->from('core_entity')
			->where('id', '=', $type->getId())->single();
	}

	public function testResetSyncStateResetsGarbageCollectedModSeq(): void
	{
		// the modSeqs start at 0 again, so new states must not be rejected as removed by the garbage collector
		go()->getDbConnection()->update('core_entity', ['changesGcModSeq' => 100],
			['id' => [$this->typeA->getId(), $this->typeB->getId()]])->execute();
		try {
			$this->typeA->resetSyncState();

			$this->assertSame(0, $this->gcModSeq($this->typeA));
			$this->assertSame(100, $this->gcModSeq($this->typeB));
		} finally {
			go()->getDbConnection()->update('core_entity', ['changesGcModSeq' => 0],
				['id' => [$this->typeA->getId(), $this->typeB->getId()]])->execute();
		}
	}

	public function testResetSyncStateWithoutColumnDoesNotFail(): void
	{
		// An update that runs before the column is created can reset the sync state
		go()->getDbConnection()->exec('ALTER TABLE core_entity RENAME COLUMN changesGcModSeq TO changesGcModSeqTestBackup');
		try {
			$this->typeA->resetSyncState();
		} finally {
			go()->getDbConnection()->exec('ALTER TABLE core_entity RENAME COLUMN changesGcModSeqTestBackup TO changesGcModSeq');
		}

		$this->assertSame([$this->typeB->getId() => 7], $this->modSeqs());
	}
}
