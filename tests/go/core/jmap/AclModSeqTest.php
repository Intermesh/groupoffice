<?php

namespace go\core\jmap;

use go\core\auth\TemporaryState;
use go\core\db\Query;
use go\core\model\User;
use go\core\orm\EntityType;
use go\core\util\DateTime;
use go\modules\community\notes\model\Note;
use go\modules\community\notes\model\NoteBook;
use go\modules\community\test\model\B;
use PHPUnit\Framework\TestCase;

/**
 * A push stores the modSeq per ACL in core_acl_modseq, so the JMAP state can be calculated per user.
 */
class AclModSeqTest extends TestCase
{
	private $authState;
	private NoteBook $noteBook;

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		$this->noteBook = new NoteBook();
		$this->noteBook->name = uniqid('aclmodseq');
		$this->assertTrue($this->noteBook->save());
		EntityType::push();
	}

	protected function tearDown(): void
	{
		NoteBook::delete(['id' => $this->noteBook->id]);
		EntityType::push();
		go()->setAuthState($this->authState);
	}

	private function saveNote(): Note
	{
		$note = new Note();
		$note->noteBookId = $this->noteBook->id;
		$note->name = uniqid('note');
		$note->content = "<p>test</p>";
		$this->assertTrue($note->save());
		EntityType::push();

		return $note;
	}

	private function aclModSeq(EntityType $type, int $aclId): ?int
	{
		$modSeq = (new Query())
			->selectSingleValue('modSeq')
			->from('core_acl_modseq')
			->where(['entityTypeId' => $type->getId(), 'aclId' => $aclId])
			->single();

		return $modSeq === false || $modSeq === null ? null : (int) $modSeq;
	}

	private function highestModSeqFromDb(EntityType $type): int
	{
		return (int) (new Query())
			->selectSingleValue('highestModSeq')
			->from('core_entity')
			->where('id', '=', $type->getId())
			->single();
	}

	public function testPushStoresModSeqPerAcl(): void
	{
		$this->saveNote();

		$type = Note::entityType();
		$this->assertSame($this->highestModSeqFromDb($type), $this->aclModSeq($type, $this->noteBook->findAclId()));
	}

	public function testModSeqIsNeverLowered(): void
	{
		$type = Note::entityType();
		$aclId = $this->noteBook->findAclId();
		$this->saveNote();

		go()->getDbConnection()->update('core_acl_modseq', ['modSeq' => 999999999],
			['entityTypeId' => $type->getId(), 'aclId' => $aclId])->execute();

		$this->saveNote();

		$this->assertSame(999999999, $this->aclModSeq($type, $aclId));
	}

	public function testEntityWithoutAclStoresNothing(): void
	{
		$b = new B();
		$b->propA = uniqid();
		$b->propB = uniqid();
		$b->createdAt = new DateTime();
		$this->assertTrue($b->save());
		EntityType::push();

		try {
			$count = (new Query())
				->selectSingleValue('COUNT(*)')
				->from('core_acl_modseq')
				->where('entityTypeId', '=', B::entityType()->getId())
				->single();
			$this->assertSame(0, (int) $count);
		} finally {
			B::delete(['id' => $b->id]);
			EntityType::push();
		}
	}
}
