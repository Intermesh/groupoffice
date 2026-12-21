<?php

namespace go\modules\community\files\model;

use go\core\http\PostResponseProcessor;
use go\core\model\Acl;
use go\core\model\User;
use go\modules\community\files\service\FileNodeFilesService;
use go\modules\community\files\service\FilesService;
use go\modules\community\notes\model\NoteBook;

/**
 * FileNode/entityFolder: the folder of an entity for who may read it, made by who may write it
 */
class FileEntityFolderTest extends FileNodeTestCase
{
	private ?NoteBook $noteBook = null;

	protected function setUp(): void
	{
		parent::setUp();
		FilesService::useImplementation(FileNodeFilesService::class);
		$this->noteBook = new NoteBook();
		$this->noteBook->name = uniqid('entityfolder');
		$this->noteBook->setAcl([
			self::$writer->getPersonalGroup()->id => Acl::LEVEL_WRITE,
			self::$reader->getPersonalGroup()->id => Acl::LEVEL_READ,
		]);
		$this->assertTrue($this->noteBook->save(), $this->noteBook->getValidationErrorsAsString());
	}

	protected function tearDown(): void
	{
		self::actAs(User::ID_SUPER_ADMIN);
		try {
			if ($this->noteBook) {
				NoteBook::delete(['id' => $this->noteBook->id]);
				// the folder is deleted after the response, by the implementation in use
				PostResponseProcessor::get()->runTasks();
			}
		} finally {
			FilesService::useImplementation(null);
			parent::tearDown();
		}
	}

	private function entityFolder(int $userId, array $params = []): array
	{
		return $this->callRaw($userId, $params + ['entity' => 'NoteBook', 'entityId' => (string) $this->noteBook->id]);
	}

	/**
	 * The response, also an error
	 */
	private function callRaw(int $userId, array $params): array
	{
		self::actAs($userId);
		try {
			ob_start();
			(new \go\core\jmap\Router())->run([['FileNode/entityFolder', $params, 'c1']], false);
			ob_end_clean();
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
		$responses = \go\core\jmap\Response::get()->getData();
		return json_decode(json_encode(end($responses)), true);
	}

	public function testWhoMayWriteMakesTheFolder(): void
	{
		$response = $this->entityFolder(self::$writer->id);
		$this->assertSame('FileNode/entityFolder', $response[0], json_encode($response));
		$folderId = $response[1]['folderId'];
		$folder = FileNode::findById($folderId);
		$this->assertSame(NoteBook::entityType()->getId(), $folder->getEntityTypeId());
		$this->assertSame((int) $this->noteBook->id, $folder->getEntityId());

		$this->assertSame($folderId, $this->entityFolder(self::$writer->id)[1]['folderId'], 'it is made once');
		$this->assertSame($folderId, $this->entityFolder(self::$reader->id)[1]['folderId'], 'who may read finds it');
	}

	public function testWhoMayOnlyReadDoesntMakeIt(): void
	{
		$this->assertSame(['folderId' => null], $this->entityFolder(self::$reader->id, ['create' => false])[1]);
		$response = $this->entityFolder(self::$reader->id);
		$this->assertSame(['error', 'forbidden'], [$response[0], $response[1]['type'] ?? null], json_encode($response));
		$this->assertNull(NoteBook::findById($this->noteBook->id)->filesFolderId);
	}

	public function testWhoMayNotReadTheEntityDoesntLearnOfIt(): void
	{
		$this->entityFolder(self::$writer->id);
		foreach ([$this->entityFolder(self::$stranger->id), $this->entityFolder(self::$writer->id, ['entityId' => '999999999'])] as $response) {
			$this->assertSame(['error', 'notFound'], [$response[0], $response[1]['type'] ?? null], json_encode($response));
		}
	}

	public function testOnlyEntitiesWithFolders(): void
	{
		foreach (['NoSuchEntity', 'Group'] as $entity) {
			$response = $this->entityFolder(self::$writer->id, ['entity' => $entity]);
			$this->assertSame(['error', 'invalidArguments'], [$response[0], $response[1]['type'] ?? null], json_encode($response));
		}
	}

	public function testOnlyWhenTheNewModuleIsInUse(): void
	{
		FilesService::useImplementation(null);
		$response = $this->entityFolder(self::$writer->id);
		$this->assertSame('error', $response[0], json_encode($response));
		$this->assertNull(NoteBook::findById($this->noteBook->id)->filesFolderId);
	}
}
