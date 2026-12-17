<?php
namespace go\modules\community\documentserver\model;

use go\core\jmap\exception\InvalidArguments;
use go\core\model\User;
use go\core\util\DateTime;
use go\modules\community\documentserver\controller\DocumentAgentJob as DocumentAgentJobController;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Jobs of an AI assistant are done in the editor of its user. Only that user's editor can see, claim and complete
 * them, and a job is done once.
 */
class DocumentAgentJobTest extends TestCase
{
	use DocumentServerFixtureTrait;

	private static ?User $other = null;

	private $authState;

	public static function setUpBeforeClass(): void
	{
		$state = go()->getAuthState();
		try {
			self::setUpDocumentServer();
			self::actAs(User::ID_SUPER_ADMIN);
			$name = uniqid('dsjobother');
			$user = new User();
			$user->setValues(['username' => $name, 'displayName' => $name, 'email' => $name . '@example.com', 'password' => 'Pa55word!!xyz']);
			self::assertTrue($user->save(), $user->getValidationErrorsAsString());
			self::$other = $user;
			self::grantModuleRights([self::$owner, self::$other]);
		} catch (\Throwable $e) {
			self::tearDownAfterClass();
			throw $e;
		} finally {
			go()->setAuthState($state);
		}
	}

	public static function tearDownAfterClass(): void
	{
		$state = go()->getAuthState();
		self::actAs(User::ID_SUPER_ADMIN);
		if (self::$other) {
			User::delete(['id' => self::$other->id]);
			self::$other = null;
		}
		self::tearDownDocumentServer();
		go()->setAuthState($state);
	}

	protected function setUp(): void
	{
		$this->authState = go()->getAuthState();
	}

	protected function tearDown(): void
	{
		go()->getDbConnection()->delete('documentserver_agent_job', ['fileId' => self::$file->id])->execute();
		go()->setAuthState($this->authState);
	}

	private function job(string $kind = DocumentAgentJob::KIND_EDIT, array $operations = [['type' => 'replaceText', 'paragraph' => 0, 'find' => 'a', 'replace' => 'b']], ?int $sessionId = null): DocumentAgentJob
	{
		$job = DocumentAgentJob::make((int) self::$file->id, (int) self::$owner->id, 7, Author::agent(7, (int) self::$owner->id), 'Claude (for Owner)', $kind, $operations, DocumentAgentJob::PATH_TAB, $sessionId);
		$this->assertTrue($job->save(), $job->getValidationErrorsAsString());
		return $job;
	}

	public function testClaimAndComplete(): void
	{
		$job = $this->job();
		$fileId = (int) self::$file->id;
		$owner = (int) self::$owner->id;

		// Not for another user, not for another file
		$this->assertNull(DocumentAgentJob::claim($fileId, (int) self::$other->id, 'tabOther1'));
		$this->assertNull(DocumentAgentJob::claim($fileId + 1000000, $owner, 'tabFirst1'));

		$claimed = DocumentAgentJob::claim($fileId, $owner, 'tabFirst1');
		$this->assertSame($job->id, $claimed->id);
		$this->assertSame(DocumentAgentJob::STATUS_RUNNING, $claimed->status);
		$pluginJob = $claimed->toPluginJob();
		$this->assertGreaterThanOrEqual(DocumentAgentJob::TIMEOUT - 4, $pluginJob['timeout']);
		$this->assertLessThanOrEqual(DocumentAgentJob::TIMEOUT - 2, $pluginJob['timeout']);
		unset($pluginJob['timeout']);
		$this->assertSame([
			'id' => (string) $job->id,
			'fileId' => (string) $fileId,
			'kind' => DocumentAgentJob::KIND_EDIT,
			'label' => 'Claude (for Owner)',
			'authorId' => Author::agent(7, $owner),
			'operations' => [['type' => 'replaceText', 'paragraph' => 0, 'find' => 'a', 'replace' => 'b']]
		], $pluginJob);

		// A second tab of the user doesn't get it again
		$this->assertNull(DocumentAgentJob::claim($fileId, $owner, 'tabSecond'));

		// Only the tab that claimed it completes it
		$this->assertFalse(DocumentAgentJob::complete((int) $job->id, $owner, 'tabSecond', ['ok' => true]));
		$this->assertFalse(DocumentAgentJob::complete((int) $job->id, (int) self::$other->id, 'tabFirst1', ['ok' => true]));
		$this->assertTrue(DocumentAgentJob::complete((int) $job->id, $owner, 'tabFirst1', ['ok' => true, 'applied' => 1]));
		// Once
		$this->assertFalse(DocumentAgentJob::complete((int) $job->id, $owner, 'tabFirst1', ['ok' => false]));

		$done = DocumentAgentJob::findById($job->id);
		$this->assertSame(DocumentAgentJob::STATUS_DONE, $done->status);
		$this->assertSame(['ok' => true, 'applied' => 1], $done->getResult());
		$this->assertNotNull($done->finishedAt);
		$this->assertTrue($done->isFinished());
	}

	/**
	 * The tab would make the changes after the server told the assistant that they weren't made
	 */
	public function testJobAboutToExpireIsNotClaimed(): void
	{
		$job = $this->job();
		go()->getDbConnection()->update('documentserver_agent_job', ['createdAt' => new DateTime('-' . (DocumentAgentJob::TIMEOUT - 3) . ' seconds')], ['id' => $job->id])->execute();
		$this->assertNull(DocumentAgentJob::claim((int) self::$file->id, (int) self::$owner->id, 'tabFirst1'));

		go()->getDbConnection()->update('documentserver_agent_job', ['createdAt' => new DateTime('-' . (DocumentAgentJob::TIMEOUT - 10) . ' seconds')], ['id' => $job->id])->execute();
		$claimed = DocumentAgentJob::claim((int) self::$file->id, (int) self::$owner->id, 'tabFirst1');
		$this->assertNotNull($claimed);
		$this->assertLessThanOrEqual(8, $claimed->toPluginJob()['timeout']);
	}

	public function testFailedResult(): void
	{
		$job = $this->job();
		DocumentAgentJob::claim((int) self::$file->id, (int) self::$owner->id, 'tabFirst1');
		$this->assertTrue(DocumentAgentJob::complete((int) $job->id, (int) self::$owner->id, 'tabFirst1', ['ok' => false, 'error' => 'Not found']));
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, DocumentAgentJob::findById($job->id)->status);
	}

	public function testExpiredJobCantBeCompleted(): void
	{
		$job = $this->job();
		DocumentAgentJob::claim((int) self::$file->id, (int) self::$owner->id, 'tabFirst1');
		$this->assertTrue(DocumentAgentJob::expire((int) $job->id));
		$this->assertFalse(DocumentAgentJob::expire((int) $job->id));

		$this->assertFalse(DocumentAgentJob::complete((int) $job->id, (int) self::$owner->id, 'tabFirst1', ['ok' => true]));
		$this->assertSame(DocumentAgentJob::STATUS_EXPIRED, DocumentAgentJob::findById($job->id)->status);
		$this->assertNull(DocumentAgentJob::findUnfinished((int) self::$file->id));
	}

	public function testResultSizeIsLimited(): void
	{
		$job = $this->job(DocumentAgentJob::KIND_READ, []);
		DocumentAgentJob::claim((int) self::$file->id, (int) self::$owner->id, 'tabFirst1');
		$big = ['ok' => true, 'data' => ['markdown' => str_repeat('x', DocumentAgentJob::MAX_RESULT_SIZE)]];
		$this->assertTrue(DocumentAgentJob::complete((int) $job->id, (int) self::$owner->id, 'tabFirst1', $big));

		$this->assertSame(['ok' => false, 'error' => 'The result is too large'], DocumentAgentJob::findById($job->id)->getResult());
		$this->assertSame(DocumentAgentJob::STATUS_DONE, DocumentAgentJob::findById($job->id)->status);
	}

	/**
	 * A job of the Document Builder is finished by the server, never by a tab, and only while it runs
	 */
	public function testFinishBuilderJob(): void
	{
		$job = DocumentAgentJob::make((int) self::$file->id, (int) self::$owner->id, 7, Author::agent(7, (int) self::$owner->id), 'Claude (for Owner)', DocumentAgentJob::KIND_READ, [], DocumentAgentJob::PATH_BUILDER);
		$job->status = DocumentAgentJob::STATUS_RUNNING;
		$this->assertTrue($job->save(), $job->getValidationErrorsAsString());
		$this->assertNull(DocumentAgentJob::claim((int) self::$file->id, (int) self::$owner->id, 'tabFirst1'));
		$this->assertFalse(DocumentAgentJob::complete((int) $job->id, (int) self::$owner->id, 'tabFirst1', ['ok' => true]));

		DocumentAgentJob::finish((int) $job->id, ['ok' => true, 'data' => ['markdown' => 'Text']]);
		$done = DocumentAgentJob::findById($job->id);
		$this->assertSame(DocumentAgentJob::STATUS_DONE, $done->status);
		$this->assertSame('Text', $done->getResult()['data']['markdown']);

		// Finished once
		DocumentAgentJob::finish((int) $job->id, ['ok' => false, 'error' => 'Again']);
		$this->assertSame(DocumentAgentJob::STATUS_DONE, DocumentAgentJob::findById($job->id)->status);

		$failed = DocumentAgentJob::make((int) self::$file->id, (int) self::$owner->id, 7, Author::agent(7, (int) self::$owner->id), 'Claude (for Owner)', DocumentAgentJob::KIND_EDIT, [], DocumentAgentJob::PATH_BUILDER);
		$failed->status = DocumentAgentJob::STATUS_RUNNING;
		$this->assertTrue($failed->save());
		DocumentAgentJob::finish((int) $failed->id, ['ok' => false, 'error' => 'Operation 1: "x" wasn\'t found.']);
		$this->assertSame(DocumentAgentJob::STATUS_FAILED, DocumentAgentJob::findById($failed->id)->status);

		// Not a job of a tab
		$tabJob = $this->job();
		DocumentAgentJob::claim((int) self::$file->id, (int) self::$owner->id, 'tabFirst1');
		DocumentAgentJob::finish((int) $tabJob->id, ['ok' => true]);
		$this->assertSame(DocumentAgentJob::STATUS_RUNNING, DocumentAgentJob::findById($tabJob->id)->status);
	}

	public function testOnlyTheUserSeesJobs(): void
	{
		$job = $this->job();

		self::actAs((int) self::$other->id);
		$response = (new DocumentAgentJobController())->get(['ids' => [$job->id]]);
		$this->assertSame([], $response['list']);
		$this->assertSame([$job->id], $response['notFound']);

		self::actAs((int) self::$owner->id);
		$response = (new DocumentAgentJobController())->get(['ids' => [$job->id]]);
		$this->assertCount(1, $response['list']);
		$this->assertSame(DocumentAgentJob::KIND_EDIT, $response['list'][0]['kind']);
		// The tab that claims a job isn't shown, not even to the user
		$this->assertArrayNotHasKey('tabId', $response['list'][0]);
	}

	public function testControllerClaimsOnlyJobsOfTheCurrentUser(): void
	{
		$job = $this->job();

		self::actAs((int) self::$other->id);
		$controller = new DocumentAgentJobController();
		$this->assertSame(['job' => null], $controller->claim(['fileId' => self::$file->id, 'tabId' => 'tabOther1']));
		$this->assertSame(['success' => false], $controller->complete(['id' => $job->id, 'tabId' => 'tabOther1', 'result' => ['ok' => true]]));

		self::actAs((int) self::$owner->id);
		$controller = new DocumentAgentJobController();
		$this->assertSame((string) $job->id, $controller->claim(['fileId' => (string) self::$file->id, 'tabId' => 'tabOwner1'])['job']['id']);

		// Another user can't complete it, even with the tab id
		self::actAs((int) self::$other->id);
		$this->assertSame(['success' => false], (new DocumentAgentJobController())->complete(['id' => $job->id, 'tabId' => 'tabOwner1', 'result' => ['ok' => true]]));

		self::actAs((int) self::$owner->id);
		$this->assertSame(['success' => true], (new DocumentAgentJobController())->complete(['id' => (string) $job->id, 'tabId' => 'tabOwner1', 'result' => ['ok' => true]]));
	}

	public static function invalidArgumentsProvider(): array
	{
		return [
			'claim without file' => ['claim', ['tabId' => 'tabOwner1']],
			'claim with file as array' => ['claim', ['fileId' => [1], 'tabId' => 'tabOwner1']],
			'claim with short tab' => ['claim', ['fileId' => 1, 'tabId' => 'short']],
			'claim with tab with other characters' => ['claim', ['fileId' => 1, 'tabId' => 'tab<script>']],
			'complete without id' => ['complete', ['tabId' => 'tabOwner1', 'result' => []]],
			'complete with result as string' => ['complete', ['id' => 1, 'tabId' => 'tabOwner1', 'result' => 'ok']],
			'complete without tab' => ['complete', ['id' => 1, 'result' => []]],
		];
	}

	#[DataProvider('invalidArgumentsProvider')]
	public function testInvalidArguments(string $method, array $params): void
	{
		self::actAs((int) self::$owner->id);
		$this->expectException(InvalidArguments::class);
		(new DocumentAgentJobController())->$method($params);
	}

	public function testAuthorsSince(): void
	{
		$session = EditSession::open((int) self::$file->id, 1000);
		try {
			$sessionId = (int) $session->id;
			$owner = (int) self::$owner->id;

			$old = $this->job(sessionId: $sessionId);
			$new = $this->job(sessionId: $sessionId);
			$comment = $this->job(DocumentAgentJob::KIND_EDIT, [['type' => 'addComment', 'paragraph' => 0, 'find' => null, 'text' => 'x']], $sessionId);
			$read = $this->job(DocumentAgentJob::KIND_READ, [], $sessionId);
			$failed = $this->job(sessionId: $sessionId);
			foreach ([$old, $new, $comment, $read, $failed] as $job) {
				DocumentAgentJob::claim((int) self::$file->id, $owner, 'tabFirst1');
				DocumentAgentJob::complete((int) $job->id, $owner, 'tabFirst1', ['ok' => $job !== $failed]);
			}

			// Another assistant for the old job
			go()->getDbConnection()->update('documentserver_agent_job',
				['authorId' => Author::agent(8, $owner), 'label' => 'Old', 'finishedAt' => new DateTime('-1 hour')],
				['id' => $old->id])->execute();

			$this->assertSame([Author::agent(8, $owner) => 'Old', Author::agent(7, $owner) => 'Claude (for Owner)'], DocumentAgentJob::authorsSince($sessionId, null));
			$this->assertSame([Author::agent(7, $owner) => 'Claude (for Owner)'], DocumentAgentJob::authorsSince($sessionId, new DateTime('-10 minutes')));
			$this->assertSame([], DocumentAgentJob::authorsSince($sessionId + 1000000, null));
		} finally {
			go()->getDbConnection()->delete('documentserver_agent_job', ['fileId' => self::$file->id])->execute();
			go()->getDbConnection()->delete('documentserver_session', ['id' => $session->id])->execute();
		}
	}

	/**
	 * The document server names the user for the changes of their assistant, so the jobs add the assistant
	 */
	public function testSaveRecordsTheAssistantAsAuthor(): void
	{
		$session = EditSession::open((int) self::$file->id, 1000);
		$fileId = (int) self::$file->id;
		try {
			$owner = (int) self::$owner->id;
			$job = $this->job(sessionId: (int) $session->id);
			DocumentAgentJob::claim($fileId, $owner, 'tabFirst1');
			DocumentAgentJob::complete((int) $job->id, $owner, 'tabFirst1', ['ok' => true]);

			$file = \GO\Files\Model\File::model()->findByPk($fileId, false, true);
			$controller = (new \ReflectionClass(\go\modules\community\documentserver\controller\CallbackController::class))->newInstanceWithoutConstructor();
			$afterSave = new \ReflectionMethod($controller, 'afterSave');
			$data = ['history' => ['changes' => [['user' => ['id' => (string) $owner, 'name' => 'Owner'], 'created' => gmdate('Y-m-d H:i:s')]]]];
			$afterSave->invoke($controller, \go\modules\community\files\service\FilesService::system()->getFile($fileId), $data, EditSession::findById((int) $session->id), true);

			clearstatcache();
			$this->assertSame(
				[Author::agent(7, $owner) => 'Claude (for Owner)', (string) $owner => 'Owner'],
				VersionAuthor::find($fileId, (int) $file->fsFile->mtime())
			);
		} finally {
			go()->getDbConnection()->delete('documentserver_version_author', ['fileId' => $fileId])->execute();
			go()->getDbConnection()->delete('documentserver_session', ['id' => $session->id])->execute();
		}
	}

	public function testCollectGarbage(): void
	{
		$old = $this->job();
		$recent = $this->job();
		go()->getDbConnection()->update('documentserver_agent_job', ['createdAt' => new DateTime('-31 days')], ['id' => $old->id])->execute();

		DocumentAgentJob::collectGarbage();

		$this->assertNull(DocumentAgentJob::findById($old->id));
		$this->assertNotNull(DocumentAgentJob::findById($recent->id));
	}
}
