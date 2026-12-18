<?php

namespace go\modules\legacy\email;

use GO\Email\Controller\MessageController;
use GO\Email\Model\Account;
use GO\Email\Model\Filter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/fixtures/SharedAccountTrait.php';

/**
 * Listing the mail of an account runs the filters of the account, which move mail, and expunges the mailbox. Users who
 * may only read a shared account may not change its mail, so only users with "Use account" do that.
 */
class MessageStorePermissionTest extends TestCase
{
	use SharedAccountTrait;

	private $process;
	private $pipes;
	private string $logFile;

	/**
	 * @param string|null $subject When given, the server has one unseen message with this subject
	 * @param string|null $folder The folder the filter on "spam" moves mail to
	 */
	private function startServer(?string $subject = null, ?string $folder = 'Junk', bool $markAsRead = false): void
	{
		$this->logFile = tempnam(sys_get_temp_dir(), 'fakeimap');
		$command = [PHP_BINARY, __DIR__ . '/fixtures/fake-imap-server.php', $this->logFile];
		if (isset($subject)) {
			$command[] = $subject;
		}
		$this->process = proc_open(
			$command,
			[0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$this->pipes
		);
		$port = (int) fgets($this->pipes[1]);
		$this->assertGreaterThan(0, $port, 'The fake IMAP server did not start');

		$this->actAs(\go\core\model\User::ID_SUPER_ADMIN);
		$account = Account::model()->findByPk($this->account->id, false, true);
		$account->port = $port;
		$account->checkImapConnectionOnSave = false;
		$this->assertTrue($account->save(true));

		$filter = new Filter();
		$filter->account_id = $this->account->id;
		$filter->field = 'subject';
		$filter->keyword = 'spam';
		$filter->folder = $folder;
		$filter->mark_as_read = $markAsRead ? '1' : '0';
		$this->assertTrue($filter->save(true), var_export($filter->getValidationErrors(), true));
	}

	/**
	 * Run the filters of the account on the INBOX
	 */
	private function filter(): string
	{
		$this->actAs($this->other->id);
		$account = Account::model()->findByPk($this->account->id);
		$this->invoke(new MessageController(), '_filterMessages', ['INBOX', $account]);
		return file_get_contents($this->logFile);
	}

	public function testFilterMovesMatchingMail(): void
	{
		$this->setUpSharedAccount(\GO\Base\Model\Acl::CREATE_PERMISSION);
		$this->startServer('cheap spam offer');

		$commands = $this->filter();

		$this->assertStringContainsString('UID MOVE 1 "Junk"', $commands);
	}

	/**
	 * Filters from older versions can have an empty folder. They only mark the mail as read and the mail list still
	 * loads.
	 */
	public function testFilterWithoutFolderOnlyMarksAsRead(): void
	{
		$this->setUpSharedAccount(\GO\Base\Model\Acl::CREATE_PERMISSION);
		$this->startServer('cheap spam offer', '', true);

		$commands = $this->filter();

		$this->assertMatchesRegularExpression('/UID STORE 1 \+FLAGS.*\\\\Seen/', $commands, "The mail was not marked as read");
		$this->assertStringNotContainsString('MOVE', $commands);
		$this->assertStringNotContainsString('COPY', $commands);
	}

	protected function tearDown(): void
	{
		if (isset($this->process)) {
			fclose($this->pipes[0]);
			proc_terminate($this->process);
			proc_close($this->process);
			unlink($this->logFile);
		}
		$this->tearDownSharedAccount();
	}

	private function store(int $userId): string
	{
		$this->actAs($userId);
		try {
			$this->invoke(new MessageController(), 'actionStore', [['account_id' => $this->account->id, 'mailbox' => 'INBOX']]);
		} catch (\Throwable $e) {
			// the fake server doesn't return real mail
		}
		return file_get_contents($this->logFile);
	}

	public static function readLevels(): array
	{
		return [
			'read only' => [\GO\Base\Model\Acl::READ_PERMISSION],
			'delegated' => [Account::ACL_DELEGATED_PERMISSION],
		];
	}

	#[DataProvider('readLevels')]
	public function testReaderDoesNotRunFiltersOrExpunge(int $level): void
	{
		$this->setUpSharedAccount($level);
		$this->startServer();

		$commands = $this->store($this->other->id);

		$this->assertStringContainsString('SELECT "INBOX"', $commands, "The mailbox was not opened");
		$this->assertStringNotContainsString('EXPUNGE', $commands);
		// the filters search the unseen mail by arrival
		$this->assertStringNotContainsString('UID SORT (ARRIVAL) US-ASCII UNSEEN', $commands, "The filters were run");
	}

	public function testUserOfAccountRunsFiltersAndExpunge(): void
	{
		$this->setUpSharedAccount(\GO\Base\Model\Acl::CREATE_PERMISSION);
		$this->startServer();

		$commands = $this->store($this->other->id);

		$this->assertStringContainsString('EXPUNGE', $commands);
		$this->assertStringContainsString('UID SORT (ARRIVAL) US-ASCII UNSEEN', $commands, "The filters were not run");
	}
}
