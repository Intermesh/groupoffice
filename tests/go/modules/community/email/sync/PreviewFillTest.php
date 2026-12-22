<?php

namespace go\modules\community\email\sync;

use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\Message;
use go\core\util\DateTime;
use go\modules\community\email\AccountFixtureTrait;
use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\email\ImapReplayTrait;
use go\modules\community\email\model\Email;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../fixtures/AccountFixtureTrait.php';
require_once __DIR__ . '/../fixtures/ImapReplayTrait.php';

/**
 * Messages without a preview get one after a client read them with Email/get
 */
class PreviewFillTest extends TestCase
{
	use AccountFixtureTrait;
	use ImapReplayTrait;

	/**
	 * @var array<int, int> E-mail IDs by INBOX UID
	 */
	private array $emails = [];

	public static function setUpBeforeClass(): void
	{
		self::setUpUsers();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownUsers();
	}

	protected function setUp(): void
	{
		$this->setUpAccount();
		$this->resetTasks();

		go()->getDbConnection()->insert('email_mailbox', [
			'emailAccountId' => $this->account->id, 'name' => 'INBOX', 'imapName' => 'INBOX', 'role' => 'inbox',
		])->execute();
		$inboxId = (int) go()->getDbConnection()->getPDO()->lastInsertId();

		$index = new EmailIndex((int) $this->account->id, (int) $this->account->getAclId());
		foreach ([5 => null, 6 => 'Already there'] as $uid => $preview) {
			$message = new Message(ImapMailbox::forName(new Connection(), 'INBOX'), $uid);
			$message->flags = ['\\Seen'];
			$message->internaldate = new DateTime('2025-01-01 10:00:00');
			$message->size = 100;
			$message->subject = 'Message ' . $uid;
			$message->setBodyStructure(['TEXT', 'PLAIN', ['CHARSET', 'utf-8'], null, null, '7BIT', '10', '1']);
			$this->emails[$uid] = $index->addMessage($inboxId, $message, $preview);
		}
		$index->flush();
	}

	protected function tearDown(): void
	{
		$this->resetTasks();
		$this->stopServer();
		$this->tearDownAccount();
	}

	private function resetTasks(): void
	{
		(new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->setValue(PostResponseProcessor::get(), []);
		(new \ReflectionProperty(PreviewFill::class, 'requested'))->setValue(null, []);
	}

	/**
	 * @return \Closure[]
	 */
	private function tasks(): array
	{
		return (new \ReflectionProperty(PostResponseProcessor::class, 'tasks'))->getValue(PostResponseProcessor::get());
	}

	private function get(?array $properties): array
	{
		$params = ['ids' => array_values($this->emails)];
		if (isset($properties)) {
			$params['properties'] = $properties;
		}
		return (new EmailController())->get($params)->getArray()['list'];
	}

	private function preview(int $uid): ?string
	{
		return go()->getDbConnection()->selectSingleValue('preview')->from('email_email')->where('id', '=', $this->emails[$uid])->single();
	}

	public function testEmailGetReadsTheMissingPreviewsAfterTheResponse(): void
	{
		$this->actAs('reader');
		$list = $this->get(['id', 'preview']);
		$this->assertSame([null, 'Already there'], array_column($list, 'preview'), 'the response doesn\'t wait');
		$this->assertCount(1, $this->tasks());

		$this->serve(fn() => array_merge(
			$this->select('INBOX'),
			// only the message without a preview
			$this->command('UID FETCH 5 (BODYSTRUCTURE)',
				"* 1 FETCH (UID 5 BODYSTRUCTURE (\"TEXT\" \"PLAIN\" (\"CHARSET\" \"utf-8\") NIL NIL \"7BIT\" 10 1 NIL NIL NIL NIL))\r\n"),
			$this->command('UID FETCH 5 (BODY.PEEK[1]<0.2048>)', "* 1 FETCH (UID 5 BODY[1]<0> {11}\r\nHello Anne!)\r\n"),
		));
		$state = Email::getState();
		$this->tasks()[0]();
		$this->assertReplayComplete();

		$this->assertSame('Hello Anne!', $this->preview(5));
		$this->assertNotSame($state, Email::getState(), 'the clients hear about the change');

		// once
		$this->resetTasks();
		$this->get(['id', 'preview']);
		$this->assertCount(0, $this->tasks());
	}

	/**
	 * A client that has the messages in its cache already lists them with Email/query only
	 */
	public function testEmailQueryReadsTheMissingPreviewsToo(): void
	{
		$this->actAs('reader');
		$ids = (new EmailController())->query(['filter' => ['emailAccountId' => $this->account->id]])->getArray()['ids'];
		$this->assertCount(2, $ids);
		$this->assertCount(1, $this->tasks());

		$this->actAs('stranger');
		$this->resetTasks();
		(new EmailController())->query(['filter' => ['emailAccountId' => $this->account->id]]);
		$this->assertCount(0, $this->tasks(), 'only the messages the user may read');
	}

	public function testOnlyWhenThePreviewIsAskedFor(): void
	{
		$this->actAs('reader');
		$this->get(['id', 'subject']);
		$this->assertCount(0, $this->tasks());

		// all properties
		$this->get(null);
		$this->assertCount(1, $this->tasks());
	}

	/**
	 * Email/get returns only the messages that the user may read
	 */
	public function testNotForAStranger(): void
	{
		$this->actAs('stranger');
		$this->assertSame([], $this->get(['id', 'preview']));
		$this->assertCount(0, $this->tasks());
	}

	/**
	 * Many mail servers block an IP after failed logins: nothing connects, the account points to a closed port
	 */
	public function testNotForAnAccountWhoseLoginFailed(): void
	{
		// a new account with a password has a row already
		go()->getDbConnection()->delete('email_account_sync', ['emailAccountId' => $this->account->id])->execute();
		go()->getDbConnection()->insert('email_account_sync', [
			'emailAccountId' => $this->account->id, 'status' => AccountSync::STATUS_NEEDS_ATTENTION,
		])->execute();

		PreviewFill::run([$this->emails[5]]);

		$this->assertNull($this->preview(5));
	}
}
