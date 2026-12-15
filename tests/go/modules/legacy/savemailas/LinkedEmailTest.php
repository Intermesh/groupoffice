<?php
namespace go\modules\legacy\savemailas;

use GO\Savemailas\Model\LinkedEmail;
use PHPUnit\Framework\TestCase;

/**
 * Linked e-mail keeps the ACL of the item it was first linked to. When that item is deleted, the ACL is gone and the
 * search record can't be saved. Such e-mail is skipped in the search instead of failing #38444
 */
class LinkedEmailTest extends TestCase
{
	protected function setUp(): void
	{
		if(!class_exists(LinkedEmail::class)) {
			$this->markTestSkipped('The savemailas module is required');
		}
	}

	private function cacheAttributes(?int $aclId)
	{
		$email = new LinkedEmail();
		$email->acl_id = $aclId;
		$email->subject = 'Linked';
		$method = new \ReflectionMethod(LinkedEmail::class, 'getCacheAttributes');
		return $method->invoke($email);
	}

	public function testSkipsMissingAcl(): void
	{
		$missing = (int) go()->getDbConnection()->selectSingleValue('max(id)')->from('core_acl')->single() + 1000;

		$this->assertFalse($this->cacheAttributes($missing));
		$this->assertFalse($this->cacheAttributes(0));
	}

	public function testIndexesExistingAcl(): void
	{
		$aclId = (int) go()->getDbConnection()->selectSingleValue('min(id)')->from('core_acl')->single();

		$attributes = $this->cacheAttributes($aclId);
		$this->assertIsArray($attributes);
		$this->assertEquals('Linked', $attributes['name']);
	}

	/**
	 * "Check database" gives an e-mail without ACL the ACL of a linked item, also when that item has no search record,
	 * like the folder of a ticket #38444
	 */
	public function testCheckDatabaseTakesAclOfLinkedItemWithoutSearchRecord(): void
	{
		go()->setAuthState(new \go\core\auth\TemporaryState(1));
		\GO::session()->setCurrentUser(1);
		if (!\GO::modules()->isInstalled('savemailas')) {
			\GO\Base\Model\Module::install('savemailas');
		}

		$noteBook = new \go\modules\community\notes\model\NoteBook();
		$noteBook->name = 'Linked e-mail ACL test';
		$this->assertTrue($noteBook->save());

		$note = new \go\modules\community\notes\model\Note();
		$note->noteBookId = $noteBook->id;
		$note->name = 'Linked e-mail ACL test';
		$note->content = '';
		$this->assertTrue($note->save());

		$email = new LinkedEmail();
		$email->user_id = 1;
		$email->subject = 'Linked e-mail ACL test';
		$email->from = 'from@example.com';
		$email->to = 'to@example.com';
		$email->time = time();
		$email->path = 'email/test/missing.eml';
		$email->uid = 'linked-email-acl-test';
		$email->acl_id = $noteBook->findAclId();
		$this->assertTrue($email->save(true));

		\go\core\model\Link::create($email, $note);

		$db = go()->getDbConnection();
		$db->update('em_links', ['acl_id' => 0], ['id' => $email->id])->execute();
		$db->delete('core_search', ['entityId' => $note->id, 'entityTypeId' => $note::entityType()->getId()])->execute();

		$email = LinkedEmail::model()->findByPk($email->id, false, true, true);
		$this->assertEquals(0, $email->acl_id);

		ob_start();
		try {
			$email->checkDatabase();
		} finally {
			ob_end_clean();
		}

		$email = LinkedEmail::model()->findByPk($email->id, false, true, true);
		$this->assertEquals($noteBook->findAclId(), $email->acl_id);
	}
}
