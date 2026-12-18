<?php

namespace go\modules\community\files\model;

use go\modules\community\files\http\NodeContent;

/**
 * Downloads: the download event that may refuse one, and the entries in the history
 */
class FileDownloadTest extends FileNodeTestCase
{
	/**
	 * The node that the listener refuses, only while a test sets it
	 */
	private static ?string $refuse = null;

	private static bool $listening = false;

	protected function setUp(): void
	{
		parent::setUp();
		if (!self::$listening) {
			// only for this request; it only acts while $refuse is set
			FileNode::on(FileNode::EVENT_DOWNLOAD, static::class, 'onDownload');
			self::$listening = true;
		}
	}

	protected function tearDown(): void
	{
		self::$refuse = null;
		parent::tearDown();
	}

	public static function onDownload(FileNode $node, ?FileShareLink $link): ?bool
	{
		return self::$refuse !== null && $node->id === self::$refuse ? false : null;
	}

	/**
	 * The download entries in the history of a node, as "user link"
	 */
	private function downloads(string $id): array
	{
		$rows = go()->getDbConnection()->select('createdBy, changes')->from('history_log_entry')
			->where('entityTypeId', '=', FileNode::entityType()->getId())->andWhere('entityId', '=', $id)
			->andWhere('action', '=', 7)->orderBy(['id' => 'ASC'])->all();
		return array_map(fn($r) => trim($r['createdBy'] . ' ' . $r['changes']), $rows);
	}

	public function testADownloadIsLoggedOnce(): void
	{
		$id = $this->file('a.txt', $this->root->id);

		$node = FileNode::findById($id);
		$this->assertTrue($this->beforeDownload(self::$reader->id, $node, 'GET', null));
		$this->assertTrue($this->beforeDownload(self::$reader->id, $node, 'HEAD', null));
		$this->assertTrue($this->beforeDownload(self::$reader->id, $node, 'GET', 'bytes=2-'));
		$this->assertSame([(string) self::$reader->id], $this->downloads($id), 'Not a HEAD, nor a range further on');

		$this->assertTrue($this->beforeDownload(self::$writer->id, $node, 'GET', 'bytes=0-1'));
		$this->assertSame([(string) self::$reader->id, (string) self::$writer->id], $this->downloads($id));

		[$status] = $this->request(self::$stranger->id, $id, 'GET');
		$this->assertSame(404, $status);
		$this->assertCount(2, $this->downloads($id));
	}

	/**
	 * Without sending the content, which can't be done in a test
	 */
	private function beforeDownload(int $userId, FileNode $node, string $method, ?string $range): bool
	{
		self::actAs($userId);
		try {
			return NodeContent::beforeDownload($node, $method, $range);
		} finally {
			self::actAs(\go\core\model\User::ID_SUPER_ADMIN);
		}
	}

	public function testAListenerMayRefuseADownload(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		self::$refuse = $id;
		[$status, $body] = $this->request(self::$reader->id, $id, 'GET');
		$this->assertSame(403, $status);
		$this->assertSame('', $body);
		$this->assertSame([], $this->downloads($id));
	}

	public function testADownloadThroughAShareLinkIsLoggedWithTheLink(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		self::actAs(self::$writer->id);
		$link = new FileShareLink();
		$link->setValues(['nodeId' => $id, 'expiresAt' => new \go\core\util\DateTime('+1 day')]);
		$this->assertTrue($link->save(), $link->getValidationErrorsAsString());
		self::actAs(\go\core\model\User::ID_SUPER_ADMIN);

		// as the public page does, without a user
		go()->setAuthState(new \go\core\auth\TemporaryState());
		try {
			$node = \go\modules\community\files\http\SharedPage::resolve($link->getToken());
			$this->assertTrue(NodeContent::beforeDownload($node, 'GET', null, $link));
		} finally {
			self::actAs(\go\core\model\User::ID_SUPER_ADMIN);
		}
		$this->assertSame([self::$writer->id . ' {"shareLink":"' . $link->id . '"}'], $this->downloads($id), 'Of who shared it, not the admin');

		// a user who is logged in is who downloads it
		self::actAs(self::$reader->id);
		try {
			$this->assertTrue(NodeContent::beforeDownload($node, 'GET', null, $link));
		} finally {
			self::actAs(\go\core\model\User::ID_SUPER_ADMIN);
		}
		$this->assertSame(self::$reader->id . ' {"shareLink":"' . $link->id . '"}', $this->downloads($id)[1]);

		self::$refuse = $id;
		$this->assertFalse(NodeContent::beforeDownload($node, 'GET', null, $link));
	}
}
