<?php

namespace go\modules\community\files\dav;

use go\core\model\User;
use go\modules\community\files\model\FileNode;

require_once __DIR__ . '/DavTestCase.php';

/**
 * Locks of programs through WebDAV, which are the locks of the files module
 */
class DavLockTest extends DavTestCase
{
	private function send(User $user, string $method, string $path, array $headers = [], string $body = ''): int
	{
		return $this->dav($user->id, $method, $this->shared($path), $headers, $body)['status'];
	}

	private function transfer(User $user, string $method, string $from, string $to, array $headers = []): int
	{
		return $this->send($user, $method, $from,
			['Destination' => '/webdav/' . implode('/', array_map('rawurlencode', explode('/', $this->shared($to))))] + $headers);
	}

	/** @return array{status: int, headers: array<string, string>, body: string} */
	private function lock(User $user, string $path, string $scope = 'exclusive'): array
	{
		return $this->dav($user->id, 'LOCK', $this->shared($path), ['Timeout' => 'Second-3600'],
			'<?xml version="1.0"?><D:lockinfo xmlns:D="DAV:"><D:lockscope><D:' . $scope . '/></D:lockscope>'
			. '<D:locktype><D:write/></D:locktype><D:owner><D:href>Word</D:href></D:owner></D:lockinfo>');
	}

	/** The token of a new lock, like "opaquelocktoken:..." */
	private function token(User $user, string $path): string
	{
		$response = $this->lock($user, $path);
		$this->assertSame(200, $response['status'], $response['body']);
		return trim($response['headers']['lock-token'], '<>');
	}

	private function unlock(User $user, string $path, string $token): int
	{
		return $this->send($user, 'UNLOCK', $path, ['Lock-Token' => '<' . $token . '>']);
	}

	private function node(string $id): FileNode
	{
		return FileNode::find()->where('node.id', '=', $id)->single();
	}

	/** Lock as an editor of GroupOffice, or as "Lock" in the menu without an ID */
	private function lockOnTheWeb(User $user, string $id, ?string $lockId = null): void
	{
		self::actAs($user->id);
		$node = $this->node($id);
		if ($lockId === null) {
			$node->setLockedBy($user->id);
			$this->assertTrue($node->save());
		} else {
			$node->lock($lockId);
		}
		self::actAs(User::ID_SUPER_ADMIN);
	}

	private function discovery(User $user, string $path): string
	{
		return $this->dav($user->id, 'PROPFIND', $this->shared($path), ['Depth' => '0'],
			'<?xml version="1.0"?><d:propfind xmlns:d="DAV:"><d:prop><d:lockdiscovery/><d:supportedlock/></d:prop></d:propfind>')['body'];
	}

	public function testTheServerSupportsLocks(): void
	{
		$headers = $this->dav(self::$writer->id, 'OPTIONS', $this->shared())['headers'];
		$this->assertContains('2', array_map('trim', explode(',', $headers['dav'])), 'macOS connects read-only without it');
	}

	public function testLockSaveAndUnlock(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$before = $this->node($id);
		$response = $this->lock(self::$writer, 'a.txt');
		$token = trim($response['headers']['lock-token'], '<>');
		$this->assertStringContainsString($token, $response['body']);
		$this->assertStringContainsString('Word', $response['body']);
		$this->assertMatchesRegularExpression('/Second-1[78]\d\d</', $response['body'], 'The time that the lock really lasts');

		$node = $this->node($id);
		$this->assertSame((string) self::$writer->id, $node->getLockedBy(), 'The web shows it');
		$this->assertEquals($before->modified, $node->modified);

		// another program of the same user doesn't have the token
		$this->assertSame(423, $this->send(self::$writer, 'PUT', 'a.txt', [], 'x'));
		$this->assertSame(423, $this->lock(self::$writer, 'a.txt')['status']);
		$this->assertSame(204, $this->send(self::$writer, 'PUT', 'a.txt', ['If' => '(<' . $token . '>)'], 'saved'));

		$this->assertSame(409, $this->unlock(self::$writer, 'a.txt', 'opaquelocktoken:x'));
		$this->assertSame(204, $this->unlock(self::$writer, 'a.txt', $token));
		$this->assertNull($this->node($id)->activeLock());
		$this->assertSame(204, $this->unlock(self::$writer, 'a.txt', $token), 'Unlocking twice is fine');
		$this->assertSame(204, $this->send(self::$writer, 'PUT', 'a.txt', [], 'x'));
		$this->assertSame(412, $this->send(self::$writer, 'PUT', 'a.txt', ['If' => '(<' . $token . '>)'], 'x'), 'The lock is gone');
	}

	public function testRefresh(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->assertSame(400, $this->send(self::$writer, 'LOCK', 'a.txt'));
		$token = $this->token(self::$writer, 'a.txt');
		go()->getDbConnection()->update('files_node', ['lockExpiresAt' => new \go\core\util\DateTime('+60 seconds')], ['id' => $id])->execute();

		$response = $this->dav(self::$writer->id, 'LOCK', $this->shared('a.txt'), ['If' => '(<' . $token . '>)']);
		$this->assertSame(200, $response['status'], $response['body']);
		$this->assertStringContainsString($token, $response['body']);
		$this->assertGreaterThan(time() + 1700, $this->node($id)->activeLock()->expiresAt->getTimestamp());

		$this->assertSame(423, $this->send(self::$writer, 'LOCK', 'a.txt'));
		$this->assertSame(423, $this->send(self::$manager, 'LOCK', 'a.txt', ['If' => '(<' . $token . '>)']));
	}

	/**
	 * Whoever has the ID of a lock holds it, so others must not see it, and it doesn't help them
	 */
	public function testTheTokenIsOnlyForItsUser(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$token = $this->token(self::$writer, 'a.txt');

		$this->assertStringContainsString($token, $this->discovery(self::$writer, 'a.txt'));
		$xml = $this->discovery(self::$manager, 'a.txt');
		$this->assertStringContainsString('activelock', $xml);
		$this->assertStringContainsString(self::$writer->displayName, $xml);
		$this->assertStringNotContainsString('locktoken', $xml);

		$with = ['If' => '(<' . $token . '>)'];
		$this->assertSame(423, $this->send(self::$manager, 'PUT', 'a.txt', $with, 'x'));
		$this->assertSame(423, $this->send(self::$manager, 'DELETE', 'a.txt', $with));
		$this->assertSame(423, $this->transfer(self::$manager, 'MOVE', 'a.txt', 'b.txt', $with));
		$this->assertSame(409, $this->unlock(self::$manager, 'a.txt', $token));
		$this->assertNotNull($this->node($id)->activeLock());
		$this->assertSame(423, $this->lock(self::$manager, 'a.txt')['status']);
	}

	/**
	 * The name of a user is text, not XML
	 */
	public function testANameWithSpecialCharacters(): void
	{
		$name = self::$writer->displayName;
		$user = User::findById(self::$writer->id);
		$user->displayName = 'A & <b>';
		$this->assertTrue($user->save());
		try {
			$this->file('a.txt', $this->root->id);
			$this->token(self::$writer, 'a.txt');
			$xml = new \SimpleXMLElement($this->discovery(self::$manager, 'a.txt'));
			$this->assertSame('A & <b>', (string) $xml->xpath('//*[local-name()="owner"]')[0]);
		} finally {
			$user->displayName = $name;
			$user->save();
		}
	}

	/**
	 * An editor of GroupOffice has the file open: also a program of the same user must wait
	 */
	public function testAnEditorBlocksPrograms(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->lockOnTheWeb(self::$writer, $id, 'documentserver');
		foreach ([self::$writer, self::$manager] as $user) {
			$this->assertSame(423, $this->lock($user, 'a.txt')['status']);
			$this->assertSame(423, $this->send($user, 'PUT', 'a.txt', [], 'x'));
			$this->assertSame(423, $this->send($user, 'PUT', 'a.txt', ['If' => '(<opaquelocktoken:documentserver>)'], 'x'));
			$this->assertStringNotContainsString('documentserver', $this->discovery($user, 'a.txt'));
		}
		// a menu lock that the editor uses
		$id = $this->file('b.txt', $this->root->id);
		$this->lockOnTheWeb(self::$writer, $id);
		$this->lockOnTheWeb(self::$writer, $id, 'documentserver');
		$this->assertSame(423, $this->lock(self::$writer, 'b.txt')['status']);
	}

	public function testAProgramBlocksEditors(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->token(self::$writer, 'a.txt');
		$this->expectException(\go\modules\community\files\service\FileLocked::class);
		try {
			$this->lockOnTheWeb(self::$manager, $id, 'documentserver');
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}

	/**
	 * "Lock" in the menu keeps others out, not the user's own programs, and stays when they're done
	 */
	public function testAMenuLockOfTheUser(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->lockOnTheWeb(self::$writer, $id);
		$this->assertStringNotContainsString('activelock', $this->discovery(self::$writer, 'a.txt'));
		$this->assertSame(204, $this->send(self::$writer, 'PUT', 'a.txt', [], 'x'));
		$this->assertSame(423, $this->lock(self::$manager, 'a.txt')['status']);

		// a program that crashed, so it never unlocked
		$this->token(self::$writer, 'a.txt');
		$token = $this->token(self::$writer, 'a.txt');
		$with = ['If' => '(<' . $token . '>)'];
		$this->assertSame(204, $this->send(self::$writer, 'PUT', 'a.txt', $with, 'y'));
		$this->assertSame(200, $this->send(self::$writer, 'LOCK', 'a.txt', $with));
		$this->assertSame(204, $this->unlock(self::$writer, 'a.txt', $token));

		$lock = $this->node($id)->activeLock();
		$this->assertTrue($lock->isUserLock());
		$this->assertFalse($lock->isUsedByEditor());
		$this->assertSame(423, $this->send(self::$manager, 'PUT', 'a.txt', [], 'x'));
	}

	/**
	 * WebDAV makes the file, as programs lock a new file before they upload it
	 */
	public function testLockOfANewFile(): void
	{
		$response = $this->lock(self::$writer, 'new.txt');
		$this->assertSame(201, $response['status'], $response['body']);
		$token = trim($response['headers']['lock-token'], '<>');
		$this->assertSame(204, $this->send(self::$writer, 'PUT', 'new.txt', ['If' => '(<' . $token . '>)'], 'content'));
		$this->assertSame(204, $this->unlock(self::$writer, 'new.txt', $token));

		$this->assertSame(409, $this->lock(self::$writer, 'missing/new.txt')['status']);
		$this->assertSame(403, $this->lock(self::$reader, 'other.txt')['status']);
		$this->assertSame(404, $this->send(self::$writer, 'PROPFIND', 'other.txt', ['Depth' => '0']));
	}

	public function testWhatCannotBeLocked(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->folder('Folder', $this->root->id);
		$this->assertSame(403, $this->lock(self::$reader, 'a.txt')['status'], 'A reader opens it read-only');
		$this->assertSame(403, $this->lock(self::$writer, 'a.txt', 'shared')['status']);
		$this->assertSame(403, $this->lock(self::$writer, 'Folder')['status']);
		$this->assertSame(403, $this->lock(self::$writer, '')['status']);
		$this->assertNull($this->node($id)->activeLock());
		$this->assertNotSame(200, $this->lock(self::$stranger, 'a.txt')['status']);
	}

	public function testALockDoesNotMoveWithTheFile(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$token = $this->token(self::$manager, 'a.txt');
		$this->assertSame(423, $this->transfer(self::$manager, 'MOVE', 'a.txt', 'b.txt'));
		$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', 'a.txt', 'b.txt', ['If' => '(<' . $token . '>)']));
		$this->assertSame('b.txt', $this->node($id)->name);
		$this->assertNull($this->node($id)->activeLock());
		$this->token(self::$manager, 'b.txt');
	}

	public function testMoveOverALockedFile(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$this->file('new.tmp', $this->root->id);
		$token = $this->token(self::$manager, 'a.txt');
		$this->assertSame(423, $this->transfer(self::$manager, 'MOVE', 'new.tmp', 'a.txt'));
		$with = ['If' => '</webdav/' . implode('/', array_map('rawurlencode', explode('/', $this->shared('a.txt')))) . '> (<' . $token . '>)'];
		$this->assertSame(204, $this->transfer(self::$manager, 'MOVE', 'new.tmp', 'a.txt', $with));
		$this->assertNull($this->node($id)->activeLock());
	}

	public function testDeleteEndsTheLock(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$token = $this->token(self::$manager, 'a.txt');
		$this->assertSame(423, $this->send(self::$manager, 'DELETE', 'a.txt'));
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', 'a.txt', ['If' => '(<' . $token . '>)']));
		$this->assertTrue($this->node($id)->isInTrash());
		$this->assertNull($this->node($id)->activeLock());
	}

	/**
	 * A folder with an open file can't be moved or deleted
	 */
	public function testAFolderWithALockedFile(): void
	{
		$folder = $this->folder('Folder', $this->root->id);
		$sub = $this->folder('Sub', $folder);
		$this->file('a.txt', $sub);
		$token = $this->token(self::$writer, 'Folder/Sub/a.txt');
		foreach ([self::$writer, self::$manager] as $user) {
			$this->assertSame(423, $this->send($user, 'DELETE', 'Folder'));
			$this->assertSame(423, $this->transfer($user, 'MOVE', 'Folder', 'Other'));
		}
		$this->assertSame(204, $this->unlock(self::$writer, 'Folder/Sub/a.txt', $token));
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', 'Folder'));
	}

	public function testACopyIsNotLocked(): void
	{
		$this->file('a.txt', $this->root->id);
		$this->token(self::$writer, 'a.txt');
		$this->assertSame(201, $this->transfer(self::$writer, 'COPY', 'a.txt', 'b.txt'));
		$this->assertSame(204, $this->send(self::$manager, 'PUT', 'b.txt', [], 'x'));
	}

	public function testAnExpiredLock(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$token = $this->token(self::$writer, 'a.txt');
		go()->getDbConnection()->update('files_node', ['lockExpiresAt' => new \go\core\util\DateTime('-1 second')], ['id' => $id])->execute();
		$this->assertSame(204, $this->unlock(self::$writer, 'a.txt', $token));
		$this->token(self::$manager, 'a.txt');
	}

	/**
	 * The save of Office while it has the document locked: the document stays the same file
	 */
	public function testSaveOfOfficeWithALock(): void
	{
		$id = $this->file('report.docx', $this->root->id);
		$token = $this->token(self::$manager, 'report.docx');
		$this->assertSame(201, $this->send(self::$manager, 'PUT', '1A2B3C4D.tmp', [], 'new'));
		$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', 'report.docx', '5E6F7A8B.tmp', ['If' => '(<' . $token . '>)']));
		$this->assertSame(201, $this->transfer(self::$manager, 'MOVE', '1A2B3C4D.tmp', 'report.docx'));
		$this->assertSame(204, $this->send(self::$manager, 'DELETE', '5E6F7A8B.tmp'));
		$this->assertSame(204, $this->unlock(self::$manager, 'report.docx', $token));
		$this->assertSame('report.docx', $this->node($id)->name);
		$this->assertSame('new', $this->dav(self::$manager->id, 'GET', $this->shared('report.docx'))['body']);
		$this->token(self::$manager, 'report.docx');
	}

	/**
	 * Two requests that both loaded the file when it wasn't locked
	 */
	public function testOnlyOneGetsTheLock(): void
	{
		$id = $this->file('a.txt', $this->root->id);
		$first = $this->node($id);
		$second = $this->node($id);
		self::actAs(self::$writer->id);
		$first->lock('one');
		self::actAs(self::$manager->id);
		try {
			$second->lock('two');
			$this->fail('The file is locked already');
		} catch (\go\modules\community\files\service\FileLocked) {
			$this->assertSame('one', $this->node($id)->activeLock()->id);
		} finally {
			self::actAs(User::ID_SUPER_ADMIN);
		}
	}
}
