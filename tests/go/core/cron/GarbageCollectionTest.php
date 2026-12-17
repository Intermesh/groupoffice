<?php

namespace go\core\cron;

use go\core\auth\TemporaryState;
use go\core\db\Query;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use PHPUnit\Framework\TestCase;

class GarbageCollectionTest extends TestCase
{
	private $authState;
	private ?int $noteBookId = null;
	/** @var array<int, int> */
	private array $gcModSeqsBefore = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$this->gcModSeqsBefore = (new Query())->select('id, changesGcModSeq')->from('core_entity')
			->fetchMode(\PDO::FETCH_KEY_PAIR)->all();
	}

	protected function tearDown(): void
	{
		(new \ReflectionProperty(GarbageCollection::class, 'changeChunkSize'))->setValue(null, 5000);
		if (isset($this->noteBookId)) {
			NoteBook::delete(['id' => $this->noteBookId]);
			EntityType::push();
		}
		foreach ($this->gcModSeqsBefore as $id => $gcModSeq) {
			go()->getDbConnection()->update('core_entity', ['changesGcModSeq' => $gcModSeq], ['id' => $id])->execute();
		}
		go()->setAuthState($this->authState);
	}

	/**
	 * Removes the old changes in several chunks, also when newer changes lie between them, and keeps the new ones
	 */
	public function testOldChangesAreRemovedInChunks(): void
	{
		(new \ReflectionProperty(GarbageCollection::class, 'changeChunkSize'))->setValue(null, 2);

		$noteBook = new NoteBook();
		$noteBook->name = uniqid('gcbook');
		$this->assertTrue($noteBook->save());
		EntityType::push();
		$this->noteBookId = $noteBook->id;

		$type = Note::entityType();
		$modSeqs = [];
		for ($i = 0; $i < 7; $i++) {
			$note = new Note();
			$note->noteBookId = $noteBook->id;
			$note->name = uniqid('gcnote');
			$note->content = '<p>gc</p>';
			$this->assertTrue($note->save());
			EntityType::push();
			$modSeqs[] = $type->getHighestModSeq();
		}

		// every other change is old: 4 old ones in 2 full chunks, then a last chunk without changes
		$old = [$modSeqs[0], $modSeqs[2], $modSeqs[4], $modSeqs[6]];
		$new = [$modSeqs[1], $modSeqs[3], $modSeqs[5]];
		go()->getDbConnection()->update('core_change', ['createdAt' => new \DateTime('2000-01-01')],
			(new Query())->where('entityTypeId', '=', $type->getId())->andWhere('modSeq', 'IN', $old))->execute();

		$gc = new GarbageCollection();
		(new \ReflectionMethod($gc, 'change'))->invoke($gc);

		$left = array_map('intval', (new Query())->selectSingleValue('modSeq')->from('core_change')
			->where('entityTypeId', '=', $type->getId())
			->andWhere('modSeq', 'IN', $modSeqs)
			->orderBy(['modSeq' => 'ASC'])
			->all());
		$this->assertSame($new, $left);

		$this->assertSame(0, (int) (new Query())->selectSingleValue('COUNT(*)')->from('core_change')
			->where('createdAt', '<', new \DateTime('2001-01-01'))->single());

		$this->assertSame($modSeqs[6], (int) (new Query())->selectSingleValue('changesGcModSeq')->from('core_entity')
			->where('id', '=', $type->getId())->single());
	}
}
