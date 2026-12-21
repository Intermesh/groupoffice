<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\model\Acl;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;

/**
 * A mailbox (folder) of an e-mail account, as in JMAP Mail (RFC 8621)
 *
 * The sync ({@see \go\modules\community\email\sync\AccountSync}) keeps it in step with the IMAP server. Everyone who may
 * read the account may read its mailboxes.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-2
 */
class Mailbox extends AclItemEntity
{
	public ?string $id;

	/**
	 * The e-mail account. GroupOffice extension: in JMAP the account is the one of the session.
	 */
	public ?string $emailAccountId;

	public ?string $parentId = null;

	/**
	 * The name of the mailbox in its parent, decoded, eg. "Archive" for "INBOX/Archive"
	 */
	public string $name = '';

	/**
	 * eg. "inbox", "sent", "drafts", "trash", "junk" or "archive"
	 */
	protected ?string $role = null;

	protected int $sortOrder = 0;

	public bool $isSubscribed = false;

	protected int $totalEmails = 0;

	protected int $unreadEmails = 0;

	/**
	 * The full name on the IMAP server
	 */
	protected string $imapName = '';

	protected ?string $delimiter = null;

	/**
	 * MAILBOXID of the server (RFC 8474), when it has one
	 */
	protected ?string $serverId = null;

	/**
	 * \Noselect: a mailbox that only holds other mailboxes
	 */
	protected bool $noSelect = false;

	/**
	 * The rights of the IMAP user (RFC 4314 MYRIGHTS), eg. "lrswipkxtecda", or null when the server has no ACL
	 */
	protected ?string $imapRights = null;

	protected ?int $uidValidity = null;

	protected ?int $uidNext = null;

	protected ?int $highestModSeq = null;

	/**
	 * Null when the user has no record in email_mailbox_user, see {@see getIsFavorite()}
	 */
	protected ?bool $isFavorite = null;

	/**
	 * The name of the mailbox in the favourites of the user, or null for its name. GroupOffice extension, per user.
	 */
	public ?string $favoriteName = null;

	/**
	 * Null when the user has no record in email_mailbox_user, see {@see getShowOnStartPage()}
	 */
	protected ?bool $showOnStartPage = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('email_mailbox')
			->addUserTable('email_mailbox_user', 'mu', ['id' => 'mailboxId'], ['isFavorite', 'favoriteName', 'showOnStartPage']);
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['emailAccountId' => 'id'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('emailAccountId', function (Criteria $criteria, $value) {
				$criteria->where('email_mailbox.emailAccountId', '=', $value);
			})
			->add('parentId', function (Criteria $criteria, $value) {
				$criteria->where('email_mailbox.parentId', '=', $value);
			})
			->add('role', function (Criteria $criteria, $value) {
				$criteria->where('email_mailbox.role', '=', $value);
			})
			->add('hasAnyRole', function (Criteria $criteria, $value) {
				$criteria->where('email_mailbox.role', $value ? 'IS NOT' : 'IS', null);
			})
			->add('isSubscribed', function (Criteria $criteria, $value) {
				$criteria->where('email_mailbox.isSubscribed', '=', (bool) $value);
			})
			->add('showOnStartPage', function (Criteria $criteria, $value) {
				if ($value) {
					$criteria->where('mu.showOnStartPage', '=', true);
				} else {
					$criteria->where('(mu.showOnStartPage IS NULL OR mu.showOnStartPage = 0)');
				}
			});
	}

	protected static function defaultSort(): array
	{
		return ['sortOrder' => 'ASC', 'name' => 'ASC'];
	}

	/**
	 * The rights of RFC 8621 and the letters of RFC 4314 that the IMAP user needs for them, see
	 * {@see getMyRights()}. A right needs all its letters.
	 */
	const IMAP_RIGHTS = [
		'mayReadItems' => 'lr',
		'mayAddItems' => 'i',
		'mayRemoveItems' => 'te',
		'maySetSeen' => 's',
		'maySetKeywords' => 'w',
		'mayCreateChild' => 'k',
		'mayRename' => 'x',
		'mayDelete' => 'x',
	];

	/**
	 * What the user may do in the mailbox (RFC 8621), from the permission on the e-mail account and the rights of the
	 * IMAP user on the mailbox
	 *
	 * Read permission only allows reading, "Delegated" also setting keywords and marking as read, "Use account" the rest,
	 * as in the old e-mail module ({@see EmailAccount::LEVEL_USE}). On a server with ACL (RFC 4314), like for a folder
	 * that another user shares, the IMAP user needs the rights of {@see IMAP_RIGHTS} too.
	 *
	 * @return array<string, bool>
	 */
	public function getMyRights(): array
	{
		$level = $this->getPermissionLevel();
		$use = $level >= EmailAccount::LEVEL_USE;
		$delegated = $level >= EmailAccount::LEVEL_DELEGATED;
		$rights = [
			'mayReadItems' => !$this->noSelect,
			'mayAddItems' => $use && !$this->noSelect,
			'mayRemoveItems' => $use && !$this->noSelect,
			// marking as unread needs "Use account"
			'maySetSeen' => $delegated && !$this->noSelect,
			'maySetKeywords' => $delegated && !$this->noSelect,
			'mayCreateChild' => $use,
			'mayRename' => $use && $this->role === null,
			'mayDelete' => $use && $this->role === null,
			'maySubmit' => $use,
		];
		foreach (self::IMAP_RIGHTS as $right => $letters) {
			$rights[$right] = $rights[$right] && $this->hasImapRights($letters);
		}
		return $rights;
	}

	/**
	 * Whether the IMAP user has all the rights (RFC 4314 letters) on the mailbox. Without ACL on the server, it has all.
	 */
	private function hasImapRights(string $letters): bool
	{
		if ($this->imapRights === null) {
			return true;
		}
		foreach (str_split($letters) as $letter) {
			if (!str_contains($this->imapRights, $letter)) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether the user may share the mailbox with other users of the mail server, with Mailbox/getImapAcl and
	 * Mailbox/setImapAcl: on a server with ACL, by who may manage the account when the IMAP user may administer the
	 * mailbox ("a"). GroupOffice extension.
	 */
	public function getMayShare(): bool
	{
		return $this->imapRights !== null && str_contains($this->imapRights, 'a')
			&& $this->getPermissionLevel() >= Acl::LEVEL_MANAGE;
	}

	/**
	 * Whether the mailbox is in the favourites of the user. GroupOffice extension, per user: a user who may read the
	 * mailbox may change it.
	 */
	public function getIsFavorite(): bool
	{
		return (bool) $this->isFavorite;
	}

	public function setIsFavorite(bool $isFavorite): void
	{
		$this->isFavorite = $isFavorite;
	}

	/**
	 * Whether the start page shows the newest messages of the mailbox to the user. GroupOffice extension, per user: a
	 * user who may read the mailbox may change it.
	 */
	public function getShowOnStartPage(): bool
	{
		return (bool) $this->showOnStartPage;
	}

	public function setShowOnStartPage(bool $showOnStartPage): void
	{
		$this->showOnStartPage = $showOnStartPage;
	}

	/**
	 * eg. "inbox", "sent", "drafts", "trash", "junk" or "archive". The sync sets it, from the server or the account.
	 */
	public function getRole(): ?string
	{
		return $this->role;
	}

	/**
	 * The position among the mailboxes of the account, set by the sync from the role
	 */
	public function getSortOrder(): int
	{
		return $this->sortOrder;
	}

	/**
	 * The number of messages in this mailbox, set by the sync
	 */
	public function getTotalEmails(): int
	{
		return $this->totalEmails;
	}

	/**
	 * The number of unread messages in this mailbox, set by the sync
	 */
	public function getUnreadEmails(): int
	{
		return $this->unreadEmails;
	}

	/**
	 * The number of threads with a message in this mailbox (RFC 8621)
	 */
	public function getTotalThreads(): int
	{
		return (int) (new Query())->selectSingleValue('COUNT(DISTINCT e.threadId)')
			->from('email_map', 'm')
			->join('email_email', 'e', 'e.id = m.emailId')
			->where('m.mailboxId', '=', $this->id)
			->single();
	}

	/**
	 * The number of threads with an unread message in this mailbox (RFC 8621 counts unread messages of the whole
	 * thread, outside trash and junk; this counts those in the mailbox)
	 */
	public function getUnreadThreads(): int
	{
		return (int) (new Query())->selectSingleValue('COUNT(DISTINCT e.threadId)')
			->from('email_map', 'm')
			->join('email_email', 'e', 'e.id = m.emailId')
			->join('email_keyword', 'k', "k.emailId = e.id AND k.keyword = '\$seen'", 'LEFT')
			->where('m.mailboxId', '=', $this->id)
			->andWhere('k.emailId', 'IS', null)
			->single();
	}

	/**
	 * The full name on the IMAP server
	 */
	public function getImapName(): string
	{
		return $this->imapName;
	}

	public function title(): string
	{
		return $this->name;
	}
}
