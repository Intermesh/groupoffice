<?php

namespace go\modules\community\email\model;

use go\core\auth\TemporaryState;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

/**
 * The user property mailSettings: which program writes e-mail started from other modules
 */
class UserSettingsTest extends TestCase
{
	/**
	 * @var User[] By name
	 */
	private array $users = [];

	protected function setUp(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		foreach (['desktop', 'composer', 'chosen'] as $name) {
			$username = uniqid('eus' . $name);
			$user = new User();
			$user->setValues(['username' => $username, 'displayName' => $username, 'email' => $username . '@example.com',
				'password' => 'Pa55word!!xyz']);
			$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
			$this->users[$name] = $user;
		}
	}

	protected function tearDown(): void
	{
		$ids = array_map(fn(User $user) => $user->id, $this->users);
		go()->getDbConnection()->delete('go_settings', ['user_id' => $ids, 'name' => ['use_desktop_composer', 'email_skip_unknown_recipients']])->execute();
		User::delete(['id' => $ids]);
		$this->users = [];
	}

	private function mailClient(string $name): string
	{
		return User::findById($this->users[$name]->id)->mailSettings->mailClient;
	}

	/**
	 * Without a choice the old e-mail module writes, as before the new module came
	 */
	public function testDefault(): void
	{
		$this->assertSame(UserSettings::CLIENT_LEGACY, $this->mailClient('composer'));
	}

	public function testChoose(): void
	{
		$user = User::findById($this->users['chosen']->id);
		$user->setValues(['mailSettings' => ['mailClient' => UserSettings::CLIENT_EMAIL]]);
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
		$this->assertSame(UserSettings::CLIENT_EMAIL, $this->mailClient('chosen'));
	}

	/**
	 * Threads are collapsed by default, and turning it off, as the e-mail client does with only this property, keeps the
	 * other settings
	 */
	public function testCollapseThreads(): void
	{
		$this->assertTrue(User::findById($this->users['chosen']->id)->mailSettings->collapseThreads);

		$user = User::findById($this->users['chosen']->id);
		$user->setValues(['mailSettings' => ['mailClient' => UserSettings::CLIENT_EMAIL]]);
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());

		$user = User::findById($this->users['chosen']->id);
		$user->setValues(['mailSettings' => ['collapseThreads' => false]]);
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());

		$settings = User::findById($this->users['chosen']->id)->mailSettings;
		$this->assertFalse($settings->collapseThreads);
		$this->assertSame(UserSettings::CLIENT_EMAIL, $settings->mailClient);
	}

	public function testListView(): void
	{
		$this->assertSame(UserSettings::VIEW_COMPACT, User::findById($this->users['chosen']->id)->mailSettings->listView);

		$user = User::findById($this->users['chosen']->id);
		$user->setValues(['mailSettings' => ['listView' => UserSettings::VIEW_TABLE]]);
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
		$this->assertSame(UserSettings::VIEW_TABLE, User::findById($this->users['chosen']->id)->mailSettings->listView);

		$user = User::findById($this->users['chosen']->id);
		$user->setValues(['mailSettings' => ['listView' => 'cards']]);
		$this->assertFalse($user->save());
	}

	public function testUnknownClient(): void
	{
		$user = User::findById($this->users['chosen']->id);
		$user->setValues(['mailSettings' => ['mailClient' => 'outlook']]);
		$this->assertFalse($user->save());
		$this->assertSame(UserSettings::CLIENT_LEGACY, $this->mailClient('chosen'));
	}

	/**
	 * The choice for the desktop program of the old module is copied once, and doesn't replace a choice that was made
	 */
	public function testCopyLegacyChoice(): void
	{
		foreach (['desktop' => '1', 'composer' => '0', 'chosen' => '1'] as $name => $value) {
			go()->getDbConnection()->replace('go_settings', ['user_id' => $this->users[$name]->id, 'name' => 'use_desktop_composer', 'value' => $value])->execute();
		}
		$chosen = User::findById($this->users['chosen']->id);
		$chosen->setValues(['mailSettings' => ['mailClient' => UserSettings::CLIENT_EMAIL]]);
		$this->assertTrue($chosen->save());
		// like right after the table was made: saving a user made a row
		go()->getDbConnection()->delete('email_user_settings', ['userId' => [$this->users['desktop']->id, $this->users['composer']->id]])->execute();

		UserSettings::copyLegacyChoice();
		UserSettings::copyLegacyChoice();

		$this->assertSame(UserSettings::CLIENT_DESKTOP, $this->mailClient('desktop'));
		$this->assertSame(UserSettings::CLIENT_LEGACY, $this->mailClient('composer'));
		$this->assertSame(UserSettings::CLIENT_EMAIL, $this->mailClient('chosen'));
	}

	/**
	 * "Don't show this window next time" of the unknown recipients of the old module is copied, also for users who
	 * have settings already
	 */
	public function testCopyLegacySkipUnknown(): void
	{
		$db = go()->getDbConnection();
		foreach (['desktop' => '1', 'composer' => '0', 'chosen' => '1'] as $name => $value) {
			$db->replace('go_settings', ['user_id' => $this->users[$name]->id, 'name' => 'email_skip_unknown_recipients', 'value' => $value])->execute();
		}
		$chosen = User::findById($this->users['chosen']->id);
		$chosen->setValues(['mailSettings' => ['mailClient' => UserSettings::CLIENT_EMAIL]]);
		$this->assertTrue($chosen->save());
		$db->delete('email_user_settings', ['userId' => [$this->users['desktop']->id, $this->users['composer']->id]])->execute();

		UserSettings::copyLegacySkipUnknown();

		$ask = fn(string $name) => User::findById($this->users[$name]->id)->mailSettings->askUnknownRecipients;
		$this->assertFalse($ask('desktop'));
		$this->assertTrue($ask('composer'));
		$this->assertFalse($ask('chosen'));
		$this->assertSame(UserSettings::CLIENT_EMAIL, $this->mailClient('chosen'), 'the other settings stay');
	}
}
