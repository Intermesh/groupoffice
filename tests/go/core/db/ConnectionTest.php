<?php

namespace go\core\db;

use Exception;
use go\core\App;
use go\core\event\Listeners;
use go\core\model\User;
use go\core\orm\EntityType;
use go\modules\community\addressbook\model\Address;
use go\modules\community\addressbook\model\AddressBook;
use go\modules\community\addressbook\model\Contact;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Throwable;

class ConnectionTest extends TestCase {

	private function getAddressBook() {
		$addressBook = AddressBook::find()->where(['name' => 'Test'])->single();
		if(!$addressBook) {
			$addressBook = new AddressBook();
			$addressBook->name = "Test";
			$success = $addressBook->save();

			$this->assertEquals(true, $success);
		}
		return $addressBook;
	}
	public function testConnect() {
		$id = go()->getDbConnection()->getId();

		//for some db activity
		$user1 = User::findById(1);
		$user2 = \GO\Base\Model\User::model()->findByPk(1);
		$contact = Contact::find()->single();

		$addressBook = $this->getAddressBook();

		$contact1 = new Contact();
		$contact1->addressBookId = $addressBook->id;
		$contact1->firstName = "John";
		$contact1->lastName = "Doe";

		$contact1->addresses[0] = $a = new Address($contact1);

		$a->type = Address::TYPE_POSTAL;
		$a->address =	"Street 1";
		$a->city = "Den Bosch";
		$a->zipCode = "5222 AE";
		$a->countryCode = "NL";

	    $contact1->save();

//		sleep(1); // Meant for MySQL5.7 to allow the connection to close. This was probably the wrong spot.

		$exists = Connection::exists($id);

		$this->assertEquals(true, $exists);

		go()->getDbConnection()->disconnect();

		// allow one second for mysql 5.7 to close the connection
		sleep(1);
		$exists = Connection::exists($id);
		$this->assertEquals(false, $exists);
	}

	/**
	 * See issue #1573: a rolled back save used to leave stale entries in
	 * EntityType::$changes because it was never cleared on rollback. Those
	 * stale entries (referencing data that no longer exists after the
	 * rollback) then broke the whole batched core_change insert in
	 * EntityType::push().
	 */
	public function testRollbackDiscardsChangesQueuedDuringTransaction() {
		$changesProp = new ReflectionProperty(EntityType::class, 'changes');

		$snapshotProp = new ReflectionProperty(EntityType::class, 'changesSnapshot');

		$originalChanges = $changesProp->getValue();
		$originalSnapshot = $snapshotProp->getValue();

		try {
			// Changes queued and already committed before this transaction started.
			$beforeTransaction = ['1' => ['100' => ['entityId' => 100, 'aclId' => 1, 'destroyed' => false]]];
			$changesProp->setValue(null, $beforeTransaction);

			go()->getDbConnection()->beginTransaction();

			// Simulate changes queued by entities saved (and nested-committed) during
			// this transaction, referencing data that only exists because of it.
			$duringTransaction = $beforeTransaction;
			$duringTransaction['2'] = ['200' => ['entityId' => 200, 'aclId' => 999999, 'destroyed' => false]];
			$changesProp->setValue(null, $duringTransaction);

			go()->getDbConnection()->rollBack();

			$this->assertEquals(
				$beforeTransaction,
				$changesProp->getValue(),
				"Changes queued during a rolled back transaction must be discarded, while changes queued before it must survive."
			);
			$this->assertNull($snapshotProp->getValue(), "The snapshot must be consumed after a rollback.");
		} finally {
			$changesProp->setValue(null, $originalChanges);
			$snapshotProp->setValue(null, $originalSnapshot);
		}
	}

	/**
	 * Same as testRollbackDiscardsChangesQueuedDuringTransaction() but going
	 * through the real production path: Entity::save() -> Entity::rollback()
	 * -> Connection::rollBack(), instead of calling Connection::rollBack()
	 * directly. Entity::rollback() only calls Connection::rollBack() when
	 * go()->getDbConnection()->inTransaction() is still true, so this proves
	 * that guard doesn't prevent EntityType::$changes from being cleared for
	 * an ordinary failed save.
	 *
	 * The AddressBook change queued by self::queueChangeAndThrow() below
	 * simulates what {@see \go\core\model\User::internalSave()} does for the
	 * personal AddressBook/NoteBook/TaskList it creates while saving a new
	 * user (see issue #1573): those saves complete (and queue their change)
	 * before the outer entity's own EVENT_SAVE/EVENT_BEFORE_SAVE fires.
	 */
	public function testFailedSaveDiscardsChangesQueuedDuringItThroughRealRollback() {
		$changesProp = new ReflectionProperty(EntityType::class, 'changes');

		$snapshotProp = new ReflectionProperty(EntityType::class, 'changesSnapshot');

		$originalChanges = $changesProp->getValue();
		$originalSnapshot = $snapshotProp->getValue();

		Contact::on(Contact::EVENT_BEFORE_SAVE, self::class, 'queueChangeAndThrow');

		try {
			$addressBook = $this->getAddressBook();
			self::$addressBookForTest = $addressBook;

			// Changes already queued (and, in a real request, already committed)
			// before this save starts.
			$baseline = $changesProp->getValue();

			$contact = new Contact();
			$contact->addressBookId = $addressBook->id;
			$contact->firstName = "Rollback";
			$contact->lastName = "Test";

			$threw = false;
			try {
				$contact->save();
			} catch(Throwable $e) {
				$threw = true;
			}

			$this->assertTrue($threw, "The EVENT_BEFORE_SAVE listener should have thrown and aborted the save.");

			$this->assertEquals(
				$baseline,
				$changesProp->getValue(),
				"A failed save must discard changes queued for nested entities during it (here: the AddressBook change queued by the listener), while changes queued before it must survive."
			);
			$this->assertNull($snapshotProp->getValue(), "The snapshot must be consumed after the save's rollback.");
		} finally {
			$changesProp->setValue(null, $originalChanges);
			$snapshotProp->setValue(null, $originalSnapshot);
			self::$addressBookForTest = null;
			// Drop the request-only listener we just added so it doesn't leak into other tests.
			Listeners::get()->clear();
		}
	}

	private static ?AddressBook $addressBookForTest = null;

	public static function queueChangeAndThrow($entity) {
		AddressBook::entityType()->change(self::$addressBookForTest);
		throw new Exception("Simulated failure during save to test EntityType::\$changes rollback");
	}

	public function testCommitDiscardsChangesSnapshot() {
		$changesProp = new ReflectionProperty(EntityType::class, 'changes');

		$snapshotProp = new ReflectionProperty(EntityType::class, 'changesSnapshot');

		$originalChanges = $changesProp->getValue();
		$originalSnapshot = $snapshotProp->getValue();

		try {
			$changesProp->setValue(null, []);

			go()->getDbConnection()->beginTransaction();
			go()->getDbConnection()->commit();

			$this->assertNull($snapshotProp->getValue(), "A successful commit must discard the snapshot instead of leaving it around for a later unrelated rollback to restore.");
		} finally {
			$changesProp->setValue(null, $originalChanges);
			$snapshotProp->setValue(null, $originalSnapshot);
		}
	}

	public function testAfterTransactionRunsOnceAtOutermostCommit() {
		$conn = go()->getDbConnection();
		$runs = 0;
		$conn->beginTransaction();
		$conn->beginTransaction();
		$conn->afterTransaction(function() use (&$runs) { $runs++; });
		$conn->commit();
		$this->assertSame(0, $runs, "An inner commit must not run the callbacks");
		$conn->commit();
		$this->assertSame(1, $runs);

		$conn->beginTransaction();
		$conn->commit();
		$this->assertSame(1, $runs, "A callback runs only once");
	}

	public function testAfterTransactionRunsOnRollbackOnlyAtOutermostLevel() {
		$conn = go()->getDbConnection();
		$runs = 0;
		$conn->beginTransaction();
		$conn->beginTransaction();
		$conn->afterTransaction(function() use (&$runs) { $runs++; });
		$conn->rollBack();
		$this->assertSame(0, $runs, "An inner rollback must not run the callbacks: the outer commit may still commit");
		$conn->rollBack();
		$this->assertSame(1, $runs);
	}

	public function testThrowingAfterTransactionCallbackDoesNotStopOthers() {
		$conn = go()->getDbConnection();
		$ran = false;
		$conn->beginTransaction();
		$conn->afterTransaction(function() { throw new Exception("Simulated failure in an afterTransaction callback"); });
		$conn->afterTransaction(function() use (&$ran) { $ran = true; });
		$this->assertTrue($conn->commit());
		$this->assertTrue($ran);
	}

	/**
	 * Saving an item changes rows that other requests change too, like the state of its entity type. MariaDB 11.6.2 and
	 * later refuse that by default when the transaction already read the row.
	 */
	public function testTransactionCanChangeARowThatAnotherRequestChanged() {
		$conn = go()->getDbConnection();
		$config = go()->getConfig();
		$other = new Connection($conn->getDsn(), $config['db_user'], $config['db_pass']);

		$conn->exec("CREATE TABLE test_concurrent (id INT PRIMARY KEY, value INT NOT NULL) ENGINE=InnoDB");
		try {
			$conn->exec("INSERT INTO test_concurrent VALUES (1, 0)");
			$conn->beginTransaction();
			try {
				$this->assertEquals(0, $conn->query("SELECT value FROM test_concurrent WHERE id = 1")->fetchColumn());
				$other->exec("UPDATE test_concurrent SET value = value + 1 WHERE id = 1");
				$conn->exec("UPDATE test_concurrent SET value = value + 1 WHERE id = 1");
				$conn->commit();
			} finally {
				if ($conn->inTransaction()) {
					$conn->rollBack();
				}
			}
			$this->assertEquals(2, $conn->query("SELECT value FROM test_concurrent WHERE id = 1")->fetchColumn());
		} finally {
			$other->disconnect();
			$conn->exec("DROP TABLE test_concurrent");
		}
	}

}
