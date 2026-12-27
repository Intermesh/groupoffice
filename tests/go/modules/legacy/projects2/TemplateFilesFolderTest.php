<?php
namespace go\modules\legacy\projects2;

use GO\Base\Exception\NotFound;
use GO\Files\Controller\FolderController;
use GO\Files\Model\Folder;
use GO\Projects2\Model\Template;
use go\core\model\User;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/ProjectsTrait.php';

/**
 * The "Files" button in the project template dialog opens the files folder of the template
 */
class TemplateFilesFolderTest extends TestCase
{
	use ProjectsTrait;

	private ?Template $fileTemplate = null;

	protected function setUp(): void
	{
		$this->setUpProjects();
	}

	protected function tearDown(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		if ($this->fileTemplate) {
			$this->fileTemplate->delete(true);
		}
		$this->tearDownProjects();
	}

	private function createTemplate(): Template
	{
		$status = \GO\Projects2\Model\Status::model()->find()->fetch();
		$template = new Template();
		$template->name = uniqid('Template with files');
		$template->name_template = '';
		$template->default_status_id = $status->id;
		$template->project_type = Template::PROJECT_TYPE_PROJECT;
		$this->assertTrue($template->save(true), var_export($template->getValidationErrors(), true));
		$this->fileTemplate = $template;

		return $template;
	}

	public function testAdminCanOpenTemplateFolder(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$template = $this->createTemplate();

		$method = new \ReflectionMethod(FolderController::class, 'actionCheckModelFolder');
		$params = ['model' => 'GO\\Projects2\\Model\\Template', 'id' => $template->id, 'mustExist' => true];
		$response = $method->invoke(new FolderController(), $params);

		$this->assertTrue($response['success']);
		$this->assertGreaterThan(0, $response['files_folder_id']);
		$this->assertStringStartsWith('project_templates/', $response['path']);

		// opening it again uses the existing folder
		$again = $method->invoke(new FolderController(), $params);
		$this->assertEquals($response['files_folder_id'], $again['files_folder_id']);
		$this->assertNotNull(Folder::model()->findByPk($again['files_folder_id']));
	}

	public static function unknownModels(): array
	{
		return [
			'unknown name' => ['NoSuchEntity'],
			'class without files' => ['GO\\Projects2\\Model\\Status'],
			'not a model' => ['stdClass'],
		];
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('unknownModels')]
	public function testUnknownModelIsNotFound(string $model): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);

		$this->expectException(NotFound::class);
		(new \ReflectionMethod(FolderController::class, 'actionCheckModelFolder'))
			->invoke(new FolderController(), ['model' => $model, 'id' => 1]);
	}

	public function testUserWithoutWritePermissionCannotCreateTemplateFolder(): void
	{
		$this->actAs(User::ID_SUPER_ADMIN);
		$template = $this->createTemplate();
		// Opening a folder that exists only needs read permission
		go()->getDbConnection()->update('pr2_templates', ['files_folder_id' => 0], ['id' => $template->id])->execute();
		$this->actAs($this->user->id);

		$this->expectException(\GO\Base\Exception\AccessDenied::class);
		(new \ReflectionMethod(FolderController::class, 'actionCheckModelFolder'))
			->invoke(new FolderController(), ['model' => 'GO\\Projects2\\Model\\Template', 'id' => $template->id, 'mustExist' => true]);
	}
}
