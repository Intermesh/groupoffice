<?php

namespace go\modules\community\email\sync;

use Exception;
use go\core\db\Criteria;
use go\core\db\Query;
use go\core\ErrorHandler;
use go\core\http\PostResponseProcessor;
use go\core\imap\Connection;
use go\core\imap\ConnectionLostException;
use go\core\imap\LoginRefusedException;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\ReadTimeoutException;
use go\core\imap\TimeLimitException;
use go\core\model\Alert;
use go\core\orm\exception\SaveException;
use go\core\util\DateTime;
use go\core\util\Lock;
use go\modules\community\email\install\CopyLegacyFavorites;
use go\modules\community\email\install\CopyLegacyPortletFolders;
use go\modules\community\email\model\EmailAccount;
use Throwable;

/**
 * Brings the index of an e-mail account in step with its IMAP server
 *
 * One sync reads the list of mailboxes with their status (LIST-STATUS when the server has it) and syncs only the
 * mailboxes whose status changed, see {@see MailboxSync}. It stops at a time limit and continues in the next run.
 * Only one process syncs an account at a time.
 *
 * The state is in email_account_sync. Only accounts with a row there are synced by the cron job: {@see enable()} adds
 * it. It only syncs those of users who use this module, see {@see SyncedAccounts}. When the sync fails, it tells a refused login from a temporary problem. A refused login stops the sync of the
 * account until its login settings change ({@see EmailAccount::loginFingerprint()}): many mail servers block an IP
 * address after a few failed logins, and all syncs come from the same GroupOffice server. A temporary problem is retried after 1, 2, 4 and up to
 * 60 minutes. The owner of the account gets one alert, at once for a refused login and after a day for temporary ones.
 */
final class AccountSync
{
	const STATUS_OK = 'ok';
	const STATUS_RETRYING = 'retrying';
	const STATUS_NEEDS_ATTENTION = 'needsAttention';

	/**
	 * The longest wait before a temporary failure is tried again
	 */
	const MAX_RETRY_MINUTES = 60;

	/**
	 * Temporary failures that last this long are reported to the owner
	 */
	const ALERT_AFTER_HOURS = 24;

	/**
	 * Without CONDSTORE a changed flag doesn't change the status of a mailbox. Its flags are compared this often.
	 */
	const FLAGS_CHECK_SECONDS = 900;

	/**
	 * The tag of the alert to the owner, see {@see \go\core\jmap\Entity::createAlert()}
	 */
	const ALERT_TAG = 'syncFailed';

	/**
	 * The sort order of mailboxes with a role. Others come after them, by name.
	 */
	const ROLE_SORT_ORDER = ['inbox' => 1, 'drafts' => 2, 'sent' => 3, 'archive' => 4, 'junk' => 5, 'trash' => 6];

	/**
	 * The roles the account sets, by its property, see {@see accountRoles()}
	 */
	private const ACCOUNT_ROLES = ['sent' => 'sent', 'drafts' => 'drafts', 'trash' => 'trash', 'spam' => 'junk'];

	/**
	 * How {@see run()} ended
	 */
	private const RESULT_COMPLETE = 'complete';
	private const RESULT_INCOMPLETE = 'incomplete';
	private const RESULT_FAILED = 'failed';
	private const RESULT_LOCKED = 'locked';

	private ?string $result = null;

	private ?Connection $connection = null;

	private EmailIndex $index;

	private readonly int $accountId;

	/**
	 * @param \Closure(): Connection|null $connect Returns a logged in connection. Defaults to the settings of the account.
	 * @param int $batchSize Messages per FETCH, see {@see MailboxSync}
	 */
	public function __construct(
		private readonly EmailAccount $account,
		private readonly ?\Closure $connect = null,
		private readonly int $batchSize = MailboxSync::BATCH_SIZE
	) {
		$this->accountId = (int) $account->id;
		$this->index = new EmailIndex($this->accountId, (int) $account->getAclId());
	}

	/**
	 * Seconds that a mailbox gets in the first pass of a run, see {@see syncMailboxes()}. It always gets at least one
	 * batch of messages.
	 */
	const MAILBOX_SLICE = 2.0;

	/**
	 * Seconds that a mailbox gets in the first pass, see {@see MAILBOX_SLICE}
	 */
	public float $mailboxSlice = self::MAILBOX_SLICE;

	/**
	 * The mailbox that a user opened: it's synced first, see {@see requestSync()}
	 */
	public ?int $priorityMailboxId = null;

	/**
	 * How long one run of {@see syncDue()} may take: a new one starts every minute
	 */
	const DUE_TIME_LIMIT = 55;

	/**
	 * How long an account may take before the others get their turn: the first sync of a large account takes hours
	 */
	const ACCOUNT_SLICE = 5.0;

	/**
	 * How often the cron job syncs a complete account while none of its users is online. Opening it syncs it at once.
	 */
	const IDLE_MINUTES = 15;

	/**
	 * The most processes that sync accounts at the same time, see {@see processCount()}
	 */
	const MAX_PROCESSES = 16;

	/**
	 * How many processes the cron job starts, for an installation with more accounts than one process can sync
	 *
	 * `$config['community']['email']['syncProcesses'] = 4;`
	 */
	public static function processCount(): int
	{
		return max(1, min(self::MAX_PROCESSES, (int) (go()->getConfig()['community']['email']['syncProcesses'] ?? 1)));
	}

	/**
	 * Sync the accounts that are due, the one that synced longest ago first, until the time is up
	 *
	 * Every account gets a slice of the time first ({@see ACCOUNT_SLICE}). What's left goes to the ones that aren't
	 * indexed completely. As many processes as {@see processCount()} do this at a time: they walk through the same list
	 * and skip what another one syncs or has synced.
	 *
	 * @return int The number of accounts that were synced
	 */
	public static function syncDue(float $timeLimit = self::DUE_TIME_LIMIT): int
	{
		$lock = self::lockProcess();
		if (!$lock) {
			go()->debug("The e-mail accounts are synced by other processes already");
			return 0;
		}

		$start = new DateTime();
		$deadline = microtime(true) + $timeLimit;
		self::enableAll();

		$count = 0;
		$incomplete = [];
		foreach (self::findDue() as $accountId) {
			$remaining = $deadline - microtime(true);
			if ($remaining < 1) {
				break;
			}
			$state = self::findState($accountId);
			if (isset($state['lastSyncAt']) && new DateTime($state['lastSyncAt'], new \DateTimeZone('UTC')) >= $start) {
				// by another process, since the list was read
				continue;
			}
			$sync = self::runDue($accountId, $state, min($remaining, self::ACCOUNT_SLICE));
			if ($sync) {
				$count++;
				if ($sync->isIncompleteRun()) {
					$incomplete[] = $accountId;
				}
			}
		}

		// one turn after the other, so a large account doesn't take all the time that's left
		while ($incomplete && ($remaining = $deadline - microtime(true)) >= 1) {
			$accountId = array_shift($incomplete);
			$sync = self::runDue($accountId, self::findState($accountId), min($remaining, self::ACCOUNT_SLICE));
			if ($sync?->isIncompleteRun()) {
				$incomplete[] = $accountId;
			}
		}

		$lock->unlock();
		return $count;
	}

	/**
	 * Take one of the places for the processes of {@see syncDue()}
	 *
	 * @return Lock|null Null when all are taken
	 */
	private static function lockProcess(): ?Lock
	{
		for ($i = 0; $i < self::processCount(); $i++) {
			$lock = new Lock('email-sync-due' . ($i ? '-' . $i : ''), false);
			if ($lock->lock()) {
				return $lock;
			}
		}
		return null;
	}

	/**
	 * Sync an account when it's still due
	 *
	 * @return self|null The sync that ran, null when it wasn't due or another process syncs the account
	 */
	private static function runDue(int $accountId, ?array $state, float $timeLimit): ?self
	{
		$account = EmailAccount::findById((string) $accountId);
		if (!$account || !self::isDue($state, $account)) {
			return null;
		}
		$sync = new self($account);
		$sync->run($timeLimit);
		return $sync->result === self::RESULT_LOCKED ? null : $sync;
	}

	/**
	 * The accounts that the cron job syncs now, the one that synced longest ago first
	 *
	 * Those of users who are online and those that aren't indexed completely are synced every time, the others every
	 * {@see IDLE_MINUTES}.
	 *
	 * @return int[]
	 */
	public static function findDue(): array
	{
		$now = new DateTime();
		$incomplete = (new Query())
			->selectSingleValue('b.emailAccountId')
			->from('email_mailbox', 'b')
			->where('b.noSelect', '=', 0)
			->andWhere((new Criteria())->where('b.fillUid', 'IS NOT', null)->orWhere('b.syncedAt', 'IS', null));

		return array_map('intval', (new Query())
			->selectSingleValue('s.emailAccountId')
			->from('email_account_sync', 's')
			->where('s.emailAccountId', 'IN', SyncedAccounts::ids())
			->andWhere((new Criteria())
				->where('s.nextAttemptAt', 'IS', null)
				->orWhere('s.nextAttemptAt', '<=', $now))
			->andWhere((new Criteria())
				->where('s.lastSyncAt', 'IS', null)
				->orWhere('s.lastSyncAt', '<=', (clone $now)->modify('-' . self::IDLE_MINUTES . ' minutes'))
				->orWhere('s.emailAccountId', 'IN', $incomplete)
				->orWhere('s.emailAccountId', 'IN', SyncedAccounts::ids(true)))
			// NULL, never synced, comes first
			->orderBy(['s.lastSyncAt' => 'ASC'])
			->all());
	}

	/**
	 * Let the cron job sync the account
	 */
	public static function enable(int $accountId): void
	{
		go()->getDbConnection()->insertIgnore('email_account_sync', ['emailAccountId' => $accountId])->execute();
	}

	/**
	 * Let the cron job sync every account of {@see SyncedAccounts} that can log in: with a password or an OAuth2 client
	 *
	 * Accounts without either are left out: they would only fail, and the new module doesn't support them.
	 *
	 * @param int|null $accountId Only this account, also when the cron job doesn't sync it
	 */
	public static function enableAll(?int $accountId = null): void
	{
		$canLogin = (new Criteria())->where('a.password', '!=', '');
		if (go()->getModule('community', 'oauth2client')) {
			$canLogin->orWhere('a.id', 'IN', (new Query())->select('accountId')->from('oauth2client_account'));
		}

		$accounts = (new Query())
			->select('a.id')
			->from('em_accounts', 'a')
			->join('email_account_sync', 's', 's.emailAccountId = a.id', 'LEFT')
			->where('s.emailAccountId', 'IS', null)
			->andWhere($canLogin);
		if (isset($accountId)) {
			$accounts->andWhere('a.id', '=', $accountId);
		} else {
			$accounts->andWhere('a.id', 'IN', SyncedAccounts::ids());
		}

		go()->getDbConnection()->insertIgnore('email_account_sync', $accounts, ['emailAccountId'])->execute();
	}

	/**
	 * Try a failing account again in the next run, eg. after its settings were changed
	 */
	public static function reset(int $accountId): void
	{
		go()->getDbConnection()->update('email_account_sync', [
			'status' => self::STATUS_OK,
			'failCount' => 0,
			'nextAttemptAt' => null,
			'fingerprint' => null,
		], ['emailAccountId' => $accountId])->execute();
	}

	/**
	 * The sync state of an account
	 *
	 * @return array|null The record of email_account_sync, null when the account isn't synced
	 */
	public static function findState(int $accountId): ?array
	{
		return (new Query())->select('*')->from('email_account_sync')->where('emailAccountId', '=', $accountId)->single() ?: null;
	}

	/**
	 * Whether the account may be synced now: it's enabled and not waiting for a retry
	 *
	 * An account that needs attention is only tried again when its login settings changed since the failure, see
	 * {@see EmailAccount::loginFingerprint()}.
	 */
	public static function isDue(?array $state, EmailAccount $account): bool
	{
		if (!isset($state)) {
			return false;
		}
		if ($state['status'] === self::STATUS_NEEDS_ATTENTION) {
			return $state['fingerprint'] !== $account->loginFingerprint();
		}
		return !isset($state['nextAttemptAt']) || new DateTime($state['nextAttemptAt'], new \DateTimeZone('UTC')) <= new DateTime();
	}

	/**
	 * Sync the account after the response is sent, eg. when a client opens a mailbox
	 *
	 * Nothing happens when it synced less than $minSeconds ago, when it isn't due ({@see isDue()}), or when the user
	 * doesn't use this module ({@see SyncedAccounts::mayRequest()}).
	 */
	public static function requestSync(EmailAccount $account, int $minSeconds = 30, float $timeLimit = 25, ?int $mailboxId = null): void
	{
		// a mailbox that isn't complete yet, like one that waited for a large inbox, doesn't wait for the next minute,
		// and a sync that runs already takes it next
		if (isset($mailboxId) && self::isIncomplete($mailboxId)) {
			$minSeconds = 0;
			go()->getDbConnection()->update('email_account_sync', ['wantedMailboxId' => $mailboxId], ['emailAccountId' => (int) $account->id])->execute();
		}
		if (self::isWanted($account, $minSeconds)) {
			PostResponseProcessor::get()->addTask(function () use ($account, $timeLimit, $mailboxId) {
				$sync = new self($account);
				$sync->priorityMailboxId = $mailboxId;
				return $sync->run($timeLimit);
			});
		}
	}

	/**
	 * Whether the messages of a mailbox weren't all indexed yet
	 */
	private static function isIncomplete(int $mailboxId): bool
	{
		$row = go()->getDbConnection()->select('fillUid, syncedAt')->from('email_mailbox')->where('id', '=', $mailboxId)
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		return $row && (isset($row['fillUid']) || !isset($row['syncedAt']));
	}

	/**
	 * Whether a sync of the account on request should run: it's due ({@see isDue()}) and didn't sync in the last
	 * $minSeconds, and the user uses this module ({@see SyncedAccounts::mayRequest()})
	 */
	public static function isWanted(EmailAccount $account, int $minSeconds): bool
	{
		if (!SyncedAccounts::mayRequest((int) $account->id)) {
			return false;
		}
		$state = self::findState((int) $account->id);
		if (!isset($state)) {
			// an account the old module or a login module created: enable it as the cron job would, so it syncs
			// without waiting for the cron job
			self::enableAll((int) $account->id);
			$state = self::findState((int) $account->id);
		}
		if (!self::isDue($state, $account)) {
			return false;
		}
		return !isset($state['lastSyncAt']) || strtotime($state['lastSyncAt'] . ' UTC') <= time() - $minSeconds;
	}

	/**
	 * Sync the account
	 *
	 * @param float $timeLimit Seconds. The sync stops after the batch of messages that passes it.
	 * @return bool True when the index is complete, false when the time was up, it failed, or another process syncs
	 *   the account
	 */
	public function run(float $timeLimit = 50): bool
	{
		$lock = new Lock('email-sync-' . $this->accountId, false);
		if (!$lock->lock()) {
			$this->result = self::RESULT_LOCKED;
			return false;
		}

		$deadline = microtime(true) + $timeLimit;
		self::enable($this->accountId);
		$state = self::findState($this->accountId);

		try {
			$this->connection = isset($this->connect) ? ($this->connect)() : $this->account->getImapConnectionSettings()->connect();
			// QRESYNC reports expunged messages too, CONDSTORE only changed ones
			$this->connection->enable('QRESYNC', 'CONDSTORE');
			$this->storeFullTextSearch($state);

			$complete = $this->syncMailboxes($deadline, !isset($state['lastSyncAt']));
			$this->index->flush();
			$this->succeeded($state);
			$this->result = $complete ? self::RESULT_COMPLETE : self::RESULT_INCOMPLETE;
			return $complete;
		} catch (Throwable $e) {
			$this->result = self::RESULT_FAILED;
			$this->failed($state, $e);
			return false;
		} finally {
			$this->connection?->close();
			$this->connection = null;
			$lock->unlock();
		}
	}

	/**
	 * Whether {@see run()} stopped because its time was up, so there's more to index
	 */
	private function isIncompleteRun(): bool
	{
		return $this->result === self::RESULT_INCOMPLETE;
	}

	/**
	 * Capabilities of servers that search the bodies of messages with a full-text index:
	 * - XFTS: the GroupOffice mail server, the capability that the old e-mail module checks
	 * - SEARCH=FUZZY (RFC 6203): advertised by servers with a full-text index, like Dovecot with its fts plugin
	 * - X-GM-EXT-1: Gmail, which always searches an index
	 */
	const FULL_TEXT_CAPABILITIES = ['XFTS', 'SEARCH=FUZZY', 'X-GM-EXT-1'];

	/**
	 * Whether the IMAP server searches the bodies with a full-text index. Without one a search in all mailboxes can take
	 * long, as the server reads every message.
	 *
	 * The config can say so for a server that doesn't advertise it, as in the old e-mail module:
	 * `$config['community']['email']['forceFTS']['imap.example.com'] = true;`
	 */
	public static function hasFullTextSearch(Connection $connection, ?string $host): bool
	{
		if ($host !== null && !empty(go()->getConfig()['community']['email']['forceFTS'][$host])) {
			return true;
		}
		foreach (self::FULL_TEXT_CAPABILITIES as $capability) {
			if ($connection->hasCapability($capability)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Store whether the server has a full-text index, for the client, see {@see EmailAccount::getFullTextSearch()}
	 */
	private function storeFullTextSearch(?array $state): void
	{
		$fullTextSearch = self::hasFullTextSearch($this->connection, $this->account->getHost());
		if (!isset($state['fullTextSearch']) || (bool) $state['fullTextSearch'] !== $fullTextSearch) {
			go()->getDbConnection()->update('email_account_sync', ['fullTextSearch' => $fullTextSearch],
				['emailAccountId' => $this->accountId])->execute();
		}
	}

	/**
	 * Sync the list of mailboxes, then the messages of the ones that changed
	 *
	 * @throws Exception
	 */
	private function syncMailboxes(float $deadline, bool $firstSync): bool
	{
		$condStore = $this->connection->isEnabled('CONDSTORE');
		$items = ['messages', 'unseen', 'uidnext', 'uidvalidity'];
		if ($condStore) {
			$items[] = 'highestmodseq';
		}
		if ($this->connection->hasCapability('OBJECTID')) {
			$items[] = 'mailboxid';
		}
		$list = ImapMailbox::listAll($this->connection, $items);
		// parents before their children
		usort($list, fn(ImapMailbox $a, ImapMailbox $b) => strcmp((string) $a->getName(), (string) $b->getName()));

		if ($firstSync) {
			$this->adoptServerRoles($list);
		}

		$rows = $this->updateMailboxes($list);
		$this->updateRights($rows);
		$this->index->flush();

		$rows = array_filter($rows, fn(array $r) => !$r['row']['noSelect'] && $this->needsSync($r['row'], $r['imap'], $condStore));
		$this->priorityMailboxId = $this->takeWantedMailbox() ?? $this->priorityMailboxId;
		uasort($rows, fn(array $a, array $b) => $this->compareMailboxes($a['row'], $b['row']));

		// First every mailbox gets its new messages and a slice of the ones that weren't indexed yet, so a large mailbox
		// doesn't keep the others waiting. Then the time that's left goes to the mailboxes that aren't complete.
		$queue = array_keys($rows);
		$incomplete = [];
		$synced = 0;
		while ($queue) {
			// at least one mailbox per run, so every run makes progress
			if ($synced++ > 0 && microtime(true) > $deadline) {
				return false;
			}
			$key = $this->nextMailbox($queue, $incomplete, $rows);
			// the row as an earlier sync in this run left it
			$row = $this->findMailboxRow((int) $rows[$key]['row']['id']);
			if (!$row) {
				continue;
			}
			$slice = (int) $row['id'] === $this->priorityMailboxId ? $deadline : min($deadline, microtime(true) + $this->mailboxSlice);
			if (!$this->syncMailbox($row, $rows[$key]['imap'], $slice)) {
				$incomplete[] = $key;
			}
		}
		$queue = $incomplete;
		$incomplete = [];
		while ($queue) {
			if (microtime(true) > $deadline) {
				return false;
			}
			$key = $this->nextMailbox($queue, $incomplete, $rows);
			$row = $this->findMailboxRow((int) $rows[$key]['row']['id']);
			if ($row && !$this->syncMailbox($row, $rows[$key]['imap'], $deadline)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * The next mailbox to sync: the one that a user opened while this sync ran, else the first of the queue
	 *
	 * @param array<int|string> $queue The keys of $rows still to sync, the one returned is removed
	 * @param array<int|string> $incomplete Those synced in part, the one a user opened is removed from it
	 * @param array<int|string, array{row: array, imap: ImapMailbox}> $rows
	 * @return int|string
	 */
	private function nextMailbox(array &$queue, array &$incomplete, array $rows): int|string
	{
		$wanted = $this->takeWantedMailbox();
		if (isset($wanted)) {
			foreach ($rows as $key => $r) {
				if ((int) $r['row']['id'] === $wanted) {
					// it gets the time that's left
					$this->priorityMailboxId = $wanted;
					$queue = array_values(array_diff($queue, [$key]));
					$incomplete = array_values(array_diff($incomplete, [$key]));
					return $key;
				}
			}
		}
		return array_shift($queue);
	}

	/**
	 * The mailbox that a user opened, see {@see requestSync()}, which is cleared so it's taken once
	 */
	private function takeWantedMailbox(): ?int
	{
		$db = go()->getDbConnection();
		$id = $db->selectSingleValue('wantedMailboxId')->from('email_account_sync')->where('emailAccountId', '=', $this->accountId)->single();
		if (!$id) {
			return null;
		}
		$db->update('email_account_sync', ['wantedMailboxId' => null], ['emailAccountId' => $this->accountId, 'wantedMailboxId' => $id])->execute();
		return (int) $id;
	}

	/**
	 * The order in which mailboxes are synced: the one a user opened, the inbox, then the one that synced longest ago,
	 * so that a run that runs out of time continues with the others next time
	 */
	private function compareMailboxes(array $a, array $b): int
	{
		$rank = fn(array $row) => (int) $row['id'] === $this->priorityMailboxId ? 0 : ($row['role'] === 'inbox' ? 1 : 2);
		return $rank($a) <=> $rank($b)
			?: strcmp((string) $a['syncedAt'], (string) $b['syncedAt'])
			?: strcmp((string) $a['imapName'], (string) $b['imapName']);
	}

	/**
	 * @return bool Whether all messages of the mailbox are indexed
	 * @throws ConnectionLostException
	 */
	private function syncMailbox(array $row, ImapMailbox $imap, float $deadline): bool
	{
		try {
			$sync = new MailboxSync($this->connection, $this->index, $row, $deadline, $this->batchSize);
			$complete = $sync->run();
			$this->updateStatus($sync->getRow(), $imap);
		} catch (ConnectionLostException $e) {
			throw $e;
		} catch (Exception $e) {
			// eg. a mailbox that was deleted by another client in the meantime. The others can still be synced.
			ErrorHandler::logException($e, "Sync of mailbox " . $row['imapName'] . " of e-mail account " . $this->accountId . " failed");
			$complete = false;
		}
		$this->index->flush();
		return $complete;
	}

	private function findMailboxRow(int $id): ?array
	{
		$row = go()->getDbConnection()->select('*')->from('email_mailbox')->where('id', '=', $id)
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		return $row ?: null;
	}

	/**
	 * How often the rights of the user on the mailboxes are read again, in seconds. A new mailbox gets its rights
	 * right away.
	 */
	const RIGHTS_INTERVAL = 3600;

	/**
	 * Store the rights of the IMAP user on the mailboxes (MYRIGHTS, RFC 4314), which {@see Mailbox::getMyRights()}
	 * combines with the permissions in GroupOffice
	 *
	 * Without the capability ACL they stay null: the user may do everything. They're read for a mailbox without rights,
	 * like a new one, and for all of them every {@see RIGHTS_INTERVAL} seconds: one command per mailbox.
	 *
	 * @param array<int, array{row: array, imap: ImapMailbox}> $rows Of {@see updateMailboxes()}
	 * @throws Exception
	 */
	private function updateRights(array $rows): void
	{
		if (!$this->connection->hasCapability('ACL')) {
			return;
		}
		$db = go()->getDbConnection();
		$checkedAt = $db->selectSingleValue('rightsCheckedAt')->from('email_account_sync')
			->where('emailAccountId', '=', $this->accountId)->single();
		$due = !$checkedAt || strtotime($checkedAt . ' UTC') < time() - self::RIGHTS_INTERVAL;

		foreach ($rows as $id => ['row' => $row, 'imap' => $imap]) {
			$current = $row['imapRights'] ?? null;
			if (!$due && $current !== null) {
				continue;
			}
			$rights = $imap->getMyRights();
			// false when the command failed: read it again in the next sync
			$rights = $rights === false ? null : substr($rights, 0, 30);
			if ($rights !== $current) {
				$db->update('email_mailbox', ['imapRights' => $rights], ['id' => $id])->execute();
				$this->index->mailboxChanged($id);
			}
		}
		if ($due) {
			// stored in UTC, like the other times
			$db->update('email_account_sync', ['rightsCheckedAt' => new DateTime()], ['emailAccountId' => $this->accountId])->execute();
		}
	}

	/**
	 * Whether the messages of a mailbox have to be synced, by its status
	 */
	private function needsSync(array $row, ImapMailbox $imap, bool $condStore): bool
	{
		if (isset($row['fillUid']) || !isset($row['uidValidity']) || !isset($row['syncedAt'])) {
			return true;
		}
		// eg. a mailbox that was deleted and created again
		if ($imap->getUidValidity() !== (int) $row['uidValidity']) {
			return true;
		}
		if ($condStore && isset($row['highestModSeq'])) {
			return $imap->getHighestModSeq() !== (int) $row['highestModSeq'];
		}
		return $imap->getMessagesCount() !== (int) $row['totalEmails']
			|| (int) $imap->getUnseenCount() !== (int) $row['unreadEmails']
			|| $imap->getUidnext() !== (isset($row['uidNext']) ? (int) $row['uidNext'] : null)
			|| strtotime($row['syncedAt'] . ' UTC') < time() - self::FLAGS_CHECK_SECONDS;
	}

	/**
	 * Save the status the mailbox had before its messages were synced, to compare with the next time
	 *
	 * The counts are those of the server: the index may not be complete yet.
	 */
	private function updateStatus(array $row, ImapMailbox $imap): void
	{
		$values = [
			'totalEmails' => $imap->getMessagesCount(),
			'unreadEmails' => (int) $imap->getUnseenCount(),
			'uidNext' => $imap->getUidnext(),
			'syncedAt' => new DateTime(),
		];
		if ((int) $row['totalEmails'] !== $values['totalEmails'] || (int) $row['unreadEmails'] !== $values['unreadEmails']) {
			$this->index->mailboxChanged((int) $row['id']);
		}
		go()->getDbConnection()->update('email_mailbox', $values, ['id' => (int) $row['id']])->execute();
	}

	/**
	 * Insert, update and delete the records of the mailboxes
	 *
	 * A mailbox is found by its MAILBOXID when the server has OBJECTID, so a renamed mailbox keeps its messages.
	 *
	 * @param ImapMailbox[] $list Parents first
	 * @return array<int, array{row: array, imap: ImapMailbox}> By mailbox ID
	 * @throws Exception
	 */
	private function updateMailboxes(array $list): array
	{
		$db = go()->getDbConnection();
		$existing = (new Query())->select('*')->from('email_mailbox')->where('emailAccountId', '=', $this->accountId)
			->fetchMode(\PDO::FETCH_ASSOC)->all();
		$byName = array_column($existing, null, 'imapName');
		$byServerId = array_column(array_filter($existing, fn(array $row) => isset($row['serverId'])), null, 'serverId');

		$accountRoles = $this->accountRoles();
		$usedRoles = [];
		$idByName = [];
		$result = [];
		$copyFavorites = null;
		$copyPortletFolders = null;

		foreach ($list as $imap) {
			$name = (string) $imap->getName();
			$serverId = $imap->getId();
			$row = (isset($serverId) ? $byServerId[$serverId] ?? null : null) ?? $byName[$name] ?? null;

			$delimiter = $imap->getDelimiter();
			$parentName = null;
			$displayName = $name;
			if (isset($delimiter) && $delimiter !== '' && ($pos = strrpos($name, $delimiter)) !== false) {
				$parentName = substr($name, 0, $pos);
				$displayName = substr($name, $pos + strlen($delimiter));
			}

			// the account sets the roles of sent, drafts, trash and junk, the server the others
			$role = $accountRoles[$name] ?? $imap->getRole();
			if (isset($role) && (isset($usedRoles[$role]) || (!isset($accountRoles[$name]) && in_array($role, self::ACCOUNT_ROLES)))) {
				$role = null;
			}
			if (isset($role)) {
				$usedRoles[$role] = true;
			}

			$values = [
				'parentId' => isset($parentName) ? $idByName[$parentName] ?? null : null,
				'name' => mb_substr($displayName, 0, 255),
				'imapName' => $name,
				'delimiter' => $delimiter,
				'serverId' => $serverId,
				'role' => $role,
				'sortOrder' => self::ROLE_SORT_ORDER[$role] ?? 10,
				'isSubscribed' => (int) $imap->getSubscribed(),
				'noSelect' => (int) $imap->getNoSelect(),
			];

			if (!isset($row)) {
				$db->insert('email_mailbox', $values + ['emailAccountId' => $this->accountId])->execute();
				$id = (int) $db->getPDO()->lastInsertId();
				$this->index->mailboxChanged($id);
				// the favourites of the old e-mail module, once, as a mailbox is added once
				$copyFavorites ??= CopyLegacyFavorites::isAvailable();
				if ($copyFavorites) {
					CopyLegacyFavorites::run($id);
				}
				// and the folders of its start page portlet, after the favourites, which would skip a record of the user
				$copyPortletFolders ??= CopyLegacyPortletFolders::isAvailable();
				if ($copyPortletFolders) {
					CopyLegacyPortletFolders::run($id);
				}
				$row = $values + ['id' => $id, 'emailAccountId' => $this->accountId, 'uidValidity' => null, 'uidNext' => null,
						'highestModSeq' => null, 'fillUid' => null, 'syncedAt' => null, 'totalEmails' => 0, 'unreadEmails' => 0];
			} else {
				$id = (int) $row['id'];
				$changed = array_filter($values, fn($value, $key) => (string) $value !== (string) $row[$key], ARRAY_FILTER_USE_BOTH);
				if ($changed) {
					$db->update('email_mailbox', $changed, ['id' => $id])->execute();
					$this->index->mailboxChanged($id);
					$row = array_merge($row, $values);
				}
			}

			$idByName[$name] = $id;
			$result[$id] = ['row' => $row, 'imap' => $imap];
		}

		foreach ($existing as $row) {
			if (!isset($result[(int) $row['id']])) {
				// deleted on the server, or by another client
				$this->index->clearMailbox((int) $row['id']);
				$db->delete('email_mailbox', ['id' => (int) $row['id']])->execute();
				$this->index->mailboxChanged((int) $row['id'], true);
			}
		}

		return $result;
	}

	/**
	 * The roles of the mailboxes the account sets
	 *
	 * @return array<string, string> Role by IMAP name, eg. ["Sent" => "sent", "Spam" => "junk"]
	 */
	private function accountRoles(): array
	{
		$roles = ['INBOX' => 'inbox'];
		foreach ($this->findAccountMailboxes() as $column => $name) {
			if ($name !== '') {
				$roles[$name] ??= self::ACCOUNT_ROLES[$column];
			}
		}
		return $roles;
	}

	/**
	 * @return array<string, string> eg. ["sent" => "Sent", "drafts" => "Drafts", "trash" => "Trash", "spam" => "Spam"]
	 */
	private function findAccountMailboxes(): array
	{
		$row = (new Query())->select('sent, drafts, trash, spam')->from('em_accounts')->where('id', '=', $this->accountId)
			->fetchMode(\PDO::FETCH_ASSOC)->single();
		return array_map(fn($name) => (string) $name, $row ?: []);
	}

	/**
	 * Copy the roles the server gives (SPECIAL-USE) into the account, at the first sync
	 *
	 * Only for the mailboxes the account names that don't exist on the server, like the default "Sent" on a server that
	 * calls it "Sent Items". The account is the source of these roles after this: the user can change them.
	 *
	 * @param ImapMailbox[] $list
	 */
	private function adoptServerRoles(array $list): void
	{
		$names = [];
		$serverRoles = [];
		foreach ($list as $imap) {
			$names[(string) $imap->getName()] = true;
			$role = $imap->getRole();
			if (isset($role) && !isset($serverRoles[$role])) {
				$serverRoles[$role] = (string) $imap->getName();
			}
		}

		$values = [];
		foreach ($this->findAccountMailboxes() as $column => $name) {
			$role = self::ACCOUNT_ROLES[$column];
			if (!isset($names[$name]) && isset($serverRoles[$role])) {
				$values[$column] = $serverRoles[$role];
			}
		}

		if ($values) {
			go()->getDbConnection()->update('em_accounts', $values, ['id' => $this->accountId])->execute();
			EmailAccount::entityType()->changes([[$this->accountId, (int) $this->account->getAclId(), false]]);
		}
	}

	/**
	 * Save a successful sync and remove the alert of an earlier failure
	 *
	 * @throws Exception
	 */
	private function succeeded(array $state): void
	{
		go()->getDbConnection()->update('email_account_sync', [
			'status' => self::STATUS_OK,
			'lastError' => null,
			'failCount' => 0,
			'nextAttemptAt' => null,
			'failingSince' => null,
			'alertSent' => false,
			'fingerprint' => null,
			'lastSyncAt' => new DateTime(),
		], ['emailAccountId' => $this->accountId])->execute();

		if (!empty($state['alertSent']) && ($userId = $this->account->getUserId())) {
			$this->account->deleteAlert(self::ALERT_TAG, $userId);
		}
	}

	/**
	 * Save a failed sync: stop for a refused login, otherwise try again later
	 */
	private function failed(array $state, Throwable $e): void
	{
		$permanent = $this->isPermanent($e);
		if (!self::isAccountError($e)) {
			// not a problem of the account or its server, eg. a bug or the database
			ErrorHandler::logException($e, "Sync of e-mail account " . $this->accountId . " failed");
		}

		$now = new DateTime();
		$failCount = (int) $state['failCount'] + 1;
		$failingSince = isset($state['failingSince']) ? new DateTime($state['failingSince'], new \DateTimeZone('UTC')) : $now;
		$alert = empty($state['alertSent'])
			&& ($permanent || $failingSince <= (clone $now)->modify('-' . self::ALERT_AFTER_HOURS . ' hours'));

		$error = self::describeError($e);
		go()->getDbConnection()->update('email_account_sync', [
			'status' => $permanent ? self::STATUS_NEEDS_ATTENTION : self::STATUS_RETRYING,
			'lastError' => mb_substr($error, 0, 1000),
			'failCount' => $failCount,
			'nextAttemptAt' => $permanent ? null : (clone $now)->modify('+' . self::retryMinutes($failCount) . ' minutes'),
			'failingSince' => $failingSince,
			'alertSent' => $alert || !empty($state['alertSent']),
			// read again: connecting may have refreshed the OAuth2 token, which would look like new settings
			'fingerprint' => (EmailAccount::find()->where('id', '=', $this->accountId)->single() ?? $this->account)->loginFingerprint(),
		], ['emailAccountId' => $this->accountId])->execute();

		if ($alert) {
			try {
				$this->sendAlert($error);
			} catch (Throwable $alertError) {
				ErrorHandler::logException($alertError, "Alert for the failing sync of e-mail account " . $this->accountId);
			}
		}
	}

	/**
	 * Whether the error is about the account or its server, like a refused login or a lost connection
	 */
	private static function isAccountError(Throwable $e): bool
	{
		return $e instanceof LoginRefusedException
			|| $e instanceof ConnectionLostException
			|| $e instanceof ReadTimeoutException
			|| $e instanceof TimeLimitException
			|| str_starts_with($e->getMessage(), 'Could not connect to IMAP server')
			|| str_starts_with($e->getMessage(), 'Failed to enable TLS');
	}

	/**
	 * The error for the owner of the account. Other errors, like those of the database, aren't shown: they're logged.
	 */
	private static function describeError(Throwable $e): string
	{
		return self::isAccountError($e)
			? $e->getMessage()
			: go()->t("The sync failed because of an error in GroupOffice. The administrator can find it in the error log.", "community", "email");
	}

	/**
	 * Minutes until the next attempt after a number of failures: 1, 2, 4, 8, 16, 32, 60, 60...
	 */
	public static function retryMinutes(int $failCount): int
	{
		return (int) min(2 ** min(max($failCount - 1, 0), 6), self::MAX_RETRY_MINUTES);
	}

	/**
	 * Whether trying again with the same settings is useless: the login was refused, or the certificate is invalid
	 */
	private function isPermanent(Throwable $e): bool
	{
		if ($e instanceof LoginRefusedException) {
			return !$e->isTemporary();
		}
		// connecting failed, eg. "certificate verify failed"
		return !isset($this->connection) && stripos($e->getMessage(), 'certificate') !== false;
	}

	/**
	 * Tell the owner of the account that the sync fails
	 *
	 * @throws SaveException
	 */
	private function sendAlert(string $error): void
	{
		$userId = $this->account->getUserId();
		if (!$userId || !Alert::$enabled) {
			return;
		}
		$alert = $this->account->createAlert(new DateTime(), self::ALERT_TAG, $userId)
			->setData([
				'type' => self::ALERT_TAG,
				'error' => mb_substr($error, 0, 500),
			]);
		if (!$alert->save()) {
			throw new SaveException($alert);
		}
	}
}
