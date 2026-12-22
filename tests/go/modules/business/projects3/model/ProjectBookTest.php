<?php
namespace go\modules\business\projects3\model;

use go\core\auth\TemporaryState;
use go\core\http\PostResponseProcessor;
use go\core\model\Link;
use go\core\model\User;
use go\modules\business\business\model\Business;
use go\modules\business\ModuleTablesTrait;
use GO\Files\Model\Folder;
use go\modules\community\files\service\FilesService;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/ModuleTablesTrait.php';

/**
 * Deleting a book deletes its projects through the ORM, so their search records, links and folders don't stay behind
 * #38444
 */
class ProjectBookTest extends TestCase
{
	use ModuleTablesTrait;

	private $authState;
	private ?Business $business = null;
	/** @var int[] */
	private array $bookIds = [];

	public static function setUpBeforeClass(): void
	{
		$path = go()->getEnvironment()->getInstallPath() . '/go/modules/business/';
		try {
			self::installModuleTables('business', 'business', $path . 'business/install/install.sql');
			self::installModuleTables('business', 'finance', $path . 'finance/install/install.sql');
			self::installModuleTables('business', 'projects3', $path . 'projects3/install/install.sql');
		} catch (\Throwable $e) {
			// PHPUnit doesn't call tearDownAfterClass() when this fails, and the module tables would stay behind
			self::uninstallModuleTables();
			throw $e;
		}
	}

	public static function tearDownAfterClass(): void
	{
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
		go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));

		// The tables are created for every test class, so books of other classes may have had the same id. Forget them.
		(new \ReflectionProperty(\go\core\acl\model\AclItemEntity::class, 'aclEntityCache'))->setValue(null, []);

		$this->business = new Business();
		$this->business->name = uniqid('p3business');
		$this->assertTrue($this->business->save(), $this->business->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		PostResponseProcessor::get()->runTasks();
		if (!empty($this->bookIds)) {
			ProjectBook::delete(['id' => $this->bookIds]);
			PostResponseProcessor::get()->runTasks();
		}
		if ($this->business) {
			// Business::delete() needs more finance tables
			go()->getDbConnection()->delete('business_business', ['id' => $this->business->id])->execute();
		}
		go()->setAuthState($this->authState);
	}

	private function createBook(): ProjectBook
	{
		$book = new ProjectBook();
		$book->name = uniqid('p3book');
		$book->businessId = $this->business->id;
		$this->assertTrue($book->save(), $book->getValidationErrorsAsString());
		$this->bookIds[] = $book->id;
		return $book;
	}

	private function createProject(ProjectBook $book): Project3
	{
		$project = new Project3();
		$project->name = uniqid('p3project');
		$project->bookId = $book->id;
		$this->assertTrue($project->save(), $project->getValidationErrorsAsString());
		return $project;
	}

	private function exists(string $table, array $where): bool
	{
		return (bool) go()->getDbConnection()->selectSingleValue('id')->from($table)->where($where)->single();
	}

	public function testDeleteBookDeletesSearchLinksAndFolderOfProjects(): void
	{
		$book = $this->createBook();
		$project = $this->createProject($book);
		$other = $this->createProject($this->createBook());
		$this->assertNotFalse(Link::create($project, $other));

		$folder = Folder::model()->findByPath($project->buildFilesPath(), true);
		go()->getDbConnection()->update('business_projects3_project3', ['filesFolderId' => $folder->id], ['id' => $project->id])->execute();

		$search = ['entityTypeId' => Project3::entityType()->getId(), 'entityId' => $project->id];
		$link = ['fromEntityTypeId' => Project3::entityType()->getId(), 'fromId' => $project->id];
		$this->assertTrue($this->exists('core_search', $search));
		$this->assertTrue($this->exists('core_link', $link));

		$this->assertTrue(ProjectBook::delete(['id' => $book->id]));

		$this->assertFalse($this->exists('core_search', $search), "The search record of the project is deleted with the book");
		$this->assertFalse($this->exists('core_link', $link), "The links of the project are deleted with the book");

		PostResponseProcessor::get()->runTasks();
		$this->assertFalse($this->exists('fs_folders', ['id' => $folder->id]), "The folder of the project is deleted with the book");
	}

	/**
	 * A project made from a template gets a copy of the files of the template
	 */
	public function testTemplateFilesAreCopiedToTheProject(): void
	{
		$book = $this->createBook();
		// A folder that is deleted with the book: the folder of another project
		$templateFolder = FilesService::system()->entityFolder($this->createProject($book));
		FilesService::system()->add($templateFolder->id, 'the plan', 'plan.txt');

		go()->getDbConnection()->insert('business_projects3_book_template', [
			'bookId' => $book->id,
			'filesFolderId' => $templateFolder->id,
			'name' => 'With files'
		])->execute();
		$templateId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$project = new Project3();
		$project->name = uniqid('p3project');
		$project->bookId = $book->id;
		$project->templateId = $templateId;
		$this->assertTrue($project->save(), $project->getValidationErrorsAsString());

		$folder = FilesService::system()->entityFolder(Project3::findById($project->id), false);
		$this->assertNotNull($folder, 'the project got a folder');
		$file = FilesService::system()->findFileInFolder($folder->id, 'plan.txt');
		$this->assertNotNull($file, 'the file of the template is copied');
		$this->assertSame('the plan', FilesService::system()->contents($file->id));
	}

	/**
	 * The files of a template are copied without checking permissions, so the user who sets the folder must be able to
	 * read it
	 */
	public function testTemplateFolderMustBeReadable(): void
	{
		$book = $this->createBook();
		$folderId = (string) FilesService::system()->entityFolder($this->createProject($book))->id;

		$user = new User();
		$user->username = $user->displayName = uniqid('p3user');
		$user->email = $user->recoveryEmail = $user->username . '@example.com';
		$user->setPassword(bin2hex(random_bytes(12)));
		$this->assertTrue($user->save(), $user->getValidationErrorsAsString());

		try {
			$save = function (int $userId, string $folderId, string $name) use ($book) {
				go()->setAuthState(new TemporaryState($userId));
				$book = ProjectBook::findById($book->id);
				$book->setValues(['templates' => [['name' => $name, 'filesFolderId' => $folderId]]]);
				return [$book->save(), $book];
			};

			[$saved, $refused] = $save((int) $user->id, $folderId, 'Other');
			$this->assertFalse($saved, "a folder that the user can't read is refused");
			$this->assertTrue($refused->hasValidationErrors());

			[$saved] = $save((int) $user->id, '999999999', 'Missing');
			$this->assertFalse($saved, "a folder that doesn't exist is refused");

			[$saved, $byAdmin] = $save(User::ID_SUPER_ADMIN, $folderId, 'Admin');
			$this->assertTrue($saved, $byAdmin->getValidationErrorsAsString());

			[$saved, $kept] = $save((int) $user->id, $folderId, 'Renamed');
			$this->assertTrue($saved, "a folder that is set already stays: " . $kept->getValidationErrorsAsString());
		} finally {
			go()->setAuthState(new TemporaryState(User::ID_SUPER_ADMIN));
			User::delete(['id' => $user->id]);
		}
	}

	public function testDeleteEmptyBook(): void
	{
		$book = $this->createBook();
		$this->assertTrue(ProjectBook::delete(['id' => $book->id]));
	}
}
