<?php
namespace go\modules\community\documentserver\model;

use go\modules\community\documentserver\controller\CallbackController;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * Everyone who opens a file while it's open in the editor gets the same document key
 */
class EditSessionTest extends TestCase
{
	use DocumentServerFixtureTrait;

	public static function setUpBeforeClass(): void
	{
		self::setUpDocumentServer();
	}

	public static function tearDownAfterClass(): void
	{
		self::tearDownDocumentServer();
	}

	protected function tearDown(): void
	{
		go()->getDbConnection()->delete('documentserver_session', ['fileId' => self::$file->id])->execute();
	}

	public function testSameKeyWhileOpen(): void
	{
		$first = EditSession::open(self::$file->id, 1000);
		$second = EditSession::open(self::$file->id, 1000);

		$this->assertSame($first->id, $second->id);
		$this->assertSame($first->docKey, $second->docKey);
		$this->assertMatchesRegularExpression('/^[0-9a-zA-Z._=-]{1,128}$/', $first->docKey);
	}

	public function testSameKeyAfterForceSave(): void
	{
		$session = EditSession::open(self::$file->id, 1000);
		$session->saved(2000);

		$this->assertSame($session->docKey, EditSession::open(self::$file->id, 2000)->docKey);
		$this->assertNotNull(EditSession::findById($session->id)->getSavedAt());
	}

	public function testNewKeyAfterClose(): void
	{
		$session = EditSession::open(self::$file->id, 1000);
		$session->close();

		$next = EditSession::open(self::$file->id, 1000);
		$this->assertNotSame($session->docKey, $next->docKey);
		$this->assertFalse(EditSession::findById($session->id)->isOpen());
	}

	public function testNewKeyWhenFileChangedOutsideTheEditor(): void
	{
		$session = EditSession::open(self::$file->id, 1000);
		$next = EditSession::open(self::$file->id, 3000);

		$this->assertNotSame($session->docKey, $next->docKey);
		// People who still have the old document open can save with the old key
		$this->assertNotNull(EditSession::findById($session->id));
		$this->assertSame($next->id, EditSession::findOpen(self::$file->id)->id);
	}

	public function testDocumentOpenedBeforeTheUpgradeKeepsItsKey(): void
	{
		$session = EditSession::open(self::$file->id, 1000, 'legacy1000');
		$this->assertSame('legacy1000', $session->docKey);
		$this->assertSame('legacy1000', EditSession::open(self::$file->id, 1000, 'legacy1000')->docKey);

		// The old key is only used once: a later session gets a key of its own
		$session->close();
		$this->assertNotSame('legacy1000', EditSession::open(self::$file->id, 1000, 'legacy1000')->docKey);
	}

	public function testConnectedUsers(): void
	{
		$session = EditSession::open(self::$file->id, 1000);
		$session->setConnectedUsers(['1', 'guest-4']);
		$session->setConnectedUsers(['guest-4', 'agent-2-1', ['not a string'], str_repeat('x', 65)]);

		$users = $session->getConnectedUsers();
		sort($users);
		$this->assertSame(['agent-2-1', 'guest-4'], $users);

		$session->close();
		$this->assertSame([], $session->getConnectedUsers());
	}

	/**
	 * The assistant only changes the stored file when nothing happened in the session for a while, see AgentService
	 */
	public function testLastActivity(): void
	{
		$session = EditSession::open(self::$file->id, 1000);
		$db = go()->getDbConnection();
		$db->update('documentserver_session', ['createdAt' => new \go\core\util\DateTime('-1 hour')], ['id' => $session->id])->execute();
		$session = EditSession::findById($session->id);
		$this->assertEqualsWithDelta(time() - 3600, $session->lastActivityAt()->getTimestamp(), 5);

		// Someone who left
		$session->setConnectedUsers(['1']);
		$session->setConnectedUsers([]);
		$this->assertEqualsWithDelta(time(), $session->lastActivityAt()->getTimestamp(), 5);

		$db->update('documentserver_session_user', ['connectedAt' => new \go\core\util\DateTime('-50 minutes'), 'disconnectedAt' => new \go\core\util\DateTime('-40 minutes')], ['sessionId' => $session->id])->execute();
		$this->assertEqualsWithDelta(time() - 2400, $session->lastActivityAt()->getTimestamp(), 5);

		// A save of the document server
		$session->saved(1000);
		$this->assertEqualsWithDelta(time(), EditSession::findById($session->id)->lastActivityAt()->getTimestamp(), 5);
	}

	public function testCallbackKeyMustBeTheKeyOfTheSession(): void
	{
		$session = EditSession::open(self::$file->id, 1000);
		$other = EditSession::open(self::$file->id, 4000);

		$this->assertTrue(CallbackController::isKeyOfSession($session, self::$file->id, $session->docKey));
		$this->assertFalse(CallbackController::isKeyOfSession($session, self::$file->id, $other->docKey));
		$this->assertFalse(CallbackController::isKeyOfSession($session, self::$file->id + 1, $session->docKey));
		$this->assertFalse(CallbackController::isKeyOfSession($session, self::$file->id, null));
		$this->assertFalse(CallbackController::isKeyOfSession(null, self::$file->id, $session->docKey));
	}

	public function testGarbageCollectionKeepsRecentAndOpenSessions(): void
	{
		$old = EditSession::open(self::$file->id, 1000);
		$old->close();
		go()->getDbConnection()->update('documentserver_session', ['closedAt' => new \go\core\util\DateTime('-' . (EditSession::KEEP_CLOSED_DAYS + 1) . ' days')], ['id' => $old->id])->execute();
		$recent = EditSession::open(self::$file->id, 1000);
		$recent->close();
		$open = EditSession::open(self::$file->id, 1000);

		EditSession::collectGarbage();

		$this->assertNull(EditSession::findById($old->id));
		$this->assertNotNull(EditSession::findById($recent->id));
		$this->assertNotNull(EditSession::findById($open->id));
	}
}
