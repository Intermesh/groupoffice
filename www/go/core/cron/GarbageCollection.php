<?php
namespace go\core\cron;

use Error;
use ErrorException;
use Exception;
use go\core\ErrorHandler;
use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\Alert;
use go\core\model\Client;
use go\core\model\CronJobSchedule;
use go\core\model\OauthAccessToken;
use go\core\model\RememberMe;
use go\core\util\DateTime;
use go\core\model\CronJob;
use function GO;
use go\core\db\Expression;
use go\core\db\Query;
use go\core\event\EventEmitterTrait;
use go\core\orm\EntityType;
use GO\Base\Db\ActiveRecord;
use go\core\model\Token;
use go\core\jmap\Entity;
use go\core\orm\Query as GoQuery;
use Throwable;

/**
 * This cron job cleans up garbage
 * 
 * It should run once a day and it cleans:
 * 
 * - BLOB storage
 * - core_change sync changelog
 *
 * Modules can use EVENT_RUN to extend the process
 *
 * For testing:
 *
 * docker compose exec -u www-data groupoffice ./www/cli.php core/System/runCron --name='GarbageCollection' --debug
 * 
 */
class GarbageCollection extends CronJob
{

	use EventEmitterTrait;

	/**
	 * Fires when the garbage collection job runs
	 */
	const EVENT_RUN = 'run';

	/**
	 * @throws Exception
	 * @throws Throwable
	 */
	public function run(CronJobSchedule $schedule): void
	{
		$this->change();
		$this->blobs();
		$this->links();
		$this->acls();
		$this->alerts();

		Token::collectGarbage();
		OauthAccessToken::collectGarbage();
		RememberMe::collectGarbage();
		Client::collectGarbage();
		//$this->tmpFiles();

		$this->fireEvent(self::EVENT_RUN);
	}

	/**
	 * Disabled because apache has isolated tmp folder
	 *
	 */
	private function tmpFiles() {
		$garbage = go()->getTmpFolder()->find(
			[
				'older' => new DateTime("-1 day"),
				'empty' => true
			]
		);

		foreach($garbage as $item) {
			$item->delete();
		}
	}

	private function alerts(): void
	{
		go()->debug("Cleaning up stale Alerts");
		$count = 0;
		do {
			Alert::delete(Alert::findStale()->limit(200));
			EntityType::push();
			$count += Alert::deleteLastCount();
		}while(Alert::deleteLastCount());
			go()->debug("Deleted " . $count . " stale alerts");
	}

	private function blobs(): void
	{
		go()->debug("Cleaning up BLOB's");
		$count = 0;
		do {
			$query = Blob::findStale()->limit(200);
			Blob::delete($query);
			EntityType::push();

			$count += Blob::deleteLastCount();
		}while(Blob::deleteLastCount());

		go()->debug("Deleted " . $count . " stale blobs");

		$stmt = go()->getDbConnection()->delete('core_blob_grant', (new Query())
			->where('expiresAt', '<', new DateTime()));
		$stmt->execute();
		go()->debug("Deleted " . $stmt->rowCount() . " expired blob grants");
	}

	private function acls(): void
	{
		go()->debug("Cleaning up ACL's");
		$count = 0;
		do {
			$query = Acl::findStale()->limit(200);
			Acl::delete($query);
			EntityType::push();
			$count += Acl::deleteLastCount();
		}while(Acl::deleteLastCount());
		go()->debug("Deleted " .  $count . " stale ACL's");
	}

	/**
	 * The number of changes {@see change()} removes per statement
	 */
	private static int $changeChunkSize = 5000;

	/**
	 * Removes the changes older than the setting syncChangesMaxAge, in chunks
	 *
	 * core_change has no index on createdAt. Before 2026-12 one DELETE removed all old changes in one transaction:
	 * about 160,000 rows for a day at 5 million changes, and 30 days' worth after the job didn't run for a month. A
	 * replica or a database cluster applies such a transaction as a whole. Now a SELECT without locks finds the next
	 * chunk in the order of the primary key, which follows the time of the push, and a DELETE removes only those rows
	 * by their ID, in its own transaction. All chunks together read the table once.
	 *
	 * Measured on MariaDB 11.8 with 5 million changes, 161,000 of them old: 4.5 seconds both ways. A push during it
	 * waited at most 3 ms, and 13 ms during the single DELETE.
	 */
	private function change() : void {

		go()->debug("Cleaning up changes");
		$date = new DateTime();
		$date->modify('-' .go()->getSettings()->syncChangesMaxAge.' days');

		$count = 0;
		$lastId = 0;
		do {
			$chunk = (new Query)
				->select('id, entityTypeId, modSeq')
				->from('core_change')
				->where('id', '>', $lastId)
				->andWhere('createdAt', '<', $date)
				->orderBy(['id' => 'ASC'])
				->limit(self::$changeChunkSize)
				->all();

			if(empty($chunk)) {
				break;
			}

			// Remember up to which modSeq the changes are removed, before removing them. A client state below it can't be
			// synced with changes anymore. See Entity::getChanges().
			$gcModSeqs = [];
			foreach($chunk as $record) {
				$gcModSeqs[$record['entityTypeId']] = max($gcModSeqs[$record['entityTypeId']] ?? 0, (int) $record['modSeq']);
			}
			foreach($gcModSeqs as $entityTypeId => $modSeq) {
				go()->getDbConnection()->update(
					'core_entity',
					['changesGcModSeq' => new Expression('GREATEST(changesGcModSeq, ' . $modSeq . ')')],
					['id' => $entityTypeId]
				)->execute();
			}

			$ids = array_map(fn($record) => (int) $record['id'], $chunk);
			go()->getDbConnection()->delete('core_change', (new Query)->where('id', 'IN', $ids))->execute();

			$count += count($ids);
			$lastId = end($ids);
		} while(count($chunk) == self::$changeChunkSize);

		go()->debug("Deleted " . $count . " changes");
	}

	private function links() {

		go()->debug("Cleaning up links");
		// $classFinder = new ClassFinder();
		// $entities = $classFinder->findByTrait(SearchableTrait::class);
		$types = EntityType::findAll();
		foreach($types as $type) {

			try {
				if($type->getName() == "Link" || $type->getName() == "Search" || !is_a($type->getClassName(), Entity::class, true)) {
					continue;
				}

				$cls = $type->getClassName();

				if(is_a($cls,  ActiveRecord::class, true)) {

					if(!$cls::model()->hasLinks()) {
						continue;
					}

					$tableName = $cls::model()->tableName();

				} else {

					if(!method_exists($cls, 'hasSearch')) {
						//without search there are no links
						continue;
					}

					$tableName = $cls::getMapping()->getPrimaryTable()->getName();
				}

				go()->debug("Cleaning links for ". $type->getName());

				$query = (new Query)->select('sub.id')->from($tableName);

				$stmt = go()->getDbConnection()->delete('core_search', (new Query)
					->where('entityTypeId', '=', $cls::entityType()->getId())
					->andWhere('entityId', 'NOT IN', $query)
				);
				$stmt->execute();

				go()->debug("Deleted ". $stmt->rowCount() . " cached search results for $cls");

				$stmt = go()->getDbConnection()->delete('core_link', (new Query)
					->where('fromEntityTypeId', '=', $cls::entityType()->getId())
					->andWhere('fromId', 'NOT IN', $query)
				);
				$stmt->execute();

				go()->debug("Deleted ". $stmt->rowCount() . " links from $cls");

				$stmt = go()->getDbConnection()->delete('core_link', (new Query)
					->where('toEntityTypeId', '=', $cls::entityType()->getId())
					->andWhere('toId', 'NOT IN', $query)
				);
				$stmt->execute();

				go()->debug("Deleted ". $stmt->rowCount() . " links to $cls");
			}catch(Exception $e) {
				ErrorHandler::logException($e, "Trying to clean up links for " . $type->getName());
			}

		}
	}
}

