<?php

use go\core\db\Query;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\Mailbox;

/**
 * The changes of a folder of {@see EmailStore}, to and from the phone, from the JMAP change log
 *
 * Z-Push's diff backend keeps every message of a folder in the state and compares it with a full list of the folder
 * at each sync. Here the state holds the modSeq of the change log up to which the phone is up to date, and the
 * messages on the phone with the bits of their keywords ({@see EmailStore::KEYWORD_BITS}). A sync only looks at the
 * messages of the account that changed since that modSeq, and at messages that are older than the period that the phone
 * syncs. The messages in the state tell what the phone has, so it only gets deletes for its own messages, and a change
 * of only the read flag is sent as a flag change instead of the whole message.
 *
 * The whole folder is listed when there is no modSeq yet, when the phone syncs another period, when the change log
 * doesn't go back to the modSeq anymore, or when more than {@see MAX_CHANGES} messages changed.
 *
 * Moves from the phone are passed to the next sync of both folders in their move states, so the phone doesn't get the
 * message again in the folder it moved it to.
 */
class EmailChanges implements IExportChanges, IImportChanges
{
	/**
	 * Above this many changed messages the folder is listed: that's cheaper than finding each of them
	 */
	const MAX_CHANGES = 5000;

	private EmailStore $store;

	private string $folderId;

	/**
	 * @var array{v: int, modSeq: ?int, filter: mixed, items: array<int, int>}
	 */
	private array $state;

	private int $flags = 0;

	private $contentParameters;

	private mixed $filter = false;

	private int $cutoff = 0;

	private $importer = null;

	/**
	 * @var array<int, array{type: string, id: int, bits?: int, flags?: mixed}>
	 */
	private array $changes = [];

	private int $step = 0;

	private bool $initialized = false;

	/**
	 * The modSeq of the change log that the changes go up to
	 */
	private int $targetModSeq = 0;

	/**
	 * @var array{added: int[], removed: int[]}|false The move state of the folder
	 */
	private array|false $moveState = false;

	/**
	 * @var array{added: int[], removed: int[]}|false The move state of the target folder of a move
	 */
	private array|false $targetMoveState = false;

	public function __construct(EmailStore $store, string $folderId)
	{
		$this->store = $store;
		$this->folderId = $folderId;
		$this->state = self::emptyState();
	}

	private static function emptyState(): array
	{
		return ['v' => 1, 'modSeq' => null, 'filter' => false, 'items' => []];
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * IChanges
	 *----------------------------------------------------------------------------------------------------------------*/

	public function Config($state, $flags = 0)
	{
		// a state without "v" is from before, or from another backend: start again
		$this->state = is_array($state) && ($state['v'] ?? null) === 1 ? $state : self::emptyState();
		$this->flags = (int) $flags;
		return true;
	}

	public function ConfigContentParameters($contentparameters)
	{
		$this->contentParameters = $contentparameters;
		$this->filter = $contentparameters->GetFilterType();
		$this->cutoff = $this->filter ? (int) Utils::GetCutOffDate($this->filter) : 0;
		return true;
	}

	public function GetState()
	{
		// up to date only when all changes were exported: with a window size the phone gets them in several syncs
		if ($this->initialized && $this->step >= count($this->changes)) {
			$this->state['modSeq'] = $this->targetModSeq;
			$this->state['filter'] = $this->filter;
		}
		return $this->state;
	}

	public function SetMoveStates($srcState, $dstState = null)
	{
		$this->moveState = is_array($srcState) ? $srcState : false;
		$this->targetMoveState = is_array($dstState) ? $dstState : false;
		return true;
	}

	public function GetMoveStates()
	{
		return [$this->moveState, $this->targetMoveState];
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * IExportChanges
	 *----------------------------------------------------------------------------------------------------------------*/

	public function InitializeExporter(&$importer)
	{
		$this->importer = $importer;
		$this->step = 0;
		$mailbox = $this->store->mailbox($this->folderId);
		if (!$mailbox) {
			throw new StatusException("EmailChanges: folder " . $this->folderId . " not found", SYNC_STATUS_FOLDERHIERARCHYCHANGED, null, LOGLEVEL_INFO);
		}
		$account = $this->store->account();
		$this->applyMoveState((int) $mailbox->id);
		$this->changes = $this->findChanges($account, $mailbox);
		$this->initialized = true;
		ZLog::Write(LOGLEVEL_INFO, sprintf("EmailChanges->InitializeExporter(): %d changes for folder %s", count($this->changes), $this->folderId));
		return true;
	}

	/**
	 * Take the moves of the phone into the state, see {@see ImportMessageMove()}
	 */
	private function applyMoveState(int $mailboxId): void
	{
		if (!$this->moveState) {
			return;
		}
		foreach ($this->moveState['removed'] ?? [] as $id) {
			unset($this->state['items'][$id]);
		}
		$added = $this->store->listMessages($mailboxId, 0, array_values($this->moveState['added'] ?? []));
		foreach ($added as $id => $bits) {
			$this->state['items'][$id] = $bits;
		}
		$this->moveState = false;
	}

	/**
	 * @return array<int, array{type: string, id: int, bits?: int, flags?: mixed}>
	 */
	private function findChanges(EmailAccount $account, Mailbox $mailbox): array
	{
		// first, so nothing that changes while listing is missed: that's found again next time
		$this->targetModSeq = Email::entityType()->getHighestModSeq();
		$items = $this->state['items'];

		$changedIds = null;
		if (isset($this->state['modSeq']) && $this->state['filter'] === $this->filter && $this->canServe($this->state['modSeq'])) {
			$changedIds = self::changedIds($account, $this->state['modSeq'], $this->targetModSeq);
			if (count($changedIds) > self::MAX_CHANGES) {
				$changedIds = null;
			}
		}

		if ($changedIds === null) {
			$current = $this->store->listMessages((int) $mailbox->id, $this->cutoff);
			$candidates = array_keys($items);
		} else {
			$current = $this->store->listMessages((int) $mailbox->id, $this->cutoff, $changedIds);
			$candidates = array_intersect($changedIds, array_keys($items));
			// messages that are older than the period now
			if ($this->cutoff && $items) {
				$candidates = array_merge($candidates, $this->olderThan(array_keys($items), $this->cutoff));
			}
		}

		$changes = [];
		foreach (array_unique($candidates) as $id) {
			if (!isset($current[$id])) {
				$changes[] = ['type' => 'delete', 'id' => $id];
			}
		}
		foreach ($current as $id => $bits) {
			if (!isset($items[$id])) {
				$changes[] = ['type' => 'change', 'id' => $id, 'bits' => $bits, 'flags' => SYNC_NEWMESSAGE];
			} else if ($items[$id] !== $bits) {
				$changes[] = ($items[$id] ^ $bits) === EmailStore::SEEN
					? ['type' => 'flags', 'id' => $id, 'bits' => $bits, 'flags' => $bits & EmailStore::SEEN ? 1 : 0]
					: ['type' => 'change', 'id' => $id, 'bits' => $bits];
			}
		}
		return $changes;
	}

	/**
	 * Whether the change log still has the changes since the modSeq, like {@see \go\core\jmap\Entity::getChanges()}
	 */
	private function canServe(int $modSeq): bool
	{
		$modSeqs = (new Query())
			->select('highestModSeq, changesGcModSeq')
			->from('core_entity')
			->where('id', '=', Email::entityType()->getId())
			->fetchMode(PDO::FETCH_ASSOC)
			->single();
		return $modSeqs && $modSeq <= (int) $modSeqs['highestModSeq'] && $modSeq >= (int) $modSeqs['changesGcModSeq'];
	}

	/**
	 * The messages of the account that changed after $from up to $to
	 *
	 * @return int[]
	 */
	public static function changedIds(EmailAccount $account, int $from, int $to): array
	{
		if ($to <= $from) {
			return [];
		}
		return array_map('intval', (new Query())
			->selectSingleValue('entityId')
			->distinct()
			->from('core_change')
			->where(['entityTypeId' => Email::entityType()->getId(), 'aclId' => $account->getAclId()])
			->andWhere('modSeq', '>', $from)
			->andWhere('modSeq', '<=', $to)
			->limit(self::MAX_CHANGES + 1)
			->all());
	}

	/**
	 * The highest modSeqs of the changes of the messages and of the mailboxes of the account, for the push connection
	 *
	 * @return array{0: int, 1: int}
	 */
	public static function accountModSeqs(EmailAccount $account): array
	{
		$modSeqs = [];
		foreach ([Email::entityType(), Mailbox::entityType()] as $type) {
			$modSeqs[] = (int) (new Query())
				->selectSingleValue('MAX(modSeq)')
				->from('core_change')
				->where(['entityTypeId' => $type->getId(), 'aclId' => $account->getAclId()])
				->single();
		}
		return $modSeqs;
	}

	/**
	 * Whether a message in the mailbox changed between two results of {@see accountModSeqs()}, or the mailbox itself,
	 * as when a message was moved out of it or deleted: that changes its counts
	 *
	 * @param array{0: int, 1: int} $from
	 * @param array{0: int, 1: int} $to
	 */
	public static function mailboxChanged(EmailAccount $account, int $mailboxId, array $from, array $to): bool
	{
		$ids = self::changedIds($account, $from[0], $to[0]);
		if (count($ids) > self::MAX_CHANGES) {
			return true;
		}
		foreach (array_chunk($ids, 1000) as $chunk) {
			$inMailbox = (new Query())
				->selectSingleValue('emailId')
				->from('email_map')
				->where('mailboxId', '=', $mailboxId)
				->andWhere('emailId', 'IN', $chunk)
				->single();
			if ($inMailbox) {
				return true;
			}
		}
		if ($to[1] <= $from[1]) {
			return false;
		}
		return (bool) (new Query())
			->selectSingleValue('id')
			->from('core_change')
			->where(['entityTypeId' => Mailbox::entityType()->getId(), 'aclId' => $account->getAclId(), 'entityId' => (string) $mailboxId])
			->andWhere('modSeq', '>', $from[1])
			->andWhere('modSeq', '<=', $to[1])
			->single();
	}

	/**
	 * @param int[] $ids
	 * @return int[] The messages that were received before the cutoff
	 */
	private function olderThan(array $ids, int $cutoff): array
	{
		$older = [];
		foreach (array_chunk($ids, 1000) as $chunk) {
			$older = array_merge($older, (new Query())
				->selectSingleValue('id')
				->from('email_email')
				->where('id', 'IN', $chunk)
				->andWhere('receivedAt', '<', new \go\core\util\DateTime('@' . $cutoff))
				->all());
		}
		return array_map('intval', $older);
	}

	public function GetChangeCount()
	{
		return count($this->changes);
	}

	public function Synchronize()
	{
		if ($this->step >= count($this->changes)) {
			return false;
		}
		$change = $this->changes[$this->step];
		$id = (string) $change['id'];
		$discard = ($this->flags & BACKEND_DISCARD_DATA) === BACKEND_DISCARD_DATA;

		switch ($change['type']) {
			case 'change':
				if ($discard) {
					$this->state['items'][$change['id']] = $change['bits'];
					break;
				}
				$message = $this->store->GetMessage($this->folderId, $id, $this->contentParameters);
				if ($message) {
					$message->flags = $change['flags'] ?? 0;
					if ($discard || $this->importer->ImportMessageChange($id, $message)) {
						$this->state['items'][$change['id']] = $change['bits'];
					}
				}
				// a message that is gone isn't added: it's deleted in the change log as well
				break;
			case 'flags':
				if ($discard || $this->importer->ImportMessageReadFlag($id, $change['flags'])) {
					$this->state['items'][$change['id']] = $change['bits'];
				}
				break;
			case 'delete':
				if ($discard || $this->importer->ImportMessageDeletion($id)) {
					unset($this->state['items'][$change['id']]);
				}
				break;
		}
		$this->step++;
		return ['steps' => count($this->changes), 'progress' => $this->step];
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * IImportChanges: changes from the phone
	 *----------------------------------------------------------------------------------------------------------------*/

	public function LoadConflicts($contentparameters, $state)
	{
		return true;
	}

	public function ImportMessageChange($id, $message)
	{
		// a draft of ActiveSync 16: a new one, or a change of its content and not only of a flag
		if ($message instanceof SyncMail && (!$id || isset($message->asbody) || !empty($message->send))) {
			$response = $this->store->saveDraft($this->folderId, $id, $message);
			if (!$id && isset($response->serverid)) {
				// the phone has it already. A changed draft gets a new ID: the next sync replaces the old one.
				$stat = $this->store->StatMessage($this->folderId, $response->serverid);
				if ($stat) {
					$this->state['items'][(int) $response->serverid] = $stat['bits'];
				}
			}
			return $id ? ($response->hasResponse ? $response : $id) : $response;
		}
		$stat = $this->store->ChangeMessage($this->folderId, $id, $message, $this->contentParameters);
		if (!$stat) {
			throw new StatusException("EmailChanges: message " . $id . " not found", SYNC_STATUS_OBJECTNOTFOUND);
		}
		$this->state['items'][(int) $id] = $stat['bits'];
		return $id;
	}

	public function ImportMessageDeletion($id, $asSoftDelete = false)
	{
		// a soft delete only removes it from the phone, as it's older than the period that it syncs
		if (!$asSoftDelete && !$this->store->DeleteMessage($this->folderId, $id, $this->contentParameters)) {
			throw new StatusException("EmailChanges: message " . $id . " not found", SYNC_STATUS_OBJECTNOTFOUND);
		}
		unset($this->state['items'][(int) $id]);
		return true;
	}

	public function ImportMessageReadFlag($id, $flags, $categories = [])
	{
		if (!$this->store->SetReadFlag($this->folderId, $id, $flags, $this->contentParameters)) {
			throw new StatusException("EmailChanges: message " . $id . " not found", SYNC_STATUS_OBJECTNOTFOUND);
		}
		$stat = $this->store->StatMessage($this->folderId, $id);
		if ($stat) {
			$this->state['items'][(int) $id] = $stat['bits'];
		}
		return true;
	}

	/**
	 * Move a message. MoveItems doesn't save the state of the folder, so the next sync of both folders learns about it
	 * from their move states.
	 */
	public function ImportMessageMove($id, $newfolder)
	{
		$newId = $this->store->MoveMessage($this->folderId, $id, $newfolder, $this->contentParameters);
		unset($this->state['items'][(int) $id]);

		$this->moveState = $this->moveState ?: ['added' => [], 'removed' => []];
		$this->moveState['removed'][] = (int) $id;
		$this->targetMoveState = $this->targetMoveState ?: ['added' => [], 'removed' => []];
		$this->targetMoveState['added'][] = (int) $newId;
		return $newId;
	}

	public function ImportFolderChange($folder)
	{
		throw new StatusException("EmailChanges: folders are changed by the hierarchy importer", SYNC_FSSTATUS_SERVERERROR);
	}

	public function ImportFolderDeletion($folder)
	{
		throw new StatusException("EmailChanges: folders are changed by the hierarchy importer", SYNC_FSSTATUS_SERVERERROR);
	}
}
