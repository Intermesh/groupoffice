<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\orm\Mapping;

/**
 * A conversation: the messages that reply to each other, as in JMAP Mail (RFC 8621)
 *
 * The thread comes from the server (Gmail X-GM-THRID, THREADID of RFC 8474) or from the Message-ID, In-Reply-To and
 * References headers, see {@see \go\modules\community\email\sync\Threader}.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-3
 */
class Thread extends AclItemEntity
{
	public ?string $id;

	/**
	 * The e-mail account. GroupOffice extension.
	 */
	public ?string $emailAccountId;

	/**
	 * The thread ID of the server, when it has one
	 */
	protected ?string $serverId = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_thread');
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['emailAccountId' => 'id'];
	}
}
