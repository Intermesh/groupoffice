<?php

namespace go\modules\community\ldapauthenticator;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\addressbook\model\Date;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ArchiveMappingTest.php';

/**
 * The "birthday" key of the ldapMapping config sets the birthday of the user's contact #1650
 */
class BirthdayMappingTest extends TestCase
{
	private array $config;
	private $authState;
	private ?User $user = null;

	public static function setUpBeforeClass(): void
	{
		if (!go()->getModule('community', 'ldapauthenticator')) {
			self::assertNotFalse(Module::get()->install(), 'Could not install ldapauthenticator module');
		}
	}

	protected function setUp(): void
	{
		$this->config = go()->getConfig();
		$this->authState = go()->getAuthState();

		go()->setConfig(array_merge($this->config, ['ldapMapping' => [
			'email' => 'mail',
			'birthday' => 'extensionAttribute1'
		]]));

		go()->setAuthState(new TemporaryState(1));

		$username = uniqid('ldapbirthday');
		$this->user = new User();
		$this->user->setValues([
			'username' => $username,
			'displayName' => $username,
			'email' => $username . '@example.com',
			'password' => 'Pa55word!!xyz'
		]);
		$this->assertTrue($this->user->save(), var_export($this->user->getValidationErrors(), true));
	}

	protected function tearDown(): void
	{
		go()->setConfig($this->config);
		go()->setAuthState($this->authState);

		if ($this->user) {
			User::delete(['id' => $this->user->id]);
		}
	}

	private function sync(?string $birthday): User
	{
		$attrs = [
			'cn' => [$this->user->displayName],
			'mail' => [$this->user->email]
		];
		if (isset($birthday)) {
			$attrs['extensionattribute1'] = [$birthday];
		}

		$user = User::findById($this->user->id);
		Module::ldapRecordToUser($user->username, new ArchiveMappingTestRecord($attrs), $user);
		if ($user->isModified()) {
			$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		}
		return $user;
	}

	/**
	 * @return string[] The birthdays of the user's contact as Y-m-d
	 */
	private function birthdays(): array
	{
		$contact = Contact::findForUser($this->user->id);
		$birthdays = [];
		foreach ($contact->dates as $date) {
			if ($date->type == Date::TYPE_BIRTHDAY) {
				$birthdays[] = $date->date->format('Y-m-d');
			}
		}
		return $birthdays;
	}

	public static function formatProvider(): array
	{
		return [
			'ISO date' => ['1980-01-31'],
			'GeneralizedTime' => ['19800131000000Z'],
			'GeneralizedTime with fraction' => ['19800131120000.0Z'],
			'Date only' => ['19800131'],
		];
	}

	#[DataProvider('formatProvider')]
	public function testBirthdayIsSet(string $value): void
	{
		$this->sync($value);
		$this->assertEquals(['1980-01-31'], $this->birthdays());
	}

	public function testBirthdayIsUpdatedOnce(): void
	{
		$this->sync('1980-01-31');
		$this->sync('1981-02-28');

		$this->assertEquals(['1981-02-28'], $this->birthdays(), "The sync must change the birthday, not add another one");
	}

	public function testUnchangedBirthdayDoesNotModifyContact(): void
	{
		$this->sync('1980-01-31');

		$user = User::findById($this->user->id);
		$contact = Contact::findForUser($user->id);
		$modSeq = go()->getDbConnection()->selectSingleValue('modifiedAt')->from('addressbook_contact')->where('id', '=', $contact->id)->single();

		sleep(1);
		$this->sync('19800131000000Z');

		$modSeqAfter = go()->getDbConnection()->selectSingleValue('modifiedAt')->from('addressbook_contact')->where('id', '=', $contact->id)->single();
		$this->assertEquals($modSeq, $modSeqAfter, "A sync without changes must not save the contact");
		$this->assertEquals(['1980-01-31'], $this->birthdays());
	}

	public function testInvalidBirthdayIsSkipped(): void
	{
		$this->sync('1980-01-31');
		$this->sync('not a date');

		$this->assertEquals(['1980-01-31'], $this->birthdays());
	}

	public function testMissingBirthdayLeavesExistingOne(): void
	{
		$this->sync('1980-01-31');
		$this->sync(null);

		$this->assertEquals(['1980-01-31'], $this->birthdays());
	}
}
