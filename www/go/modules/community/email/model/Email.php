<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\jmap\exception\UnsupportedFilter;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\orm\Query;
use go\core\util\DateTime;
use go\modules\community\email\sync\EmailIndex;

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

	/**
	 * @var string[] The mailboxes the message is in, see {@see getMailboxIds()}
	 */
	protected array $mailboxIdList = [];

	/**
	 * @var string[] see {@see getKeywords()}
	 */
	protected array $keywordList = [];

	/**
	 * @var EmailAddressRow[] The addresses of all address headers
	 */
	protected array $addressList = [];

	/**
	 * @var MessageIdRow[] Message-ID, In-Reply-To and References
	 */
	protected array $messageIdList = [];

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()
			->addTable('email_email')
			->addScalar('mailboxIdList', 'email_map', ['id' => 'emailId'])
			->addScalar('keywordList', 'email_keyword', ['id' => 'emailId'])
			->addArray('addressList', EmailAddressRow::class, ['id' => 'emailId'], ['orderBy' => 'position'])
			->addArray('messageIdList', MessageIdRow::class, ['id' => 'emailId'], ['orderBy' => 'position']);
	}

	/**
	 * The headers with message IDs that are in the index, by lower case name, with their type in email_message_id
	 */
	const ID_HEADERS = [
		'message-id' => EmailIndex::MESSAGE_ID,
		'in-reply-to' => EmailIndex::IN_REPLY_TO,
		'references' => EmailIndex::REFERENCES,
		'x-forwarded-message-id' => EmailIndex::FORWARDED_MESSAGE_ID,
	];

	/**
	 * The type in email_message_id of a property header:{name}:asMessageIds (RFC 8621 section 4.1.3), or null for
	 * another property
	 *
	 * @throws \go\core\jmap\exception\InvalidArguments For another form of a header in the index, or another header
	 */
	public static function idHeaderType(string $property): ?int
	{
		if (!str_starts_with($property, 'header:')) {
			return null;
		}
		$parts = explode(':', $property);
		$type = self::ID_HEADERS[strtolower($parts[1] ?? '')] ?? null;
		if (!isset($type) || count($parts) !== 3 || $parts[2] !== 'asMessageIds') {
			throw new \go\core\jmap\exception\InvalidArguments("Only the message ID headers " . implode(", ", array_keys(self::ID_HEADERS)) .
				" can be read, as header:{name}:asMessageIds");
		}
		return $type;
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('emailAccountId', function (Criteria $criteria, $value) {
				$criteria->where('email_email.emailAccountId', '=', $value);
			})
			->add('inMailbox', function (Criteria $criteria, $value) {
				$criteria->where('email_email.id', 'IN', (new Query())->select('emailId')->from('email_map')->where('mailboxId', '=', $value));
			})
			->add('inMailboxOtherThan', function (Criteria $criteria, $value) {
				$criteria->where('email_email.id', 'IN', (new Query())->select('emailId')->from('email_map')->where('mailboxId', 'NOT IN', (array) $value));
			})
			->addDateTime('before', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.receivedAt', '<', $value);
			})
			->addDateTime('after', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.receivedAt', '>=', $value);
			})
			->add('minSize', function (Criteria $criteria, $value) {
				$criteria->where('email_email.size', '>=', (int) $value);
			})
			->add('maxSize', function (Criteria $criteria, $value) {
				$criteria->where('email_email.size', '<', (int) $value);
			})
			->add('hasAttachment', function (Criteria $criteria, $value) {
				$criteria->where('email_email.hasAttachment', '=', (bool) $value);
			})
			->add('header', function (Criteria $criteria, $value) {
				$criteria->where('email_email.id', 'IN', self::withHeader((array) $value));
			})
			->add('hasKeyword', function (Criteria $criteria, $value) {
				$criteria->where('email_email.id', 'IN', self::withKeyword($value));
			})
			->add('notKeyword', function (Criteria $criteria, $value) {
				$criteria->where('email_email.id', 'NOT IN', self::withKeyword($value));
			})
			->addText('subject', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.subject', $comparator, $value);
			})
			->addText('from', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_FROM], $comparator, $value));
			})
			->addText('to', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_TO], $comparator, $value));
			})
			->addText('cc', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_CC], $comparator, $value));
			})
			->addText('bcc', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_BCC], $comparator, $value));
			})
			// the subject and the addresses: the bodies aren't in the index
			->addText('text', function (Criteria $criteria, $comparator, $value) {
				$criteria->where((new Criteria())
					->where('email_email.subject', $comparator, $value)
					->orWhere('email_email.id', 'IN', self::withAddress(
						[EmailIndex::ADDRESS_FROM, EmailIndex::ADDRESS_TO, EmailIndex::ADDRESS_CC, EmailIndex::ADDRESS_BCC], $comparator, $value)));
			});
	}

	/**
	 * The header filter of RFC 8621: [name] for messages with the header, [name, value] for those whose header has the
	 * value. Only the headers in the index are supported, see {@see ID_HEADERS}. A value is one
	 * message ID, with or without <>, which must match whole: the index has no header text to search in.
	 *
	 * @param array $value [name] or [name, value]
	 * @throws UnsupportedFilter for another header
	 */
	private static function withHeader(array $value): Query
	{
		$name = strtolower(trim((string) ($value[0] ?? '')));
		if (!isset(self::ID_HEADERS[$name])) {
			throw new UnsupportedFilter(self::entityType()->getName(), 'header ' . $name);
		}
		$query = (new Query())->select('emailId')->from('email_message_id')->where('type', '=', self::ID_HEADERS[$name]);
		if (isset($value[1])) {
			$query->andWhere('messageId', '=', trim((string) $value[1], " <>"));
		}
		return $query;
	}

	private static function withKeyword(string $keyword): Query
	{
		return (new Query())->select('emailId')->from('email_keyword')->where('keyword', '=', strtolower($keyword));
	}

	/**
	 * @param int[] $types
	 */
	private static function withAddress(array $types, string $comparator, $value): Query
	{
		return (new Query())->select('emailId')->from('email_address')
			->where('type', 'IN', $types)
			->andWhere((new Criteria())->where('email', $comparator, $value)->orWhere('name', $comparator, $value));
	}

	protected static function defaultSort(): array
	{
		return ['receivedAt' => 'DESC', 'id' => 'DESC'];
	}

	/**
	 * The whole message, as a route to {@see \go\modules\community\email\Module::downloadMessage()}
	 */
	public function getBlobId(): string
	{
		return 'community-email-message-' . $this->id;
	}

	/**
	 * The mailboxes the message is in, as in JMAP: mailbox ID => true
	 *
	 * @return array<string, true>
	 */
	public function getMailboxIds(): array
	{
		$this->fetchRelation('mailboxIdList');
		return array_fill_keys(array_unique($this->mailboxIdList), true);
	}

	/**
	 * The keywords, eg. "$seen" and "$flagged", as in JMAP: keyword => true
	 *
	 * @return array<string, true>|object An object when there are none, so it's a JSON object too
	 */
	public function getKeywords(): array|object
	{
		$this->fetchRelation('keywordList');
		return empty($this->keywordList) ? new \stdClass() : array_fill_keys($this->keywordList, true);
	}

	/**
	 * @return array{name: ?string, email: string}[]|null
	 */
	private function addresses(int $type): ?array
	{
		$this->fetchRelation('addressList');
		$addresses = [];
		foreach ($this->addressList as $address) {
			if ($address->type === $type) {
				$addresses[] = ['name' => $address->name, 'email' => $address->email];
			}
		}
		return $addresses ?: null;
	}

	public function getFrom(): ?array
	{
		return $this->addresses(EmailIndex::ADDRESS_FROM);
	}

	public function getTo(): ?array
	{
		return $this->addresses(EmailIndex::ADDRESS_TO);
	}

	public function getCc(): ?array
	{
		return $this->addresses(EmailIndex::ADDRESS_CC);
	}

	public function getBcc(): ?array
	{
		return $this->addresses(EmailIndex::ADDRESS_BCC);
	}

	public function getReplyTo(): ?array
	{
		return $this->addresses(EmailIndex::ADDRESS_REPLY_TO);
	}

	/**
	 * @return string[]|null
	 */
	public function messageIds(int $type): ?array
	{
		$this->fetchRelation('messageIdList');
		$ids = [];
		foreach ($this->messageIdList as $row) {
			if ($row->type === $type) {
				$ids[] = $row->messageId;
			}
		}
		return $ids ?: null;
	}

	public function getMessageId(): ?array
	{
		return $this->messageIds(EmailIndex::MESSAGE_ID);
	}

	public function getInReplyTo(): ?array
	{
		return $this->messageIds(EmailIndex::IN_REPLY_TO);
	}

	public function getReferences(): ?array
	{
		return $this->messageIds(EmailIndex::REFERENCES);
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
