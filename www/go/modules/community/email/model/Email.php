<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\orm\Mapping;
use go\core\util\DateTime;

/**
 * A message, as in JMAP Mail (RFC 8621)
 *
 * Only what lists and threads need is in the index: the bodies, attachments and other headers stay on the IMAP server.
 * One Email can be in several mailboxes, like a Gmail message with several labels. Its folder and UID per mailbox are
 * in the table email_map.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-4
 */
class Email extends AclItemEntity
{
	public ?string $id;

	/**
	 * The e-mail account. GroupOffice extension.
	 */
	public ?string $emailAccountId;

	public ?string $threadId = null;

	public ?DateTime $receivedAt = null;

	public ?DateTime $sentAt = null;

	public string $subject = '';

	public int $size = 0;

	public bool $hasAttachment = false;

	public ?string $preview = null;

	/**
	 * EMAILID (RFC 8474) or X-GM-MSGID of the server, when it has one
	 */
	protected ?string $serverId = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_email');
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['emailAccountId' => 'id'];
	}

	public function title(): string
	{
		return $this->subject;
	}
}
