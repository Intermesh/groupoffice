<?php

namespace go\modules\legacy\site;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\business\ModuleTablesTrait;
use GO\Site\Model\Content;
use GO\Site\Model\Menu;
use GO\Site\Model\MenuItem;
use GO\Site\Model\Site;

require_once __DIR__ . '/../../../business/fixtures/ModuleTablesTrait.php';

/**
 * Two websites with content and a menu. The writer may write and delete on both, the reader may only read the first one.
 */
trait SiteTrait
{
	use ModuleTablesTrait;

	private $authState;
	private bool $ignoreAcl;
	private bool $disableModelCache;
	private ?string $requestMethod;
	/** @var User[] */
	private array $users = [];
	/** @var Site[] */
	private array $sites = [];
	/** @var Content[] */
	private array $contents = [];
	/** @var Menu[] */
	private array $menus = [];
	/** @var MenuItem[] */
	private array $items = [];

	private function setUpSites(): void
	{
		$this->authState = go()->getAuthState();
		$this->ignoreAcl = \GO::$ignoreAclPermissions;
		$this->disableModelCache = \GO::$disableModelCache;
		$this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;

		// Models remember the permission level of the user they were first used by
		\GO::$disableModelCache = true;
		\GO::$ignoreAclPermissions = false;

		$this->actAs(User::ID_SUPER_ADMIN);
		$this->installModuleTables(null, 'site', go()->getEnvironment()->getInstallPath() . '/modules/site/install/install.sql');

		foreach (['writer', 'reader', 'none'] as $name) {
			$username = uniqid($name);
			$user = new User();
			$user->setValues([
				'username' => $username,
				'displayName' => $username,
				'email' => $username . '@example.com',
				'password' => 'Pa55word!!xyz'
			]);
			$this->assertTrue($user->save(), var_export($user->getValidationErrors(), true));
			$this->users[$name] = $user;
		}

		foreach ([0, 1] as $i) {
			$site = new Site();
			$site->name = 'Site ' . $i;
			$site->domain = 'site' . $i . '.example.com';
			$site->module = 'site';
			$site->language = 'en';
			$this->assertTrue($site->save(), var_export($site->getValidationErrors(), true));
			$this->sites[$i] = $site;

			$acl = Acl::findById($site->acl_id);
			foreach ($acl->groups as $group) {
				$acl->removeGroup($group->groupId);
			}
			$acl->addGroup($this->users['writer']->getPersonalGroup()->id, Acl::LEVEL_DELETE);
			if ($i == 0) {
				$acl->addGroup($this->users['reader']->getPersonalGroup()->id, Acl::LEVEL_READ);
			}
			$this->assertTrue($acl->save());

			$content = new Content();
			$content->site_id = $site->id;
			$content->title = 'Content ' . $i;
			$content->slug = 'content' . $i;
			$this->assertTrue($content->save(), var_export($content->getValidationErrors(), true));
			$this->contents[$i] = $content;

			$menu = new Menu();
			$menu->site_id = $site->id;
			$menu->label = 'Menu ' . $i;
			$menu->menu_slug = 'menu' . $i;
			$this->assertTrue($menu->save());
			$this->menus[$i] = $menu;

			$item = new MenuItem();
			$item->menu_id = $menu->id;
			$item->label = 'Item ' . $i;
			$this->assertTrue($item->save());
			$this->items[$i] = $item;
		}
	}

	private function tearDownSites(): void
	{
		$_POST = $_REQUEST = [];
		if (isset($this->requestMethod)) {
			$_SERVER['REQUEST_METHOD'] = $this->requestMethod;
		} else {
			unset($_SERVER['REQUEST_METHOD']);
		}
		$this->actAs(User::ID_SUPER_ADMIN);
		\GO::$ignoreAclPermissions = true;
		foreach ($this->sites as $site) {
			go()->getDbConnection()->delete('site_menu', ['site_id' => $site->id])->execute();
			go()->getDbConnection()->delete('site_content', ['site_id' => $site->id])->execute();
			$site->delete(true);
		}
		if ($this->users) {
			User::delete(['id' => array_map(fn($u) => $u->id, array_values($this->users))]);
		}
		$this->uninstallModuleTables();
		\GO::$ignoreAclPermissions = $this->ignoreAcl;
		\GO::$disableModelCache = $this->disableModelCache;
		go()->setAuthState($this->authState);
		\go\core\orm\Entity::clearCache();
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	/**
	 * Run a controller action as a user, with the parameters as POST or GET request
	 */
	private function runAction(string $user, string $controller, string $action, array $params, bool $post = true): ?array
	{
		$this->actAs($this->users[$user]->id);
		$_SERVER['REQUEST_METHOD'] = $post ? 'POST' : 'GET';
		$_REQUEST = $params;
		$_POST = $post ? $params : [];

		$method = new \ReflectionMethod($controller, 'action' . $action);
		$args = [];
		foreach ($method->getParameters() as $parameter) {
			$args[] = $parameter->getName() == 'params' ? $params : ($params[$parameter->getName()] ?? null);
		}
		ob_start();
		try {
			$method->invokeArgs(new $controller(), $args);
		} finally {
			$output = ob_get_clean();
			$this->actAs(User::ID_SUPER_ADMIN);
		}
		return json_decode($output, true);
	}
}
