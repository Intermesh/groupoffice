<?php
namespace go\modules\community\documentserver\model;

use go\core\util\DateTime;
use go\modules\community\documentserver\DocumentServerFixtureTrait;
use PHPUnit\Framework\TestCase;

/**
 * A saved version records who made its changes, also guests and agents that aren't GroupOffice users
 */
class VersionAuthorTest extends TestCase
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

	private static function change(string $id, string $name, string $created): array
	{
		return ['created' => $created, 'user' => ['id' => $id, 'name' => $name]];
	}

	public function testAuthorsFromHistory(): void
	{
		$authors = VersionAuthor::fromCallback(['history' => ['changes' => [
			self::change('guest-4', 'Jane', '2026-12-04 10:00:00'),
			self::change('agent-2-1', 'Claude (for Admin)', '2026-12-04 10:01:00'),
			self::change('guest-4', 'Jane', '2026-12-04 10:02:00'),
			['created' => '2026-12-04 10:03:00', 'user' => ['id' => ['no string']]],
		]]]);

		$this->assertSame(['guest-4' => 'Jane', 'agent-2-1' => 'Claude (for Admin)'], $authors);
	}

	public function testChangesOfAnEarlierForceSaveAreLeftOut(): void
	{
		$authors = VersionAuthor::fromCallback(['history' => ['changes' => [
			self::change('guest-4', 'Jane', '2026-12-04 10:00:00'),
			self::change('guest-5', 'John', '2026-12-04 11:00:00'),
		]]], new DateTime('2026-12-04 10:30:00', new \DateTimeZone('UTC')));

		$this->assertSame(['guest-5' => 'John'], $authors);
	}

	public function testUsersWithoutHistoryGetTheirName(): void
	{
		$authors = VersionAuthor::fromCallback(['users' => [(string) self::$owner->id]]);
		$this->assertSame([(string) self::$owner->id => self::$owner->displayName], $authors);
	}

	public function testRecordAndFind(): void
	{
		VersionAuthor::record(self::$file->id, 1234, ['guest-4' => 'Jane', (string) self::$owner->id => self::$owner->displayName]);
		VersionAuthor::record(self::$file->id, 1234, ['guest-4' => 'Jane Doe']);

		$this->assertSame(
			['guest-4' => 'Jane Doe', (string) self::$owner->id => self::$owner->displayName],
			VersionAuthor::find(self::$file->id, 1234)
		);
		$this->assertSame([], VersionAuthor::find(self::$file->id, 999));

		go()->getDbConnection()->delete('documentserver_version_author', ['fileId' => self::$file->id])->execute();
	}
}
