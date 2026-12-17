<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\orm\Mapping;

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
	public ?string $role = null;

	public int $sortOrder = 0;

	public bool $isSubscribed = false;

	public int $totalEmails = 0;

	public int $unreadEmails = 0;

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

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_mailbox');
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['emailAccountId' => 'id'];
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
