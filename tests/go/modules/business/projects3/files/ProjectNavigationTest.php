<?php

namespace go\modules\business\projects3\files;

use go\core\auth\TemporaryState;
use go\core\model\Acl;
use go\core\model\User;
use go\core\util\ArrayObject;
use go\modules\business\business\model\Business;
use go\modules\business\ModuleTablesTrait;
use go\modules\business\projects3\model\Project3;
use go\modules\business\projects3\model\ProjectBook;
use go\modules\business\projects3\Module;
use go\modules\community\files\navigation\NavigationItem;
use PHPUnit\Framework\TestCase;
use Throwable;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * Projects in the files module: Projects → book → year → project, only what the user may read
 */
class ProjectNavigationTest extends TestCase
{
	use ModuleTablesTrait;

	private static User $reader;
	private static User $stranger;
	private static ?Business $business = null;
	/** The reader may read it */
	private static ProjectBook $shared;
	private static ProjectBook $private;
	/** @var int[] */
	private static array $projectIds = [];

	private $authState;

	public static function setUpBeforeClass(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'projects3', $path . 'projects3/install/install.sql');
			// The tables are created for every test class, so books of other classes may have had the same id
			(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);

			self::$reader = self::newUser();
			self::$stranger = self::newUser();
			self::$business = new Business();
			self::$business->name = uniqid('navigation');
			self::assertTrue(self::$business->save(), self::$business->getValidationErrorsAsString());
			self::$shared = self::newBook('Shared books', [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
			self::$private = self::newBook('Private ' . uniqid(), []);

			self::newProject(self::$shared, 'Alpha', '2025-06-01 12:00:00');
			self::newProject(self::$shared, 'Beta', '2026-03-01 12:00:00');
			self::newProject(self::$shared, 'Same', '2026-04-01 12:00:00');
			self::newProject(self::$shared, 'Same', '2026-05-01 12:00:00');
			self::newProject(self::$shared, 'New year', '2026-01-01 00:00:00');
			self::newProject(self::$private, 'Secret ' . uniqid(), '2026-02-01 12:00:00');
		} catch (Throwable $e) {
			self::cleanUp();
			throw $e;
		} finally {
			go()->setAuthState($authState);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$authState = go()->getAuthState();
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		try {
			self::cleanUp();
		} finally {
			go()->setAuthState($authState);
		}
	}

	private static function cleanUp(): void
	{
		if (self::$projectIds) {
			Project3::delete(['id' => self::$projectIds]);
		}
		foreach (['shared', 'private'] as $book) {
			if (isset(self::$$book)) {
				ProjectBook::delete(['id' => self::$$book->id]);
			}
		}
		if (self::$business && !self::$business->isNew()) {
			Business::delete(['id' => self::$business->id]);
		}
		foreach (['reader', 'stranger'] as $user) {
			if (isset(self::$$user) && !self::$$user->isNew()) {
				User::delete(['id' => self::$$user->id]);
			}
		}
		if (in_array('business_projects3_project3', self::$createdModuleTables)) {
			// install.sql adds these to the tasks table, which isn't dropped
			foreach (['tasks_task_business_projects3_project3_id_fk', 'tasks_task_business_projects3_project3_milestone_id_fk'] as $fk) {
				if (go()->getDbConnection()->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tasks_task' AND CONSTRAINT_NAME = '" . $fk . "'")->fetch()) {
					go()->getDbConnection()->exec('ALTER TABLE `tasks_task` DROP FOREIGN KEY `' . $fk . '`');
				}
			}
		}
		self::uninstallModuleTables();
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->setAuthState($this->authState);
	}

	private static function newUser(): User
	{
		$name = uniqid('navigation');
		$user = new User();
		$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
		self::assertTrue($user->save(), $user->getValidationErrorsAsString());
		return $user;
	}

	private static function newBook(string $name, array $acl): ProjectBook
	{
		$book = new ProjectBook();
		$book->name = $name;
		$book->businessId = self::$business->id;
		$book->setAcl($acl);
		self::assertTrue($book->save(), $book->getValidationErrorsAsString());
		return $book;
	}

	private static function newProject(ProjectBook $book, string $name, string $createdAt): void
	{
		$project = new Project3();
		$project->name = $name;
		$project->bookId = $book->id;
		self::assertTrue($project->save(), $project->getValidationErrorsAsString());
		self::$projectIds[] = $project->id;
		go()->getDbConnection()->update('business_projects3_project3', ['createdAt' => $createdAt], ['id' => $project->id])->execute();
	}

	/**
	 * @return string[]|null The names in the level as a user sees it
	 */
	private static function namesAs(User $user, array $path): ?array
	{
		go()->setAuthState(new TemporaryState($user->id));
		$items = (new ProjectNavigation())->children($path);
		return $items === null ? null : array_map(fn(NavigationItem $item) => $item->name, $items);
	}

	public function testTheReaderSeesTheBooksYearsAndProjectsTheyMayRead(): void
	{
		$books = self::namesAs(self::$reader, []);
		$this->assertContains('Shared books', $books);
		$this->assertNotContains(self::$private->name, $books);

		$this->assertSame(['2026', '2025'], self::namesAs(self::$reader, [(string) self::$shared->id]));
		$this->assertSame(['Alpha'], self::namesAs(self::$reader, [(string) self::$shared->id, '2025']));

		go()->setAuthState(new TemporaryState(self::$reader->id));
		$projects = (new ProjectNavigation())->children([(string) self::$shared->id, '2026']);
		$names = array_map(fn(NavigationItem $item) => $item->name, $projects);
		$this->assertSame('Beta', $names[0]);
		$this->assertSame('New year', $names[1], 'created at the very start of the year');
		$this->assertCount(4, $names);
		$this->assertCount(4, array_unique($names), 'a name that more projects have gets their number');
		foreach ($projects as $item) {
			$this->assertInstanceOf(Project3::class, $item->entity);
			$this->assertSame((string) $item->entity->id, $item->id);
		}
	}

	public function testAStrangerSeesNoProjects(): void
	{
		$books = self::namesAs(self::$stranger, []);
		$this->assertNotContains('Shared books', $books);
		$this->assertNotContains(self::$private->name, $books);
		$this->assertNull(self::namesAs(self::$stranger, [(string) self::$shared->id]));
		$this->assertNull(self::namesAs(self::$stranger, [(string) self::$shared->id, '2026']));
	}

	/**
	 * A client can send any path. Every level of it is checked.
	 */
	public function testAPathTheUserMayNotSeeGivesNothing(): void
	{
		$shared = (string) self::$shared->id;
		foreach ([
			[(string) self::$private->id],
			[(string) self::$private->id, '2026'],
			['x'],
			[$shared . 'x'],
			[$shared, '26'],
			[$shared, '2024'],
			[$shared, '2026', 'more'],
		] as $path) {
			$this->assertNull(self::namesAs(self::$reader, $path), implode('/', $path));
		}
	}

	public function testTheModuleAddsTheProvider(): void
	{
		$providers = new ArrayObject();
		Module::onFileNavigation($providers);
		$this->assertSame([ProjectNavigation::class], $providers->getArray());
		$this->assertSame('Projects', (new ProjectNavigation())->name());
		$this->assertSame('projects', (new ProjectNavigation())->id());
	}
}
