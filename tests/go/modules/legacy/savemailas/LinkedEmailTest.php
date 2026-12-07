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
}
