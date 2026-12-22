<?php

namespace go\modules\community\email\model;

use go\core\auth\TemporaryState;
use go\core\imap\ConnectionSettings;
use go\core\model\Acl;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\email\Module;
use go\modules\community\oauth2client\model\Oauth2Account;
use go\modules\community\oauth2client\model\Oauth2Client;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../legacy/email/fixtures/SharedAccountTrait.php';
require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * The API never returns the passwords and OAuth tokens of an e-mail account. Everyone who may read the account, like
 * a colleague it's shared with, would get them.
 *
 * It also checks the connection settings for go\core\imap and that the old e-mail module uses the entity type of
 * EmailAccount, without connecting to a server.
 */
class EmailAccountTest extends TestCase
{
	use \go\modules\legacy\email\SharedAccountTrait;
	use \go\modules\business\ModuleTablesTrait;

	public static function setUpBeforeClass(): void
	{
		// The tables of the OAuth tokens of e-mail accounts, when the module isn't installed
		self::installModuleTables('community', 'oauth2client', go()->getEnvironment()->getInstallPath() . '/go/modules/community/oauth2client/install/install.sql');
	}

	public static function tearDownAfterClass(): void
	{
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->setUpSharedAccount(Acl::LEVEL_READ);
	}

	protected function tearDown(): void
	{
		if (isset($this->authState)) {
			$this->tearDownSharedAccount();
		}
	}

	public function testPasswordsAreNotReturned(): void
	{
		$this->actAs($this->other->id);
		$account = EmailAccount::findById($this->account->id);
		$this->assertNotNull($account, 'the other user may read the account');

		$arr = $account->toArray();
		$this->assertSame($this->account->username, $arr['username']);
		$this->assertArrayNotHasKey('password', $arr);
		$this->assertArrayNotHasKey('smtpPassword', $arr);
		$this->assertArrayNotHasKey('smtp_password', $arr);

		$schema = EmailAccount::getApiProperties();
		foreach (['password', 'smtpPassword'] as $name) {
			$this->assertArrayHasKey($name, $schema);
			$this->assertNotSame(\go\core\data\Model::PROP_PUBLIC, $schema[$name]['access'] ?? null);
		}
	}

	public function testPasswordCanBeSetAndIsEncrypted(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$account = EmailAccount::findById($this->account->id);
		$account->setValues(['password' => 'new-secret', 'smtpPassword' => 'smtp-secret']);
		$this->assertTrue($account->save(), $account->getValidationErrorsAsString());

		$stored = go()->getDbConnection()->select('password, smtp_password, password_encrypted')->from('em_accounts')->where('id', '=', $this->account->id)->single();
		$this->assertNotSame('new-secret', $stored['password']);
		$this->assertSame('new-secret', \go\core\util\Crypt::decrypt($stored['password']));
		$this->assertSame('smtp-secret', \go\core\util\Crypt::decrypt($stored['smtp_password']));
		$this->assertEquals(2, $stored['password_encrypted']);

		// the old module reads it too
		$this->assertSame('new-secret', \GO\Email\Model\Account::model()->findByPk($this->account->id, false, true)->decryptPassword());
	}

	public function testOAuthTokensAreNotReturned(): void
	{
		$this->actAs($this->owner->id);
		$oauth = new Oauth2Account(EmailAccount::findById($this->account->id));
		$oauth->oauth2ClientId = '1';
		$oauth->token = 'access-token';
		$oauth->refreshToken = 'refresh-token';
		$oauth->expires = time() + 3600;

		$arr = $oauth->toArray();
		$this->assertArrayNotHasKey('token', $arr);
		$this->assertArrayNotHasKey('refreshToken', $arr);
		$this->assertSame('1', $arr['oauth2ClientId']);
		// Still readable in PHP, for connecting to the mail server
		$this->assertSame('access-token', $oauth->token);
	}

	public function testImapConnectionSettingsWithPassword(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$account = EmailAccount::findById($this->account->id);

		$settings = $account->getImapConnectionSettings();
		$this->assertSame('127.0.0.1', $settings->host);
		$this->assertSame(1, $settings->port);
		$this->assertFalse($settings->ssl);
		$this->assertFalse($settings->startTls);
		$this->assertSame('owner', $settings->username);
		$this->assertSame(ConnectionSettings::AUTH_PLAIN, $settings->authMethod);
		$this->assertSame('secret', $settings->getSecret(), 'the decrypted password');

		// The password stays out of dumps, so it doesn't end up in a log
		$this->assertSame('***', $settings->__debugInfo()['secret']);
		$this->assertStringNotContainsString('=> secret', print_r($settings, true));

		$account->setValues(['imapEncryption' => 'ssl', 'port' => 993, 'imapAllowSelfSigned' => true]);
		$settings = $account->getImapConnectionSettings();
		$this->assertTrue($settings->ssl);
		$this->assertFalse($settings->startTls);
		$this->assertSame(993, $settings->port);
		$this->assertTrue($settings->ignoreInvalidCertificates);

		// "tls" is STARTTLS
		$account->setValues(['imapEncryption' => 'tls', 'imapAllowSelfSigned' => false]);
		$settings = $account->getImapConnectionSettings();
		$this->assertFalse($settings->ssl);
		$this->assertTrue($settings->startTls);
		$this->assertFalse($settings->ignoreInvalidCertificates);
	}

	public function testConnectFailsWithoutServer(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$account = EmailAccount::findById($this->account->id);

		// port 1 is closed
		$this->expectException(\Exception::class);
		$this->expectExceptionMessageMatches('/Could not connect to IMAP server 127\.0\.0\.1:1/');
		$account->connectImap();
	}

	public function testImapConnectionSettingsWithOAuth(): void
	{
		// The oauth2client module is there with the tables of setUpBeforeClass()
		$url = go()->getSettings()->URL ?? null;
		$this->actAs(User::ID_SUPER_ADMIN);
		$clientId = null;
		try {
			// Building the provider needs the site URL
			go()->getSettings()->URL = 'http://localhost/';

			$client = new Oauth2Client();
			$client->setValues([
				'name' => uniqid('client'),
				'defaultClientId' => 1, // Google
				'clientId' => 'client-id',
				'clientSecret' => 'client-secret',
				'projectId' => 'project'
			]);
			$this->assertTrue($client->save(), $client->getValidationErrorsAsString());
			$clientId = $client->id;

			// A token that didn't expire, so it isn't refreshed with the provider
			go()->getDbConnection()->insert('oauth2client_account', [
				'accountId' => $this->account->id,
				'oauth2ClientId' => $client->id,
				'token' => 'access-token',
				'refreshToken' => 'refresh-token',
				'expires' => time() + 3600
			])->execute();

			$account = EmailAccount::findById($this->account->id);
			$settings = $account->getImapConnectionSettings();
			$this->assertSame(ConnectionSettings::AUTH_XOAUTH2, $settings->authMethod);
			$this->assertSame('access-token', $settings->getSecret());
			$this->assertSame('owner', $settings->username);

			$this->assertSame(['token' => 'access-token', 'method' => 'googleoauth2'], $account->findOAuth2AccessToken());

			// Without a token it can't log in
			go()->getDbConnection()->update('oauth2client_account', ['token' => null], ['accountId' => $this->account->id])->execute();
			$this->expectExceptionMessageMatches('/OAuth2/');
			EmailAccount::findById($this->account->id)->getImapConnectionSettings();
		} finally {
			go()->getSettings()->URL = $url;
			go()->getDbConnection()->delete('oauth2client_account', ['accountId' => $this->account->id])->execute();
			if ($clientId) {
				Oauth2Client::delete(['id' => $clientId]);
			}
		}
	}

	public function testOldModuleUsesTheEntityTypeOfEmailAccount(): void
	{
		$type = EmailAccount::entityType();
		$this->assertSame('EmailAccount', $type->getName());
		$this->assertSame(EmailAccount::class, $type->getClassName());
		$this->assertEquals(\go\core\model\Module::findByName('community', 'email')->id, $type->getModuleId());

		// The ActiveRecord of the old module, so its new accounts get ACLs of this entity type and no new type is created
		$this->assertSame($type->getId(), \GO\Email\Model\Account::entityType()->getId());
		$this->assertSame($type->getId(), \GO\Email\Model\Account::model()->modelTypeId());
		$this->assertFalse(EntityType::existsByName('Account'));

		$aclEntityTypeId = go()->getDbConnection()->selectSingleValue('entityTypeId')->from('core_acl')->where(['id' => $this->account->acl_id])->single();
		$this->assertEquals($type->getId(), $aclEntityTypeId);
	}

	/**
	 * An upgrade installs the module, which takes over the entity type "Account" of the old module with the same ID
	 */
	public function testEntityTypeOfOldModuleIsAdopted(): void
	{
		$db = go()->getDbConnection();
		$type = EmailAccount::entityType();
		$moduleId = $type->getModuleId();
		$legacyModuleId = $db->selectSingleValue('id')->from('core_module')->where(['name' => 'email', 'package' => null])->single();

		try {
			// as before the upgrade
			$db->update('core_entity', ['moduleId' => $legacyModuleId, 'name' => 'Account', 'clientName' => 'Account'], ['id' => $type->getId()])->execute();

			Module::adoptLegacyAccountEntityType($moduleId);

			$row = $db->select('*')->from('core_entity')->where(['id' => $type->getId()])->single();
			$this->assertEquals($moduleId, $row['moduleId']);
			$this->assertSame('EmailAccount', $row['name']);
			$this->assertSame('EmailAccount', $row['clientName']);

			// Again, as it happens on every install, it changes nothing
			Module::adoptLegacyAccountEntityType($moduleId);
			$this->assertSame(1, (int) $db->selectSingleValue('count(*)')->from('core_entity')->where(['clientName' => 'EmailAccount'])->single());
		} finally {
			$db->update('core_entity', ['moduleId' => $moduleId, 'name' => 'EmailAccount', 'clientName' => 'EmailAccount'], ['id' => $type->getId()])->execute();
			go()->getCache()->delete('entity-types');
		}
	}

	/**
	 * Uninstalling the old module keeps the accounts, identities, labels and links. The new module owns them.
	 */
	public function testOldModuleKeepsSharedTables(): void
	{
		$path = go()->getEnvironment()->getInstallPath();
		$uninstall = file_get_contents($path . '/modules/email/install/uninstall.sql');
		$install = file_get_contents($path . '/modules/email/install/install.sql');
		foreach (Module::SHARED_TABLES as $table) {
			$this->assertDoesNotMatchRegularExpression('/DROP TABLE[^;]*`' . $table . '`/i', $uninstall, $table . ' is dropped by the old module');
			$this->assertDoesNotMatchRegularExpression('/DROP TABLE[^;]*`' . $table . '`/i', $install, $table . ' is dropped when the old module is installed');
		}

		// The new module drops only its own tables when its installation fails: install() runs uninstall.sql then
		$newUninstall = file_get_contents($path . '/go/modules/community/email/install/uninstall.sql');
		foreach (Module::SHARED_TABLES as $table) {
			$this->assertStringNotContainsString('`' . $table . '`', $newUninstall, $table . ' is dropped when the installation of the new module fails');
		}
		$newInstall = file_get_contents($path . '/go/modules/community/email/install/install.sql');
		$this->assertDoesNotMatchRegularExpression('/DROP\s+TABLE|ALTER\s+TABLE/i', $newInstall);

		$this->assertContains('community/email', \GO\Email\EmailModule::get()->depends());
	}

	/**
	 * The labels of the old module, for a user who may read the account
	 */
	public function testLabels(): void
	{
		$db = go()->getDbConnection();
		$db->delete('em_labels', ['account_id' => $this->account->id])->execute();
		$db->insert('em_labels', ['account_id' => $this->account->id, 'name' => 'Urgent', 'flag' => '$Label2', 'color' => 'FF5959', 'default' => 0])->execute();
		$db->insert('em_labels', ['account_id' => $this->account->id, 'name' => 'Later', 'flag' => '$label1', 'color' => '7A7AFF', 'default' => 0])->execute();

		$this->actAs($this->other->id);
		$this->assertSame([
			['keyword' => '$label1', 'name' => 'Later', 'color' => '7A7AFF'],
			['keyword' => '$label2', 'name' => 'Urgent', 'color' => 'FF5959']
		], EmailAccount::findById($this->account->id)->toArray()['labels']);
		$this->assertSame([], (new EmailAccount())->getLabels());
	}

	/**
	 * Labels are changed, added and deleted through Email/set of the account, by who may change the account
	 */
	public function testSetLabels(): void
	{
		$db = go()->getDbConnection();
		$db->delete('em_labels', ['account_id' => $this->account->id])->execute();
		$db->insert('em_labels', ['account_id' => $this->account->id, 'name' => 'Later', 'flag' => '$label1', 'color' => '7A7AFF', 'default' => 0])->execute();
		$db->insert('em_labels', ['account_id' => $this->account->id, 'name' => 'Urgent', 'flag' => '$Label2', 'color' => 'FF5959', 'default' => 0])->execute();
		$controller = new \go\modules\community\email\controller\EmailAccount();
		$id = (string) $this->account->id;
		$labels = fn() => EmailAccount::findById($this->account->id)->getLabels();

		// a user who may only read the account
		$this->actAs($this->other->id);
		$result = $controller->set(['update' => [$id => ['labels' => []]]])->getArray();
		$this->assertArrayHasKey($id, (array) $result['notUpdated'], json_encode($result));
		$this->assertCount(2, $labels());

		$this->actAs($this->owner->id);
		$result = $controller->set(['update' => [$id => ['labels' => [
			['keyword' => '$label2', 'name' => 'Very urgent', 'color' => 'ff0000'],
			['name' => ' Waiting ', 'color' => '59BD59'],
			['name' => 'Read later', 'color' => 'BD7ABD']
		]]]])->getArray();
		$this->assertArrayHasKey($id, (array) $result['updated'], json_encode($result['notUpdated']));
		$this->assertSame([
			['keyword' => '$label4', 'name' => 'Read later', 'color' => 'BD7ABD'],
			['keyword' => '$label2', 'name' => 'Very urgent', 'color' => 'FF0000'],
			['keyword' => '$label3', 'name' => 'Waiting', 'color' => '59BD59']
		], $labels(), 'Later is deleted, the new ones get the next keywords');
		$this->assertNotSame($result['oldState'], $result['newState'], 'clients see that the account changed');

		foreach ([
			'no name' => [['name' => ' ', 'color' => 'FF0000']],
			'no colour' => [['name' => 'Red', 'color' => 'red']],
			'a keyword of no label' => [['keyword' => '$label9', 'name' => 'Red', 'color' => 'FF0000']],
			'a keyword twice' => [['keyword' => '$label2', 'name' => 'A', 'color' => 'FF0000'], ['keyword' => '$label2', 'name' => 'B', 'color' => 'FF0000']],
		] as $case => $invalid) {
			$result = $controller->set(['update' => [$id => ['labels' => $invalid]]])->getArray();
			$this->assertArrayHasKey($id, (array) $result['notUpdated'], $case);
		}
		$this->assertCount(3, $labels(), 'nothing changed');
	}

	/**
	 * Deleting an account through community/email deletes the identities too
	 */
	public function testDeleteRemovesIdentities(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$this->assertNotEmpty(Identity::find()->where(['account_id' => $this->account->id])->all());

		$this->assertTrue(EmailAccount::delete(['id' => $this->account->id]));
		$this->assertEmpty(Identity::find()->where(['account_id' => $this->account->id])->all());
		$this->assertFalse((bool) go()->getDbConnection()->selectSingleValue('id')->from('em_accounts')->where(['id' => $this->account->id])->single());
		unset($this->account);
	}
}
