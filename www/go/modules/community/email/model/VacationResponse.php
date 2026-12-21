<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\model\Acl;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;

/**
 * The automatic reply of an e-mail account (RFC 8621, section 8)
 *
 * The reply is the rule "Out of office" in the active Sieve script, see
 * {@see \go\modules\community\email\sieve\VacationRule}. The table holds what the server has, so clients get the
 * state and changes like those of other entities. All changes go through the controller, which makes them on the
 * server first: none of the properties can be set like those of other entities.
 *
 * GroupOffice has one JMAP account for the e-mail accounts of a user, so there is a VacationResponse per e-mail
 * account instead of the "singleton" of RFC 8621. Its ID is the ID of the e-mail account.
 *
 * Like the filters, the reply is an account setting: reading and changing it needs manage permission on the account.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-8
 */
class VacationResponse extends AclItemEntity
{
	/**
	 * The permission level on the account that the reply needs
	 */
	const LEVEL = Acl::LEVEL_MANAGE;

	public ?string $id;

	protected bool $isEnabled = false;

	protected ?DateTime $fromDate = null;

	protected ?DateTime $toDate = null;

	protected ?string $subject = null;

	protected ?string $textBody = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_vacation_response');
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['id' => 'id'];
	}

	/**
	 * Only users with manage permission on the account find the reply
	 */
	public static function applyAclToQuery(Query $query, int $level = Acl::LEVEL_READ, int|null $userId = null, array|null $groups = null): Query
	{
		return parent::applyAclToQuery($query, max($level, self::LEVEL), $userId, $groups);
	}

	/**
	 * The level on the account, or none without manage permission
	 */
	protected function internalGetPermissionLevel(): int
	{
		$level = parent::internalGetPermissionLevel();
		return $level >= self::LEVEL ? $level : 0;
	}

	/**
	 * The e-mail account of the reply, which has the same ID
	 */
	public function getEmailAccountId(): ?string
	{
		return $this->id ?? null;
	}

	/**
	 * Whether the server replies, in the period between the dates when there are dates
	 */
	public function getIsEnabled(): bool
	{
		return $this->isEnabled;
	}

	/**
	 * The start of the period, or null to start right away. The rule has whole days, so this is the start of a day.
	 */
	public function getFromDate(): ?DateTime
	{
		return $this->fromDate;
	}

	/**
	 * The end of the period, or null for no end. The rule has whole days, so this is the end of a day.
	 */
	public function getToDate(): ?DateTime
	{
		return $this->toDate;
	}

	/**
	 * The subject of the reply, or null for the subject that the server chooses, like "Auto: <subject>"
	 */
	public function getSubject(): ?string
	{
		return $this->subject;
	}

	/**
	 * The text of the reply
	 */
	public function getTextBody(): ?string
	{
		return $this->textBody;
	}

	/**
	 * Sieve replies in plain text, so there is no HTML version
	 */
	public function getHtmlBody(): ?string
	{
		return null;
	}

	/**
	 * Take the state of the server
	 *
	 * Not a setter, so clients can't set the properties.
	 *
	 * @param array{isEnabled: bool, fromDate: ?\DateTimeInterface, toDate: ?\DateTimeInterface, subject: ?string, textBody: ?string} $properties
	 */
	public function applyServerState(string $emailAccountId, array $properties): void
	{
		$this->id = $emailAccountId;
		$this->isEnabled = $properties['isEnabled'];
		$this->fromDate = self::dateTime($properties['fromDate']);
		$this->toDate = self::dateTime($properties['toDate']);
		$this->subject = $properties['subject'];
		$this->textBody = $properties['textBody'];
	}

	private static function dateTime(?\DateTimeInterface $date): ?DateTime
	{
		if ($date === null) {
			return null;
		}
		$dateTime = new DateTime('@' . $date->getTimestamp());
		return $dateTime->setTimezone(new \DateTimeZone('UTC'));
	}
}
