<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\orm\Mapping;
use go\core\orm\Query;

/**
 * A conversation: the messages that reply to each other, as in JMAP Mail (RFC 8621)
 *
 * The thread comes from the server (Gmail X-GM-THRID, THREADID of RFC 8474) or from the Message-ID, In-Reply-To and
 * References headers, see {@see \go\modules\community\email\sync\EmailIndex}.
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

	/**
	 * The messages of the thread, oldest first (RFC 8621)
	 *
	 * @return string[]
	 */
	public function getEmailIds(): array
	{
		return array_map('strval', (new Query())->selectSingleValue('id')->from('email_email')
			->where('threadId', '=', $this->id)
			->orderBy(['receivedAt' => 'ASC', 'id' => 'ASC'])
			->all());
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
