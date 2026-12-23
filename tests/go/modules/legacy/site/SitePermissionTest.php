<?php

namespace go\modules\legacy\site;

use GO\Base\Exception\AccessDenied;
use GO\Site\Controller\ContentController;
use GO\Site\Controller\FrontController;
use GO\Site\Controller\MenuController;
use GO\Site\Controller\MenuItemController;
use GO\Site\Controller\SiteController;
use GO\Site\Model\Content;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/SiteTrait.php';

/**
 * Content, menus and menu items have no ACL. The permissions of the website count.
 */
class SitePermissionTest extends TestCase
{
	use SiteTrait;

	protected function setUp(): void
	{
		$this->setUpSites();
	}

	protected function tearDown(): void
	{
		$this->tearDownSites();
	}

	/**
	 * [controller, action, parameters, POST]
	 */
	private function reads(): array
	{
		$site = $this->sites[0]->id;
		$content = $this->contents[0]->id;
		$menu = $this->menus[0]->id;
		$item = $this->items[0]->id;
		return [
			[ContentController::class, 'ContentTree', ['site_id' => $site, 'node' => $site . '_content_' . $content], false],
			[ContentController::class, 'TemplateStore', ['siteId' => $site], false],
			[MenuController::class, 'ContentStore', ['menu_id' => $menu], false],
			[MenuItemController::class, 'ParentStore', ['id' => 0, 'menu_id' => $menu], false],
			[SiteController::class, 'Tree', ['node' => $site . '_content_' . $content], false],
			[SiteController::class, 'Tree', ['node' => $site . '_menuitem_' . $item], false],
		];
	}

	/**
	 * Edit forms are only for users who may write
	 */
	private function forms(): array
	{
		return [
			[ContentController::class, 'Update', ['id' => $this->contents[0]->id], false],
			[MenuController::class, 'Load', ['id' => $this->menus[0]->id, 'site_id' => $this->sites[0]->id], false],
			[MenuItemController::class, 'Load', ['id' => $this->items[0]->id, 'menu_id' => $this->menus[0]->id], false],
			[SiteController::class, 'Load', ['id' => $this->sites[0]->id], false],
		];
	}

	private function writes(): array
	{
		$site = $this->sites[0]->id;
		$content = $this->contents[0]->id;
		$menu = $this->menus[0]->id;
		$item = $this->items[0]->id;
		return [
			[ContentController::class, 'Update', ['id' => $content, 'title' => 'hacked'], true],
			[ContentController::class, 'Create', ['site_id' => $site, 'title' => 'hacked', 'baseslug' => 'hacked'], true],
			[MenuController::class, 'Update', ['id' => $menu, 'site_id' => $site, 'label' => 'hacked'], true],
			[MenuController::class, 'Create', ['site_id' => $site, 'label' => 'hacked', 'menu_slug' => 'hacked'], true],
			[MenuItemController::class, 'Update', ['id' => $item, 'menu_id' => $menu, 'label' => 'hacked'], true],
			[MenuItemController::class, 'Create', ['menu_id' => $menu, 'label' => 'hacked'], true],
			[MenuItemController::class, 'CreateFromContent', [
				'target' => json_encode(['type' => 'menu', 'modelId' => $menu]),
				'content' => json_encode(['type' => 'content', 'modelId' => $content])], true],
			[SiteController::class, 'TreeSort', ['parent' => $site . '_menu_' . $menu, 'sortOrder' => json_encode([$site . '_menuitem_' . $item])], true],
			[SiteController::class, 'TreeSort', ['parent' => $site . '_content', 'sortOrder' => json_encode([$site . '_content_' . $content])], true],
			[SiteController::class, 'Submit', ['id' => $site, 'name' => 'hacked'], true],
			[MenuItemController::class, 'Delete', ['id' => $item, 'menu_id' => $menu], true],
			[MenuController::class, 'Delete', ['id' => $menu, 'site_id' => $site], true],
			[ContentController::class, 'Delete', ['id' => $content], true],
		];
	}

	private function dump(): string
	{
		$data = [];
		foreach (['site_sites', 'site_content', 'site_menu', 'site_menu_item'] as $table) {
			$data[$table] = go()->getDbConnection()->query('SELECT * FROM ' . $table . ' ORDER BY id')->fetchAll(\PDO::FETCH_ASSOC);
		}
		return json_encode($data);
	}

	private function assertDenied(string $user, array $request): void
	{
		try {
			$this->runAction($user, ...$request);
		} catch (AccessDenied $e) {
			$this->addToAssertionCount(1);
			return;
		}
		$this->fail($user . ' may use ' . $request[0] . '::' . $request[1] . ' ' . json_encode($request[2]));
	}

	public function testUserWithoutAccessCanDoNothing(): void
	{
		$before = $this->dump();
		foreach (array_merge($this->reads(), $this->forms(), $this->writes()) as $request) {
			$this->assertDenied('none', $request);
		}
		$this->assertSame($before, $this->dump());
	}

	public function testReaderCannotChange(): void
	{
		$before = $this->dump();
		foreach (array_merge($this->forms(), $this->writes()) as $request) {
			$this->assertDenied('reader', $request);
		}
		$this->assertSame($before, $this->dump());
	}

	public function testReaderCanReadAndWriterCanChange(): void
	{
		foreach ($this->reads() as $request) {
			$this->assertIsArray($this->runAction('reader', ...$request), $request[1]);
		}
		foreach ($this->forms() as $request) {
			$this->assertTrue($this->runAction('writer', ...$request)['success'], $request[1]);
		}
		foreach ($this->writes() as $request) {
			$response = $this->runAction('writer', ...$request);
			// Sorting has no response
			$this->assertTrue($request[1] == 'TreeSort' || !empty($response['success']), $request[0] . '::' . $request[1] . ' ' . json_encode($response));
		}
		$dump = json_decode($this->dump(), true);
		$this->assertSame('hacked', $dump['site_sites'][0]['name']);
		$this->assertNotContains((string) $this->contents[0]->id, array_map('strval', array_column($dump['site_content'], 'id')));
		$this->assertNotContains((string) $this->menus[0]->id, array_map('strval', array_column($dump['site_menu'], 'id')));
		$this->assertContains('hacked', array_column($dump['site_content'], 'title'));
	}

	public function testListsDoNotDelete(): void
	{
		$before = $this->dump();
		$this->runAction('writer', MenuController::class, 'ContentStore', ['menu_id' => $this->menus[0]->id, 'delete_keys' => json_encode([$this->contents[0]->id])]);
		$this->runAction('writer', MenuItemController::class, 'ParentStore', ['id' => 0, 'menu_id' => $this->menus[0]->id, 'delete_keys' => json_encode([$this->items[0]->id])]);
		$this->assertSame($before, $this->dump());
	}

	public function testGuestCannotDeleteWithSearch(): void
	{
		$controller = new class extends FrontController {
			public function render($view, $data = null)
			{
				try {
					$data['searchResults']->getData();
				} catch (\Exception $e) {
					// The store has no columns, but it deletes before it checks that
				}
				return '';
			}
		};
		\GO::session()->setCurrentUser(null);
		(new \ReflectionMethod($controller, 'actionSearch'))->invoke($controller, ['searchString' => 'Content', 'delete_keys' => json_encode([$this->contents[0]->id])]);

		$this->assertNotFalse(Content::model()->findByPk($this->contents[0]->id));
	}

	public function testGuestCanReadContent(): void
	{
		\GO::session()->setCurrentUser(null);
		$this->assertSame('Content 0', Content::model()->findByPk($this->contents[0]->id)->title);
	}

	public function testContentCannotBeMovedOutOfReadOnlySite(): void
	{
		// The reader gets full access to the second website
		$acl = \go\core\model\Acl::findById($this->sites[1]->acl_id);
		$acl->addGroup($this->users['reader']->getPersonalGroup()->id, \go\core\model\Acl::LEVEL_MANAGE);
		$this->assertTrue($acl->save());

		$before = $this->dump();
		$this->assertDenied('reader', [ContentController::class, 'Update', ['id' => $this->contents[0]->id, 'site_id' => $this->sites[1]->id, '_modifiedAttributes' => []], true]);
		$this->assertDenied('reader', [ContentController::class, 'Create', ['site_id' => $this->sites[1]->id, 'parent_id' => $this->contents[0]->id, 'title' => 'x', 'baseslug' => 'x'], true]);
		$this->assertDenied('reader', [MenuItemController::class, 'Update', ['id' => $this->items[0]->id, 'menu_id' => $this->menus[1]->id], true]);
		$this->assertSame($before, $this->dump());
	}

	public function testOwnerAndAclOfSiteCannotBeSubmitted(): void
	{
		$this->runAction('writer', SiteController::class, 'Submit', ['id' => $this->sites[0]->id, 'name' => 'new', 'acl_id' => $this->sites[1]->acl_id, 'user_id' => $this->users['writer']->id]);

		$row = go()->getDbConnection()->select('name, acl_id, user_id')->from('site_sites')->where(['id' => $this->sites[0]->id])->single();
		$this->assertSame('new', $row['name']);
		$this->assertEquals($this->sites[0]->acl_id, $row['acl_id']);
		$this->assertEquals($this->sites[0]->user_id, $row['user_id']);
	}

	public function testReaderCannotRaisePermissionLevelWithRequest(): void
	{
		$this->assertDenied('reader', [SiteController::class, 'Submit', ['id' => $this->sites[0]->id, 'name' => 'hacked', '_permissionLevel' => 50], true]);
	}
}
