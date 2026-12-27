<?php

namespace go\modules\business\newsletters\controller;

use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\core\model\Module;
use go\core\model\User;
use go\core\auth\TemporaryState;
use go\modules\business\ModuleRightsTrait;
use go\modules\business\ModuleTablesTrait;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';
require_once __DIR__ . '/../../fixtures/ModuleRightsTrait.php';

/**
 * Users of newsletters share their templates, without managing the module
 */
class TemplatePermissionTest extends TestCase
{
	use ModuleTablesTrait;
	use ModuleRightsTrait;

	public function testUserMayChangeNewsletterTemplates(): void
	{
		$authState = go()->getAuthState();
		$user = null;
		try {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			self::installModuleTables('business', 'newsletters', go()->getEnvironment()->getInstallPath() . '/go/modules/business/newsletters/install/install.sql');
			$name = uniqid('nltpl');
			$user = new User();
			$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			$this->assertTrue($user->save(), $user->getValidationErrorsAsString());
			self::grantModuleRights('business', 'newsletters', $user, []);

			go()->setAuthState(new TemporaryState($user->id));
			$template = new EmailTemplate();
			$template->moduleId = Module::findByName('business', 'newsletters')->id;
			$this->assertSame(Acl::LEVEL_MANAGE, $template->getPermissionLevel());

			$template->moduleId = Module::findByName('community', 'addressbook')->id;
			$this->assertLessThan(Acl::LEVEL_CREATE, $template->getPermissionLevel());
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			if ($user) {
				self::revokeModuleRights('business', 'newsletters', $user);
				User::delete(['id' => $user->id]);
			}
			self::uninstallModuleTables();
			go()->setAuthState($authState);
		}
	}
}
