<?php

namespace go\modules\legacy\customcss;

use go\core\auth\TemporaryState;
use go\core\model\Module;
use go\core\model\User;
use GO\Base\Exception\AccessDenied;
use GO\Customcss\Controller\CustomcssController;
use PHPUnit\Framework\TestCase;

/**
 * The CSS and JavaScript of this module are added to the page of every user, so only managers may save them.
 */
class CustomcssControllerTest extends TestCase
{
	private $authState;
	private ?string $requestMethod;
	private User $user;
	private bool $installed = false;
	/** @var array<string, string|null> */
	private array $files = [];

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
		$this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
		$this->actAs(User::ID_SUPER_ADMIN);

		foreach (['style.css', 'javascript.js'] as $name) {
			$path = \GO::config()->file_storage_path . 'customcss/' . $name;
			$this->files[$path] = file_exists($path) ? file_get_contents($path) : null;
		}

		if (!\GO::modules()->isInstalled('customcss')) {
			\GO\Base\Model\Module::install('customcss');
			$this->installed = true;
		}

		$name = uniqid('customcss');
		$this->user = new User();
		$this->user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com']);
		$this->assertTrue($this->user->save(), var_export($this->user->getValidationErrors(), true));

		$module = Module::findByName(null, 'customcss');
		$module->setValues(['permissions' => [$this->user->getPersonalGroup()->id => ['rights' => []]]]);
		$this->assertTrue($module->save());
	}

	protected function tearDown(): void
	{
		$_POST = [];
		if (isset($this->requestMethod)) {
			$_SERVER['REQUEST_METHOD'] = $this->requestMethod;
		} else {
			unset($_SERVER['REQUEST_METHOD']);
		}
		foreach ($this->files as $path => $content) {
			if (isset($content)) {
				file_put_contents($path, $content);
			} else if (file_exists($path)) {
				unlink($path);
			}
		}
		$this->actAs(User::ID_SUPER_ADMIN);
		if ($this->installed) {
			go()->getDbConnection()->delete('core_module', ['name' => 'customcss', 'package' => null])->execute();
			go()->getCache()->flush(false);
		}
		User::delete(['id' => $this->user->id]);
		go()->setAuthState($this->authState);
	}

	private function actAs(int $userId): void
	{
		go()->setAuthState(new TemporaryState($userId));
		\GO::session()->setCurrentUser($userId);
	}

	private function save(int $userId): void
	{
		$this->actAs($userId);
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = ['css' => 'body {}', 'javascript' => 'alert(1)'];
		ob_start();
		try {
			(new CustomcssController())->actionData([]);
		} finally {
			ob_end_clean();
		}
	}

	public function testReaderCannotSave(): void
	{
		try {
			$this->save($this->user->id);
			$this->fail('A user without manage permission saved the JavaScript');
		} catch (AccessDenied $e) {
		}
		foreach ($this->files as $path => $content) {
			$this->assertSame($content, file_exists($path) ? file_get_contents($path) : null);
		}
	}

	public function testManagerCanSave(): void
	{
		$this->save(User::ID_SUPER_ADMIN);
		$this->assertSame('alert(1)', file_get_contents(\GO::config()->file_storage_path . 'customcss/javascript.js'));
	}
}
