<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\imap\Mailbox as ImapMailbox;
use go\core\imap\TimeLimitException;
use go\core\imap\Utils;
use go\core\jmap\exception\InvalidArguments;
use go\core\model\Acl;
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
				$criteria->where('email_email.subject', $comparator, self::contains($value));
			})
			->addText('from', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_FROM], $comparator, self::contains($value)));
			})
			->addText('to', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_TO], $comparator, self::contains($value)));
			})
			->addText('cc', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_CC], $comparator, self::contains($value)));
			})
			->addText('bcc', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_email.id', 'IN', self::withAddress([EmailIndex::ADDRESS_BCC], $comparator, self::contains($value)));
			})
			->add('body', function (Criteria $criteria, $value, Query $query, array $filter) {
				$criteria->where('email_email.id', 'IN', isset($filter['inMailbox'])
					? self::withBody($filter['inMailbox'], $value)
					: self::withBodyInAccount($filter['emailAccountId'] ?? null, $value));
			})
			// the subject and the addresses: the bodies aren't in the index
			->addText('text', function (Criteria $criteria, $comparator, $value) {
				$value = self::contains($value);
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

	/**
	 * Seconds that the IMAP server may take for a search in the bodies, of one mailbox or of all mailboxes of an account
	 */
	const BODY_SEARCH_TIME_LIMIT = 20;

	/**
	 * The body filter of RFC 8621 in one mailbox: messages with the text in one of their body parts
	 *
	 * The bodies aren't in the index, so the IMAP server searches them. A search can take long in a big mailbox on a
	 * server without a full-text index, so the server gets {@see BODY_SEARCH_TIME_LIMIT}.
	 *
	 * @param mixed $mailboxId The inMailbox of the condition
	 * @param mixed $text The text to find
	 * @return int[] The IDs of the messages, [0] for none
	 * @throws InvalidArguments for a text that isn't one line
	 * @throws \Exception when the search failed or took too long
	 */
	private static function withBody(mixed $mailboxId, mixed $text): array
	{
		self::checkBodyText($text);
		$mailbox = is_scalar($mailboxId) && $mailboxId !== '' ? Mailbox::findById($mailboxId) : null;
		if (!$mailbox || !$mailbox->hasPermissionLevel(Acl::LEVEL_READ)) {
			return [0];
		}

		$connection = EmailAccount::findById($mailbox->emailAccountId)->connectImap();
		$connection->setResponseTimeLimit(self::BODY_SEARCH_TIME_LIMIT);
		try {
			$uids = ImapMailbox::forName($connection, $mailbox->getImapName())->search('BODY "' . Utils::escape($text) . '"');
		} catch (TimeLimitException $e) {
			throw new \Exception('The search in the bodies of mailbox "' . $mailbox->name . '" took longer than '
				. self::BODY_SEARCH_TIME_LIMIT . ' seconds');
		} finally {
			self::disconnect($connection);
		}
		if ($uids === false) {
			throw new \Exception('The IMAP server could not search mailbox "' . $mailbox->name . '"');
		}
		return self::emailIdsOf($mailbox->id, $uids) ?: [0];
	}

	/**
	 * The body filter of RFC 8621 in all mailboxes of an account, for a condition with emailAccountId instead of
	 * inMailbox
	 *
	 * IMAP searches one mailbox at a time, so the server searches them one after the other on one connection, the
	 * inbox and the other mailboxes with a role first. All of them together get {@see BODY_SEARCH_TIME_LIMIT}. A mailbox
	 * that the server can't search, like one deleted since the last sync, is left out.
	 *
	 * @param mixed $accountId The emailAccountId of the condition
	 * @param mixed $text The text to find
	 * @return int[] The IDs of the messages, [0] for none
	 * @throws UnsupportedFilter without inMailbox and emailAccountId
	 * @throws InvalidArguments for a text that isn't one line
	 * @throws \Exception when the search took too long
	 */
	private static function withBodyInAccount(mixed $accountId, mixed $text): array
	{
		if (!is_scalar($accountId) || $accountId === '') {
			// all accounts of the user could be a lot of servers
			throw new UnsupportedFilter(self::entityType()->getName(), 'body without inMailbox or emailAccountId');
		}
		self::checkBodyText($text);
		$account = EmailAccount::findById($accountId);
		if (!$account || !$account->hasPermissionLevel(Acl::LEVEL_READ)) {
			return [0];
		}
		$mailboxes = go()->getDbConnection()->select('id, name, imapName')->from('email_mailbox')
			->where('emailAccountId', '=', $account->id)
			->andWhere('noSelect', '=', false)
			->orderBy(['sortOrder' => 'ASC', 'name' => 'ASC'])
			->all();
		if (empty($mailboxes)) {
			return [0];
		}

		$connection = $account->connectImap();
		$deadline = microtime(true) + self::BODY_SEARCH_TIME_LIMIT;
		$ids = [];
		try {
			foreach ($mailboxes as $mailbox) {
				$left = $deadline - microtime(true);
				if ($left <= 0) {
					throw new TimeLimitException('No time left');
				}
				$connection->setResponseTimeLimit($left);
				$uids = ImapMailbox::forName($connection, $mailbox['imapName'])->search('BODY "' . Utils::escape($text) . '"');
				if ($uids) {
					$ids = array_merge($ids, self::emailIdsOf((int) $mailbox['id'], $uids));
				}
			}
		} catch (TimeLimitException $e) {
			throw new \Exception('The search in the bodies of the mailboxes of account "' . $account->title()
				. '" took longer than ' . self::BODY_SEARCH_TIME_LIMIT . ' seconds');
		} finally {
			self::disconnect($connection);
		}
		return $ids ?: [0];
	}

	/**
	 * @throws InvalidArguments for a text that isn't one line, which would end the IMAP command and start another
	 */
	private static function checkBodyText(mixed $text): void
	{
		if (!is_string($text) || $text === '' || strlen($text) > 200 || preg_match('/[\x00-\x1F\x7F]/', $text)) {
			throw new InvalidArguments('The body filter must be one line of text of at most 200 bytes');
		}
	}

	private static function disconnect(\go\core\imap\Connection $connection): void
	{
		try {
			$connection->disconnect();
		} catch (\Throwable $e) {
			// the connection may be gone already, like after the time limit
		}
	}

	/**
	 * The IDs of the messages in a mailbox with these UIDs. UIDs that aren't in the index yet are left out.
	 *
	 * @param string[] $uids
	 * @return int[]
	 */
	private static function emailIdsOf(int $mailboxId, array $uids): array
	{
		$ids = [];
		foreach (array_chunk(array_map('intval', $uids), 1000) as $chunk) {
			$ids = array_merge($ids, go()->getDbConnection()->selectSingleValue('emailId')->from('email_map')
				->where('mailboxId', '=', $mailboxId)
				->andWhere('uid', 'IN', $chunk)
				->all());
		}
		return $ids;
	}

	private static function withKeyword(string $keyword): Query
	{
		return (new Query())->select('emailId')->from('email_keyword')->where('keyword', '=', strtolower($keyword));
	}

	/**
	 * @param int[] $types
	 */
	/**
	 * The values of a text filter as "contains", as RFC 8621 defines the filters text, subject, from, to, cc and bcc.
	 * A value with a % of its own is a LIKE pattern of the client and stays as it is.
	 *
	 * @param string[] $values
	 * @return string[]
	 */
	private static function contains(array $values): array
	{
		return array_map(fn(string $value) => str_contains($value, '%') ? $value : '%' . $value . '%', $values);
	}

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
