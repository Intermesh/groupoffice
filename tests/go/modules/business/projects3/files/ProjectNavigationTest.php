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
use go\modules\community\files\dav\RootDirectory;
use go\modules\community\files\model\FileNode;
use go\modules\community\files\navigation\Navigation;
use go\modules\community\files\navigation\NavigationItem;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Sabre\DAV\Exception\Forbidden;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\ICollection;
use Sabre\DAV\Tree;
use Throwable;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * The navigation in a test, where the tables of the module exist but the module isn't installed
 */
class AvailableProjectNavigation extends ProjectNavigation
{
	/** Only while a test uses it */
	public static bool $active = false;

	public static function onProviders(ArrayObject $providers): void
	{
		if (self::$active) {
			$providers[] = self::class;
		}
	}

	public function isAvailable(): bool
	{
		return true;
	}
}

/**
 * Projects in the files module: Projects → book → year → project, only what the user may read
 */
class ProjectNavigationTest extends TestCase
{
	use ModuleTablesTrait;

	private static User $reader;
	private static User $writer;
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
			// only for this request, and after the tables, as creating those clears the listeners
			Navigation::on(Navigation::EVENT_PROVIDERS, AvailableProjectNavigation::class, 'onProviders');
			// The tables are created for every test class, so books of other classes may have had the same id
			(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);

			self::$reader = self::newUser();
			self::$writer = self::newUser();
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
		foreach (['reader', 'writer', 'stranger'] as $user) {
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
		AvailableProjectNavigation::$active = false;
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

	/**
	 * The names in a folder of WebDAV as a user sees it, null when it isn't there
	 *
	 * @return string[]|null
	 */
	private static function webDavAs(User $user, string $path): ?array
	{
		go()->setAuthState(new TemporaryState($user->id));
		try {
			$node = (new Tree(new RootDirectory()))->getNodeForPath($path);
			return $node instanceof ICollection ? array_map(fn($child) => $child->getName(), $node->getChildren()) : null;
		} catch (NotFound) {
			return null;
		}
	}

	public function testProjectsInWebDav(): void
	{
		AvailableProjectNavigation::$active = true;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$folder = new FileNode();
		$folder->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => uniqid('project')]);
		$folder->setEntityInternal(Project3::entityType()->getId(), (int) self::$projectIds[0]);
		$folder->setAclIdInternal(self::$shared->findAclId());
		$this->assertTrue($folder->save(), $folder->getValidationErrorsAsString());
		try {
			$sub = new FileNode();
			$sub->setValues(['@type' => FileNode::TYPE_DIRECTORY, 'name' => 'Drawings', 'parentId' => $folder->id]);
			$this->assertTrue($sub->save(), $sub->getValidationErrorsAsString());

			$this->assertContains('Projects', self::webDavAs(self::$reader, ''));
			$this->assertSame(['2026', '2025'], self::webDavAs(self::$reader, 'Projects/Shared books'));
			$this->assertSame(['Alpha'], self::webDavAs(self::$reader, 'Projects/Shared books/2025'));
			$this->assertSame(['Drawings'], self::webDavAs(self::$reader, 'Projects/Shared books/2025/Alpha'));
			$this->assertSame([], self::webDavAs(self::$reader, 'Projects/Shared books/2026/Beta'), 'a project without a folder');

			$this->assertNotContains(self::$private->name, self::webDavAs(self::$reader, 'Projects'));
			$this->assertNull(self::webDavAs(self::$reader, 'Projects/' . self::$private->name));
			$this->assertNull(self::webDavAs(self::$stranger, 'Projects/Shared books'));
			$this->assertNull(self::webDavAs(self::$stranger, 'Projects/Shared books/2025/Alpha'));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			FileNode::delete(['id' => $folder->id]);
		}
	}

	public function testABookNameWithASlashInWebDav(): void
	{
		AvailableProjectNavigation::$active = true;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$book = self::newBook('Build / repair', [self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ]);
		try {
			$this->assertSame([], self::webDavAs(self::$reader, 'Projects/Build - repair'));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			ProjectBook::delete(['id' => $book->id]);
		}
	}

	/**
	 * A project without a folder gets one with the first file, when the user may write in the project
	 */
	public function testAddingToAProjectInWebDav(): void
	{
		AvailableProjectNavigation::$active = true;
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$book = self::newBook('Writing ' . uniqid(), [
			self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ, self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE]);
		self::newProject($book, 'Gamma', '2026-01-02 12:00:00');
		$id = end(self::$projectIds);
		$path = 'Projects/' . $book->name . '/2026/Gamma';
		try {
			foreach (['createDirectory', 'createFile'] as $method) {
				try {
					self::webDavNodeAs(self::$reader, $path)->$method('test');
					$this->fail('A user with read permission used ' . $method);
				} catch (Forbidden) {
					$this->assertNull(Project3::findById($id)->filesFolderId, 'The files folder of the project was created');
				}
			}

			self::webDavNodeAs(self::$writer, $path)->createDirectory('test');
			$this->assertNotNull(Project3::findById($id)->filesFolderId);
			$this->assertSame(['test'], self::webDavAs(self::$reader, $path));
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			$folder = FilesService::system()->entityFolder($book, false);
			$projectFolderId = Project3::findById($id)->filesFolderId;
			Project3::delete(['id' => $id]);
			ProjectBook::delete(['id' => $book->id]);
			foreach (array_filter([$projectFolderId, $folder?->id]) as $folderId) {
				FileNode::delete(['id' => $folderId]);
			}
		}
	}

	/**
	 * The books, years and projects are changed in the projects module
	 */
	#[DataProvider('levels')]
	public function testTheLevelsInWebDavStay(string $path, bool $isProject): void
	{
		AvailableProjectNavigation::$active = true;
		$changes = [fn(ICollection $node) => $node->setName('renamed'), fn(ICollection $node) => $node->delete()];
		if (!$isProject) {
			$changes[] = fn(ICollection $node) => $node->createDirectory('new');
			$changes[] = fn(ICollection $node) => $node->createFile('new.txt', 'x');
		}
		$node = self::webDavNodeAs(User::findById(User::ID_SUPER_ADMIN), $path);
		foreach ($changes as $i => $change) {
			try {
				$change($node);
				$this->fail('Change ' . $i . ' of ' . $path . ' was allowed');
			} catch (Forbidden) {
				$this->assertNotNull(self::webDavAs(self::$reader, $path));
				go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			}
		}
	}

	public static function levels(): array
	{
		return [
			'projects' => ['Projects', false],
			'book' => ['Projects/Shared books', false],
			'year' => ['Projects/Shared books/2026', false],
			'project' => ['Projects/Shared books/2026/Beta', true],
		];
	}

	private static function webDavNodeAs(User $user, string $path): ICollection
	{
		go()->setAuthState(new TemporaryState($user->id));
		$node = (new Tree(new RootDirectory()))->getNodeForPath($path);
		self::assertInstanceOf(ICollection::class, $node);
		return $node;
	}

	public function testABookWithoutProjectsHasNoChildren(): void
	{
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
		$book = self::newBook('Empty ' . uniqid(), []);
		try {
			$hasChildren = [];
			foreach ((new ProjectNavigation())->children([]) as $item) {
				$hasChildren[$item->id] = $item->hasChildren;
			}
			$this->assertFalse($hasChildren[$book->id]);
			$this->assertTrue($hasChildren[self::$shared->id]);
		} finally {
			ProjectBook::delete(['id' => $book->id]);
		}
	}
}
