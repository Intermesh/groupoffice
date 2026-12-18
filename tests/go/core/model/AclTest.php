<?php

namespace go\core\model;

use PHPUnit\Framework\TestCase;

class AclTest extends TestCase
{
	/**
	 * The groups of an ACL and the logs of its changes (core_acl_group_changes, core_acl_modseq) are about the ACL
	 * itself: they don't keep it from being collected
	 */
	public function testAnAclWithChangesIsStaleWhenNothingUsesIt(): void
	{
		$acl = new Acl();
		$acl->usedIn = 'test';
		$acl->ownedBy = User::ID_SUPER_ADMIN;
		$acl->addGroup(Group::ID_INTERNAL, Acl::LEVEL_READ);
		$this->assertTrue($acl->save());
		$entityTypeId = User::entityType()->getId();
		go()->getDbConnection()->insert('core_acl_modseq', ['entityTypeId' => $entityTypeId, 'aclId' => $acl->id, 'modSeq' => 1])->execute();

		$this->assertNotFalse(go()->getDbConnection()->selectSingleValue('aclId')->from('core_acl_group_changes')
			->where('aclId', '=', $acl->id)->single(), 'Adding the group is logged');

		$stale = Acl::findStale()->andWhere('core_acl.id', '=', $acl->id);
		$this->assertNotNull((clone $stale)->single());
		$this->assertTrue(Acl::delete($stale));
		$this->assertNull(Acl::findById($acl->id));
		foreach (['core_acl_group_changes', 'core_acl_modseq', 'core_acl_group'] as $table) {
			$this->assertEmpty(go()->getDbConnection()->selectSingleValue('aclId')->from($table)->where('aclId', '=', $acl->id)->single(), $table);
		}
	}

	public function testAnAclInUseIsNotStale(): void
	{
		$aclId = (int) go()->getDbConnection()->selectSingleValue('aclId')->from('core_group')->where('id', '=', Group::ID_INTERNAL)->single();
		$this->assertGreaterThan(0, $aclId);
		$this->assertNull(Acl::findStale()->andWhere('core_acl.id', '=', $aclId)->single());
	}
}
