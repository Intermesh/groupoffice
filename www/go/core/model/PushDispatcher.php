<?php

namespace go\core\model;

use go\core\App;
use go\core\db\Table;
use go\core\ErrorHandler;
use go\core\event\EventEmitterTrait;
use go\core\jmap\Entity;
use go\core\orm\EntityType;
use go\core\db\Query;
use go\core\orm\Property;

/**
 * Class PushDispatcher
 * This is used by the sse.php endpoint.
 * It dispatches server sent events to the client
 * It fires an 'interval' event every time it checks for updates
 * @package go\core\model
 */
class PushDispatcher
{
	use EventEmitterTrait;

	/**
	 * Event fired at every time the pushdispatcher checks the state for changes
	 */
	const EVENT_INTERVAL = 'interval';
	/**
	 * Life time of the SSE request in seconds
	 */
	const MAX_LIFE_TIME = 120;

	/**
	 * Interval in seconds between every check for changes to push
	 */
	private int $CHECK_INTERVAL;


	/**
	 * SSE uses apcu if available to check changes every second. When an entity is modified a state counter is
	 * incremented and SSE will check if the change was relevant for the user via DB queries. This keeps to amount of
	 * DB queries for SSE to a minimum
	 *
	 * @var bool
	 */
	private bool $apcuEnabled = false;

	/**
	 * @var string[]
	 */
	private array $entities = [];

	public function __construct(array $entities = [])
	{
		// the extension may be loaded but disabled (apc.enabled=0, CLI without apc.enable_cli)
		if(function_exists('apcu_enabled') && apcu_enabled()) {
			$this->apcuEnabled = true;
			// share the modseqs between all SSE connections
			EntityType::$sharedModSeqCache = true;
		}
		if (!empty(go()->getConfig()['sseCheckInterval']) && (int)go()->getConfig()['sseCheckInterval'] > 0) {
			$this->CHECK_INTERVAL = (int)go()->getConfig()['sseCheckInterval'];
		} else {
			$this->CHECK_INTERVAL = $this->apcuEnabled ? 1 : 20;
		}

		// spread the checks of all connections
		$this->recheckDelay = self::MIN_RECHECK_INTERVAL + mt_rand(0, 1000) / 1000;
		$this->pushSpread = max(0, (float) go()->getConfig()['ssePushSpread']);

		// disable default disconnect checks
		ignore_user_abort(true);


		// LogEntry, Search and user get lots of updates. We only update them when needed,
		// On large systems getting the user updates caused very high load becuase it constantly changes.
		// this lead to lots of User/changes calls per second while we almost never need the user entity to be up to date.
		// only your own user when checking your account settings.
		$this->entities = array_filter($entities, function($name) {
			return $name != "User" && $name != "Search" && $name != 'LogEntry' && EntityType::existsByName($name);
		});

	}

	/**
	 * Only use this method in the event listeners that are attached to this dispatcher
	 * @param string $type string type of SSE event
	 * @param mixed $data mixed a jsonSerializable object
	 */
	public function sendMessage(string $type, mixed $data): void
	{
		echo "event: $type\n";
		echo 'data: ' . json_encode($data). "\n\n";

		$this->flushOutput();
	}

	private function flushOutput(): void
	{
		while(ob_get_level() > 0) {
			ob_end_flush();
		}

		flush();
	}

	/**
	 * Sleeps for the given number of seconds while checking that the client is still connected.
	 *
	 * PHP only notices that the client is gone after a write fails, because ignore_user_abort() is on. A comment line
	 * is written every second so the worker of a closed or hidden tab is released within a few seconds instead of
	 * after the next check interval. Clients ignore SSE comment lines. Don't add a blank line after it, as that would
	 * dispatch an empty message to the client.
	 *
	 * @return bool False when the client disconnected
	 */
	private function sleepWhileConnected(int $seconds): bool
	{
		for($i = 0; $i < $seconds; $i++) {
			sleep(1);

			echo ":\n";
			$this->flushOutput();

			if(connection_aborted()) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Minimum time in seconds between two state checks of the same entity type per connection. A random jitter is added
	 * per connection. Bulk operations (imports, sync) increment the state counter many times per second. Without
	 * debouncing every connection would recompute its state on each increment.
	 */
	const MIN_RECHECK_INTERVAL = 2;

	/**
	 * Time of the last state check per entity name
	 *
	 * @var float[]
	 */
	private array $lastCheck = [];

	/**
	 * Debounce time for this connection including jitter
	 */
	private float $recheckDelay;

	/**
	 * Maximum random delay in seconds before a connection handles a change. All connections see a change in the same
	 * second. Without a delay they all push it at once, and every client then sends its JMAP /changes request at the
	 * same moment. On large installations that overloads the database.
	 */
	private float $pushSpread;

	/**
	 * Time per entity name at which a postponed change will be checked
	 *
	 * @var float[]
	 */
	private array $dueAt = [];

	private function shouldCheckDB(string $name): bool
	{
		if(!$this->apcuEnabled) {
			return true;
		}

		$current = $this->getStateCounter($name);

		if($current === $this->counters[$name]) {
			return false;
		}

		$now = microtime(true);

		// The first check of a connection sends the initial state, so it is never postponed.
		if(isset($this->lastCheck[$name])) {
			// A change is checked after a random delay, and not sooner than the debounce time after the previous check.
			// The counter is not stored while postponing, so changes that come in meanwhile are handled by the same check.
			if(!isset($this->dueAt[$name])) {
				$this->dueAt[$name] = max(
					$now + mt_rand(0, (int) ($this->pushSpread * 1000)) / 1000,
					$this->lastCheck[$name] + $this->recheckDelay
				);
			}

			if($now < $this->dueAt[$name]) {
				return false;
			}
		}

		unset($this->dueAt[$name]);
		$this->counters[$name] = $current;
		$this->lastCheck[$name] = $now;

		return true;
	}

	private function checkChanges(): array
	{
		$queriesBefore = EntityType::$modSeqQueries;
		$state = [];
		foreach ($this->entities as $name) {

			try {
				$entityType = EntityType::findByName($name);

				if (!isset($this->counters[$name])) {
					$this->counters[$name] = 0;
				}

				if ($this->shouldCheckDB($name)) {
//				go()->debug('PushDispatcher::checkChanges() on DB for '. $name);
					/** @var Entity $cls */
					$entityType->clearCache();
					$cls = $entityType->getClassName();
					$state[$name] = $cls::getState();
				}
			} catch (\Throwable $e) {
				ErrorHandler::logException($e);

				$this->entities = array_filter($this->entities, function($e) use ($name) {return $e != $name; });
			}
		}

		// With the shared modseq cache the DB is only used on a cache miss. Don't reconnect when it wasn't.
		$closeDb = EntityType::$modSeqQueries !== $queriesBefore;

		if($closeDb) {
			//disconnect and free up memory
			go()->getDbConnection()->disconnect();

			// We want to preserve the EntityType instances otherwise states won't be correctly checked
			go()->getCache()->freeMemory(['entity-types']);

			Table::destroyInstances();
			gc_collect_cycles();
		}

		return $state;
	}

	public static function getStateCounter(string $name) : int {
		$cnt = apcu_fetch(go()->getConfig()['db_name'] . '_state_sse_'. $name);
		if($cnt === false) {
			$cnt = (int) apcu_inc(go()->getConfig()['db_name'] . '_state_sse_'. $name);
		}

		// both only go up, so the sum changes on every change of either
		return $cnt + (self::readCliCounters()[$name] ?? 0);
	}

	/**
	 * Will cause all SSE connections to query the state from DB
	 *
	 * A change on the command line, like by a cron job, can't reach the APCu of the web server, so it raises a counter
	 * in a file too, see {@see cliCounterFile()}.
	 *
	 * @param string $name
	 * @return int The counter in APCu
	 */
	public static function incStateCounter(string $name) : int {
//		go()->debug("PushDispatcher::incStateCounter($name)");
		if(PHP_SAPI === 'cli') {
			self::incCliCounter($name);
		}
		if(function_exists("apcu_inc")) {
			return (int) apcu_inc(go()->getConfig()['db_name'] . '_state_sse_' . $name);
		}else {
			return 0;
		}
	}

	/**
	 * The file with the counters of the changes made on the command line, by entity name. It's in the data folder, which
	 * the web server and the cron jobs share.
	 */
	public static function cliCounterFile(): string
	{
		return go()->getDataFolder()->getPath() . '/sse-cli-counters.json';
	}

	/**
	 * Raise the counter of an entity in {@see cliCounterFile()}
	 */
	private static function incCliCounter(string $name): void
	{
		try {
			$path = self::cliCounterFile();
			$new = !file_exists($path);
			$fp = @fopen($path, 'c+');
			if($fp === false) {
				return;
			}
			if($new) {
				// cron jobs may run as another user than the web server
				@chmod($path, 0666);
			}
			try {
				flock($fp, LOCK_EX);
				$counters = json_decode((string) stream_get_contents($fp), true);
				if(!is_array($counters)) {
					$counters = [];
				}
				$counters[$name] = ($counters[$name] ?? 0) + 1;
				ftruncate($fp, 0);
				rewind($fp);
				fwrite($fp, json_encode($counters));
				fflush($fp);
			} finally {
				flock($fp, LOCK_UN);
				fclose($fp);
			}
			if(function_exists('apcu_delete')) {
				apcu_delete(self::cliCountersKey());
			}
		} catch(\Throwable $e) {
			// the change itself was saved: the clients see it at their next reconnect
			ErrorHandler::logException($e, "Raising the SSE counter of " . $name . " failed");
		}
	}

	private static function cliCountersKey(): string
	{
		return go()->getConfig()['db_name'] . '_state_sse_cli';
	}

	/**
	 * The counters of {@see cliCounterFile()}. All SSE connections share them in APCu for a second, so the file is read
	 * once a second at most.
	 *
	 * @return array<string, int>
	 */
	private static function readCliCounters(): array
	{
		$read = function() {
			$path = self::cliCounterFile();
			$json = is_file($path) ? @file_get_contents($path) : false;
			$counters = $json ? json_decode($json, true) : null;
			return is_array($counters) ? $counters : [];
		};
		if(function_exists('apcu_enabled') && apcu_enabled()) {
			return apcu_entry(self::cliCountersKey(), $read, 1);
		}
		return $read();
	}


	private array $counters = [];


	private function diff(array $old, array $new): array
	{
		$diff = [];

		foreach ($new as $key => $value) {
			if (!isset($old[$key]) || $old[$key] !== $value) {
				$diff[$key] = $value;
			}
		}

		return $diff;
	}

	public function start(int $ping = 5): void
	{
		// because there are always many sse requests simultaneously we must keep memory as low as possible.
		//go()->getCache()->disableMemory();

		$sleeping = 0;
		$changes = $this->checkChanges();
		// send states on start so client can compare immediately
		$this->sendMessage('state', $changes);
		for($i = 0; $i < self::MAX_LIFE_TIME; $i += $this->CHECK_INTERVAL) {

			if ($sleeping >= $ping) {
				$sleeping = 0;
				$this->sendMessage('ping', []);
			}

			// break the loop if the client aborted the connection (closed the page)
			if(connection_aborted()) {
				go()->debug("PushDispatcher::SSE connection aborted by client");
				break;
			}

			$new = $this->checkChanges();

			$diff = $this->diff($changes, $new);
			if(!empty($diff)) {
				$sleeping = 0;
				$this->sendMessage('state', $diff);
				$changes = array_merge($changes, $new);
			}

			self::fireEvent(self::EVENT_INTERVAL, $this);

//			go()->debug("SSE Memory usage: " . memory_get_usage());

			$sleeping += $this->CHECK_INTERVAL;

			if(!$this->sleepWhileConnected($this->CHECK_INTERVAL)) {
				go()->debug("PushDispatcher::SSE connection aborted by client");
				break;
			}
		}
	}
}