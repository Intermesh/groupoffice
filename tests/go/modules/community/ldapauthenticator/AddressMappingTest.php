<?php

namespace go\modules\community\ldapauthenticator;

use go\core\auth\TemporaryState;
use go\core\model\User;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/ArchiveMappingTest.php';

/**
 * The address keys of the ldapMapping config add an address to the user's contact
 */
class AddressMappingTest extends TestCase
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

		go()->setAuthState(new TemporaryState(1));

		$username = uniqid('ldapaddress');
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

	private function sync(array $mapping): Address
	{
		go()->setConfig(array_merge($this->config, ['ldapMapping' => $mapping]));

		$record = new ArchiveMappingTestRecord([
			'cn' => [$this->user->displayName],
			'mail' => [$this->user->email],
			'street' => ['Street 1'],
			'l' => ['Den Bosch']
		]);

		$user = User::findById($this->user->id);
		Module::ldapRecordToUser($user->username, $record, $user);
		if ($user->isModified()) {
			$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));
		}

		$addresses = Contact::findForUser($this->user->id)->addresses;
		$this->assertCount(1, $addresses);
		return $addresses[0];
	}

	public function testAddressTypeIsMapped(): void
	{
		$address = $this->sync([
			'email' => 'mail',
			'address' => 'street',
			'city' => 'l',
			'addressType' => function ($record) {
				return Address::TYPE_HOME;
			}
		]);

		$this->assertEquals('Street 1', $address->address);
		$this->assertEquals('Den Bosch', $address->city);
		$this->assertEquals(Address::TYPE_HOME, $address->type);
	}

	public function testAddressWithoutTypeIsAdded(): void
	{
		$address = $this->sync([
			'email' => 'mail',
			'address' => 'street',
			'city' => 'l'
		]);

		$this->assertEquals('Street 1', $address->address);
	}
}
