<?php

use go\core\db\Query;
use go\core\ErrorHandler;
use go\core\fs\Blob;
use go\core\imap\BodyParts;
use go\core\imap\SinglePart;
use go\core\jmap\SetError;
use go\core\mail\AddressList;
use go\core\mail\MimeDecode;
use go\core\model\Acl;
use go\core\util\DateTime;
use go\core\util\StringUtil;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\body\EmailParser;
use go\modules\community\email\controller\EmailSubmission as EmailSubmissionController;
use go\modules\community\email\controller\Mailbox as MailboxController;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\EmailSubmission;
use go\modules\community\email\model\Identity;
use go\modules\community\email\model\Mailbox;
use go\modules\community\email\model\UserSettings;
use go\modules\community\email\sync\AccountSync;
use go\modules\community\email\write\DraftBuilder;
use go\modules\community\email\write\EmailWriter;
use go\modules\community\calendar\model\Scheduler;
use Sabre\VObject\Component\VCalendar;

/**
 * The mail of the e-mail module (community/email) for ActiveSync, from its index
 *
 * Used instead of {@see MailStore}, which talks to the IMAP server through the old e-mail module, when the user chose
 * this module as mail client ({@see EmailStore::isChosen()}). It syncs the account of the sync settings, like MailStore:
 * ActiveSync has one mailbox per device.
 *
 * Folder IDs are Mailbox IDs, message IDs are Email IDs: they stay the same when a message is moved or the UID
 * validity of a folder changes. The changes of a folder come from the JMAP change log, see {@see EmailChanges}.
 * Changes from the phone go through {@see EmailWriter}, like Email/set, and sending through EmailSubmission/set.
 *
 * The backend key is "e", not "m" like MailStore, so the folder IDs of the two never mix: after the user switches, a
 * phone that syncs a folder of the other store is told to sync its folder list again.
 */
class EmailStore extends Store implements ISearchProvider
{
	/**
	 * The key of this store among the backends of {@see BackendGO}, the first part of its folder IDs
	 */
	const BACKEND_KEY = 'e';

	/**
	 * Bits of the keywords that a phone shows, in the state of {@see EmailChanges}
	 */
	const SEEN = 1;
	const FLAGGED = 2;
	const ANSWERED = 4;
	const FORWARDED = 8;

	const KEYWORD_BITS = ['$seen' => self::SEEN, '$flagged' => self::FLAGGED, '$answered' => self::ANSWERED, '$forwarded' => self::FORWARDED];

	/**
	 * ActiveSync folder types by mailbox role
	 */
	const FOLDER_TYPES = [
		'inbox' => SYNC_FOLDER_TYPE_INBOX,
		'drafts' => SYNC_FOLDER_TYPE_DRAFTS,
		'sent' => SYNC_FOLDER_TYPE_SENTMAIL,
		'trash' => SYNC_FOLDER_TYPE_WASTEBASKET,
	];

	/**
	 * Seconds between two syncs of the account with the mail server that a waiting phone starts, see {@see getNotification()}
	 */
	const PUSH_SYNC_SECONDS = 60;

	/**
	 * Seconds that such a sync may take
	 */
	const PUSH_SYNC_TIME_LIMIT = 20;

	private ?EmailAccount $account = null;

	private bool $accountLoaded = false;

	private ?EmailBodyReader $reader = null;

	/**
	 * @var array<string, array{0: int, 1: int}> The modSeqs of the account at the last {@see getNotification()}, by folder
	 */
	private array $sinkModSeqs = [];

	/**
	 * @var array<string, string> What {@see getNotification()} returned last, by folder
	 */
	private array $sinkStates = [];

	/**
	 * Whether the user chose the e-mail module as mail client and may use it
	 */
	public static function isChosen(): bool
	{
		if (!\go\core\model\Module::isAvailableFor('community', 'email')) {
			return false;
		}
		$user = go()->getAuthState()?->getUser(['mailSettings']);
		return isset($user->mailSettings) && $user->mailSettings->mailClient === UserSettings::CLIENT_EMAIL;
	}

	/**
	 * The account of the sync settings, when the user may read it
	 */
	public function account(): ?EmailAccount
	{
		if (!$this->accountLoaded) {
			$this->accountLoaded = true;
			$user = go()->getAuthState()?->getUser(['syncSettings']);
			$accountId = $user && $user->syncSettings ? $user->syncSettings->account_id : null;
			$account = !empty($accountId) ? EmailAccount::findById($accountId) : null;
			if ($account && $account->hasPermissionLevel(Acl::LEVEL_READ)) {
				$this->account = $account;
			} else {
				ZLog::Write(LOGLEVEL_INFO, 'EmailStore: no e-mail account in the sync settings that the user may read');
			}
		}
		return $this->account;
	}

	/**
	 * A mailbox of the account
	 */
	public function mailbox($folderId): ?Mailbox
	{
		$account = $this->account();
		if (!$account || !is_scalar($folderId) || !ctype_digit((string) $folderId)) {
			return null;
		}
		$mailbox = Mailbox::findById($folderId);
		return $mailbox && $mailbox->emailAccountId === $account->id ? $mailbox : null;
	}

	/**
	 * A message in a mailbox of the account
	 */
	private function email($folderId, $id): ?Email
	{
		$mailbox = $this->mailbox($folderId);
		if (!$mailbox || !is_scalar($id) || !ctype_digit((string) $id)) {
			return null;
		}
		$email = Email::findById($id);
		return $email && isset($email->getMailboxIds()[$mailbox->id]) ? $email : null;
	}

	/**
	 * The account, when the user has the permission level on it
	 *
	 * @throws StatusException
	 */
	private function accountWithLevel(int $level, int $status): EmailAccount
	{
		$account = $this->account();
		if (!$account || !$account->hasPermissionLevel($level)) {
			throw new StatusException("EmailStore: the user may not change the messages of this e-mail account", $status);
		}
		return $account;
	}

	private function reader(): EmailBodyReader
	{
		return $this->reader ??= new EmailBodyReader();
	}

	public function Logoff()
	{
		$this->reader?->close();
		$this->reader = null;
		return true;
	}

	public function GetExporter($folderid = false)
	{
		return $folderid === false ? parent::GetExporter() : new EmailChanges($this, (string) $folderid);
	}

	public function GetImporter($folderid = false)
	{
		return $folderid === false ? parent::GetImporter() : new EmailChanges($this, (string) $folderid);
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * Folders
	 *----------------------------------------------------------------------------------------------------------------*/

	/**
	 * @return array<int, array{id: string, parent: string, mod: string}>
	 */
	public function GetFolderList()
	{
		$account = $this->account();
		if (!$account) {
			return [];
		}
		$folders = [];
		foreach ($this->mailboxRows() as $row) {
			$folders[] = ['id' => (string) $row['id'], 'parent' => (string) ($row['parentId'] ?? '0'), 'mod' => $row['name']];
		}
		return $folders;
	}

	/**
	 * @return array<int, array{id: int, parentId: ?int, name: string, role: ?string}>
	 */
	private function mailboxRows(?int $id = null): array
	{
		$query = (new Query())
			->select('id, parentId, name, role')
			->from('email_mailbox')
			->where('emailAccountId', '=', $this->account()->id)
			->orderBy(['sortOrder' => 'ASC', 'name' => 'ASC'])
			->fetchMode(PDO::FETCH_ASSOC);
		if (isset($id)) {
			$query->andWhere('id', '=', $id);
		}
		return $query->all();
	}

	public function GetFolder($id)
	{
		if (!$this->account() || !is_scalar($id) || !ctype_digit((string) $id)) {
			return false;
		}
		$row = $this->mailboxRows((int) $id)[0] ?? null;
		if (!$row) {
			return false;
		}
		$folder = new SyncFolder();
		$folder->serverid = (string) $row['id'];
		$folder->parentid = (string) ($row['parentId'] ?? '0');
		$folder->displayname = $row['name'];
		$folder->type = self::FOLDER_TYPES[$row['role'] ?? ''] ?? SYNC_FOLDER_TYPE_USER_MAIL;
		return $folder;
	}

	/**
	 * Create a folder, or rename or move one, from the phone, with Mailbox/set like the web client
	 *
	 * Mailbox/set checks the permission ("Use account") and that a folder with a role, like the inbox, isn't renamed.
	 *
	 * @param string $folderid The parent, "0" for the top level
	 * @param string|false $oldid The folder to change, empty to create one
	 * @return array{id: string, parent: string, mod: string} The stat of the folder
	 * @throws StatusException
	 */
	public function ChangeFolder($folderid, $oldid, $displayname, $type)
	{
		$account = $this->account();
		if (!$account) {
			throw new StatusException("EmailStore: no e-mail account", SYNC_FSSTATUS_SERVERERROR);
		}
		$parentId = empty($folderid) || (string) $folderid === '0' ? null : (string) $folderid;
		if (isset($parentId) && !$this->mailbox($parentId)) {
			throw new StatusException("EmailStore: parent folder " . $parentId . " not found", SYNC_FSSTATUS_PARENTNOTFOUND);
		}
		$name = trim((string) $displayname);
		$mailbox = empty($oldid) ? null : $this->mailbox($oldid);
		if (!empty($oldid) && !$mailbox) {
			throw new StatusException("EmailStore: folder " . $oldid . " not found", SYNC_FSSTATUS_FOLDERDOESNOTEXIST);
		}
		if ($this->siblingExists($parentId, $name, $mailbox?->id)) {
			throw new StatusException("EmailStore: a folder with this name exists already", SYNC_FSSTATUS_FOLDEREXISTS);
		}

		$controller = new MailboxController();
		if (!$mailbox) {
			$result = $controller->set(['create' => ['f' => ['emailAccountId' => $account->id, 'parentId' => $parentId, 'name' => $name]]]);
			$error = $result['notCreated']['f'] ?? null;
			$id = $result['created']['f']['id'] ?? null;
		} else {
			$patch = [];
			if ($name !== $mailbox->name) {
				$patch['name'] = $name;
			}
			if ($parentId !== $mailbox->parentId) {
				$patch['parentId'] = $parentId;
			}
			$error = null;
			if ($patch) {
				$result = $controller->set(['update' => [$mailbox->id => $patch]]);
				$error = $result['notUpdated'][$mailbox->id] ?? null;
			}
			$id = $mailbox->id;
		}
		if ($error || !isset($id)) {
			throw new StatusException("EmailStore: the folder could not be saved: " . ($error->description ?? $error->type ?? ''), self::folderStatus($error));
		}
		return $this->StatFolder($id);
	}

	/**
	 * Delete a folder from the phone: it's moved into the trash, with its subfolders and messages, with Mailbox/set like
	 * the web client
	 *
	 * A folder in the trash, or of an account without one, is deleted with its subfolders and messages. When the trash
	 * has a folder with the same name, the moved folder gets a number, like "Projects (2)".
	 *
	 * @throws StatusException
	 */
	public function DeleteFolder($id, $parentid)
	{
		$mailbox = $this->mailbox($id);
		if (!$mailbox) {
			throw new StatusException("EmailStore: folder " . $id . " not found", SYNC_FSSTATUS_FOLDERDOESNOTEXIST);
		}
		$trashId = $this->mailboxIdWithRole('trash');
		$controller = new MailboxController();

		if (isset($trashId) && $mailbox->getRole() === null && !$this->isInMailbox((int) $mailbox->id, $trashId)) {
			$name = $mailbox->name;
			for ($i = 2; $this->siblingExists((string) $trashId, $name, $mailbox->id); $i++) {
				$name = $mailbox->name . ' (' . $i . ')';
			}
			$patch = ['parentId' => (string) $trashId];
			if ($name !== $mailbox->name) {
				$patch['name'] = $name;
			}
			$result = $controller->set(['update' => [$mailbox->id => $patch]]);
			$error = $result['notUpdated'][$mailbox->id] ?? null;
			if ($error) {
				throw new StatusException("EmailStore: the folder could not be moved to the trash: " . ($error->description ?? $error->type), self::folderStatus($error));
			}
			return true;
		}

		// the deepest first: a mailbox with mailboxes in it can't be deleted
		$ids = array_reverse($this->descendantIds((int) $mailbox->id));
		$ids[] = $mailbox->id;
		$result = $controller->set(['destroy' => array_map('strval', $ids), 'onDestroyRemoveEmails' => true]);
		foreach ($result['notDestroyed'] ?? [] as $error) {
			throw new StatusException("EmailStore: the folder could not be deleted: " . ($error->description ?? $error->type), self::folderStatus($error));
		}
		return true;
	}

	/**
	 * Whether a mailbox is in another one, at any level
	 */
	private function isInMailbox(int $mailboxId, int $ancestorId): bool
	{
		$seen = [];
		$id = $mailboxId;
		while ($id && !isset($seen[$id])) {
			$seen[$id] = true;
			$id = (int) (new Query())
				->selectSingleValue('parentId')
				->from('email_mailbox')
				->where(['id' => $id, 'emailAccountId' => $this->account()->id])
				->single();
			if ($id === $ancestorId) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The IDs of the mailboxes in a mailbox, at all levels, the higher levels first
	 *
	 * @return string[]
	 */
	private function descendantIds(int $mailboxId): array
	{
		$ids = [];
		$parents = [$mailboxId];
		while ($parents) {
			$children = (new Query())
				->selectSingleValue('id')
				->from('email_mailbox')
				->where(['emailAccountId' => $this->account()->id, 'parentId' => $parents])
				->all();
			$ids = array_merge($ids, $children);
			$parents = $children;
		}
		return $ids;
	}

	private function siblingExists(?string $parentId, string $name, ?string $exceptId): bool
	{
		$query = (new Query())
			->selectSingleValue('id')
			->from('email_mailbox')
			->where(['emailAccountId' => $this->account()->id, 'name' => $name])
			->andWhere('parentId', isset($parentId) ? '=' : 'IS', $parentId);
		if (isset($exceptId)) {
			$query->andWhere('id', '!=', $exceptId);
		}
		return (bool) $query->single();
	}

	/**
	 * The FolderSync status of an error of Mailbox/set
	 */
	private static function folderStatus(?SetError $error): int
	{
		return match (true) {
			$error === null => SYNC_FSSTATUS_SERVERERROR,
			$error->type === 'notFound' => SYNC_FSSTATUS_FOLDERDOESNOTEXIST,
			$error->type === 'forbidden' && str_contains((string) $error->description, 'role') => SYNC_FSSTATUS_SYSTEMFOLDER,
			in_array('parentId', $error->properties ?? [], true) => SYNC_FSSTATUS_PARENTNOTFOUND,
			default => SYNC_FSSTATUS_SERVERERROR,
		};
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * Messages
	 *----------------------------------------------------------------------------------------------------------------*/

	/**
	 * The messages of a mailbox with the bits of their keywords ({@see KEYWORD_BITS}), the newest first
	 *
	 * @param int $cutoff Only messages received since this Unix time, 0 for all
	 * @param int[]|null $ids Only these messages
	 * @return array<int, int> Bits by e-mail ID
	 */
	public function listMessages(int $mailboxId, int $cutoff, ?array $ids = null): array
	{
		if ($ids === []) {
			return [];
		}
		$bits = "COALESCE(BIT_OR(CASE k.keyword";
		foreach (self::KEYWORD_BITS as $keyword => $bit) {
			$bits .= " WHEN '" . $keyword . "' THEN " . $bit;
		}
		$bits .= " ELSE 0 END), 0)";

		$result = [];
		foreach ($ids === null ? [null] : array_chunk($ids, 1000) as $chunk) {
			$query = (new Query())
				->select('m.emailId, ' . $bits . ' AS bits, MAX(e.receivedAt) AS receivedAt')
				->from('email_map', 'm')
				->join('email_email', 'e', 'e.id = m.emailId')
				->join('email_keyword', 'k', "k.emailId = m.emailId AND k.keyword IN ('" . implode("', '", array_keys(self::KEYWORD_BITS)) . "')", 'LEFT')
				->where('m.mailboxId', '=', $mailboxId)
				->groupBy(['m.emailId'])
				->orderBy(['receivedAt' => 'DESC'])
				->fetchMode(PDO::FETCH_ASSOC);
			if ($cutoff) {
				$query->andWhere('e.receivedAt', '>=', new DateTime('@' . $cutoff));
			}
			if ($chunk !== null) {
				$query->andWhere('m.emailId', 'IN', $chunk);
			}
			foreach ($query as $row) {
				$result[(int) $row['emailId']] = (int) $row['bits'];
			}
		}
		return $result;
	}

	public function GetMessageList($folderid, $cutoffdate)
	{
		$mailbox = $this->mailbox($folderid);
		if (!$mailbox) {
			return false;
		}
		$messages = [];
		foreach ($this->listMessages((int) $mailbox->id, (int) $cutoffdate) as $id => $bits) {
			$messages[] = self::stat($id, $bits);
		}
		return $messages;
	}

	/**
	 * @return array{id: string, mod: int, flags: int, star: int, bits: int}
	 */
	private static function stat(int|string $id, int $bits): array
	{
		return ['id' => (string) $id, 'mod' => $bits, 'flags' => $bits & self::SEEN ? 1 : 0, 'star' => $bits & self::FLAGGED ? 1 : 0, 'bits' => $bits];
	}

	public function StatMessage($folderid, $id)
	{
		$mailbox = $this->mailbox($folderid);
		if (!$mailbox || !is_scalar($id) || !ctype_digit((string) $id)) {
			return false;
		}
		$bits = $this->listMessages((int) $mailbox->id, 0, [(int) $id]);
		return isset($bits[(int) $id]) ? self::stat($id, $bits[(int) $id]) : false;
	}

	/**
	 * A message for the phone
	 *
	 * The body is HTML, text or the whole MIME source, as the phone prefers. An encrypted or signed message stays as it
	 * is in the MIME source, so a phone with the certificate decrypts it itself: the server never sends decrypted
	 * content.
	 *
	 * @param ContentParameters $contentparameters
	 * @return SyncMail|false False when the message isn't there anymore
	 */
	public function GetMessage($folderid, $id, $contentparameters)
	{
		$email = $this->email($folderid, $id);
		if (!$email) {
			return false;
		}

		try {
			$imapMessage = $this->reader()->findMessage($email);
		} catch (Throwable $e) {
			ErrorHandler::logException($e, "EmailStore: reading e-mail " . $email->id . " failed");
			return false;
		}
		if (!$imapMessage) {
			return false;
		}
		$parts = BodyParts::fromMessage($imapMessage);

		$message = new SyncMail();
		$message->datereceived = $email->receivedAt?->format('U');
		$message->subject = $email->subject;
		$keywords = (array) $email->getKeywords();
		$message->read = isset($keywords['$seen']) ? 1 : 0;
		$message->flag = new SyncMailFlags();
		if (isset($keywords['$flagged'])) {
			$message->flag->flagstatus = SYNC_FLAGSTATUS_ACTIVE;
			$message->flag->flagtype = "Flag for follow up";
		} else {
			$message->flag->flagstatus = SYNC_FLAGSTATUS_CLEAR;
		}
		$message->from = self::addressList($email->getFrom())[0] ?? '';
		$message->to = self::addressList($email->getTo());
		$message->cc = self::addressList($email->getCc());
		$message->reply_to = self::addressList($email->getReplyTo());
		if (Request::GetProtocolVersion() >= 16.0) {
			// a draft can be changed and sent from the phone, see saveDraft()
			$message->isdraft = isset($keywords['$draft']) ? 1 : 0;
			if ($message->isdraft) {
				$message->bcc = self::addressList($email->getBcc());
			}
		}
		$message->displayto = $email->getTo()[0]['name'] ?? $email->getTo()[0]['email'] ?? null;
		$message->importance = 1;
		$message->messageclass = "IPM.Note";
		$message->internetcpid = INTERNET_CPID_UTF8;

		$bodyType = GoSyncUtils::getBodyPreferenceMatch($contentparameters->GetBodyPreference(), [SYNC_BODYPREFERENCE_MIME, SYNC_BODYPREFERENCE_PLAIN, SYNC_BODYPREFERENCE_HTML]);
		// only the bodies that the phone gets are fetched
		$values = $parts ? EmailBodyReader::readParts($parts,
			fn(SinglePart $part) => EmailBodyReader::partBlobId((string) $email->id, $part->partNumber),
			['textBody', 'htmlBody', 'attachments', 'bodyValues'],
			['fetchTextBodyValues' => $bodyType === SYNC_BODYPREFERENCE_PLAIN, 'fetchHTMLBodyValues' => $bodyType === SYNC_BODYPREFERENCE_HTML]) : [];

		if ($bodyType === SYNC_BODYPREFERENCE_MIME) {
			$body = $imapMessage->getSource();
		} else {
			$body = self::body($values, $bodyType === SYNC_BODYPREFERENCE_HTML) .
				self::tooBigNote($values['attachments'] ?? [], $bodyType === SYNC_BODYPREFERENCE_HTML);
		}
		$truncSize = Utils::GetTruncSize($contentparameters->GetTruncation());

		if (Request::GetProtocolVersion() >= 12.0) {
			$message->contentclass = "urn:content-classes:message";
			$message->asbody = new SyncBaseBody();
			$message->asbody->type = $bodyType;
			$message->asbody->truncated = 0;
			if ($bodyType !== SYNC_BODYPREFERENCE_MIME && $truncSize && strlen($body) > $truncSize) {
				$body = Utils::Utf8_truncate($body, $truncSize);
				$message->asbody->truncated = 1;
			}
			$message->asbody->estimatedDataSize = strlen($body);
			$message->asbody->data = StringStreamWrapper::Open($body);
			$preference = $contentparameters->BodyPreference($bodyType);
			if (Request::GetProtocolVersion() >= 14.0 && $preference && $preference->GetPreview()) {
				$message->asbody->preview = Utils::Utf8_truncate((string) $email->preview, $preference->GetPreview());
			}
			$message->asattachments = $this->attachments($email, $values['attachments'] ?? [], $bodyType !== SYNC_BODYPREFERENCE_PLAIN ? $body : null);
		} else if ($bodyType === SYNC_BODYPREFERENCE_MIME) {
			$message->mimedata = $body;
			$message->mimesize = strlen($body);
			$message->mimetruncated = 0;
		} else {
			$message->bodytruncated = 0;
			if ($truncSize && strlen($body) > $truncSize) {
				$body = Utils::Utf8_truncate($body, $truncSize);
				$message->bodytruncated = 1;
			}
			$message->body = $body;
			$message->bodysize = strlen($body);
		}

		if (!$this->isSentFolder($folderid)) {
			$this->applyInvitation($message, $parts);
		}

		return $message;
	}

	/**
	 * Addresses as the phone takes them: "Name" <email>
	 *
	 * @param array{name: ?string, email: string}[]|null $addresses
	 * @return string[]
	 */
	private static function addressList(?array $addresses): array
	{
		return array_map(fn(array $a) => empty($a['name']) ? $a['email'] : '"' . str_replace('"', '', $a['name']) . '" <' . $a['email'] . '>', $addresses ?? []);
	}

	/**
	 * The body as HTML or text, from the values of Email/get
	 */
	private static function body(array $values, bool $html): string
	{
		$body = '';
		foreach ($values[$html ? 'htmlBody' : 'textBody'] ?? [] as $part) {
			$value = $values['bodyValues'][$part['partId']]['value'] ?? null;
			if (!isset($value)) {
				continue;
			}
			$isHtml = $part['type'] === 'text/html';
			if ($html) {
				$body .= $isHtml ? $value : nl2br(htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
			} else {
				$body .= $isHtml ? StringUtil::htmlToText($value) : $value;
			}
		}
		return $body;
	}

	/**
	 * The attachments for the phone. They're fetched by {@see GetAttachmentData()}.
	 *
	 * @param array $parts The attachments of Email/get
	 * @param string|null $body The HTML or MIME body, to find the inline images in
	 * @return SyncBaseAttachment[]
	 */
	private function attachments(Email $email, array $parts, ?string $body): array
	{
		$attachments = [];
		foreach ($parts as $part) {
			$section = EmailBodyReader::sectionOf((string) $part['partId']);
			if (!isset($section) || $part['type'] === 'text/calendar' || (int) $part['size'] > self::maxAttachmentSize()) {
				// an invitation is the meeting request, see applyInvitation(); a big one is in the note, see tooBigNote()
				continue;
			}
			$attachment = new SyncBaseAttachment();
			$attachment->displayname = $part['name'] ?? ('part-' . $section);
			$attachment->filereference = $email->id . ':' . $section;
			$attachment->method = 1;
			$attachment->estimatedDataSize = (int) $part['size'];
			$inline = !empty($part['cid']) && isset($body) && str_contains($body, (string) $part['cid']);
			$attachment->contentid = $inline ? $part['cid'] : null;
			$attachment->isinline = $inline;
			$attachments[] = $attachment;
		}
		return $attachments;
	}

	/**
	 * The size above which attachments aren't synchronized: "zpush2_max_attachmentsize" in config.php, 100 MB by default,
	 * as for {@see MailStore}
	 */
	private static function maxAttachmentSize(): int
	{
		return (int) (go()->getConfig()['zpush2_max_attachmentsize'] ?? 0) ?: 104857600;
	}

	/**
	 * A note below the body with the attachments that are too big to synchronize, like {@see MailStore} adds
	 *
	 * @param array $parts The attachments of Email/get
	 */
	private static function tooBigNote(array $parts, bool $html): string
	{
		$lines = [];
		foreach ($parts as $part) {
			if ((int) $part['size'] > self::maxAttachmentSize() && $part['type'] !== 'text/calendar') {
				$lines[] = '- ' . ($part['name'] ?? $part['type']) . ' (' . \GO\Base\Util\Number::formatSize((int) $part['size']) . ')';
			}
		}
		if (!$lines) {
			return '';
		}
		$note = "\r\n\r\n" . go()->t("The following attachments were too big to synchronize", "legacy", "sync") . ":\r\n" . implode("\r\n", $lines) . "\r\n";
		return $html ? nl2br(htmlspecialchars($note, ENT_QUOTES | ENT_HTML5, 'UTF-8')) : $note;
	}

	/**
	 * Show an invitation as a meeting request, see {@see MailStore::applyInvitation()}
	 */
	private function applyInvitation(SyncMail $message, ?BodyParts $parts): void
	{
		try {
			$vcalendar = self::invitation($parts);
			if ($vcalendar) {
				MailStore::applyInvitation($message, $vcalendar);
			}
		} catch (Throwable $e) {
			ZLog::Write(LOGLEVEL_WARN, 'EmailStore: the invitation of "' . $message->subject . '" could not be read: ' . $e->getMessage());
		}
	}

	/**
	 * The VCALENDAR of the first text/calendar attachment of a message
	 */
	private static function invitation(?BodyParts $parts): ?VCalendar
	{
		foreach ($parts?->attachments ?? [] as $part) {
			if (strtolower($part->getContentType()) !== 'text/calendar') {
				continue;
			}
			$vcalendar = \Sabre\VObject\Reader::read($part->getDataDecoded(), \Sabre\VObject\Reader::OPTION_FORGIVING);
			return $vcalendar instanceof VCalendar && isset($vcalendar->vevent) ? $vcalendar : null;
		}
		return null;
	}

	private function isSentFolder($folderId): bool
	{
		return $this->mailbox($folderId)?->getRole() === 'sent';
	}

	/**
	 * Read flag and flag (star) from the phone
	 *
	 * @param SyncMail $message
	 * @return array|false The stat of the message
	 * @throws StatusException
	 */
	public function ChangeMessage($folderid, $id, $message, $contentParameters)
	{
		$email = $this->email($folderid, $id);
		if (!$email) {
			throw new StatusException("EmailStore: message " . $id . " not found", SYNC_STATUS_OBJECTNOTFOUND);
		}
		$changes = [];
		if (isset($message->read)) {
			$changes['$seen'] = (bool) $message->read;
		}
		if (isset($message->flag)) {
			$changes['$flagged'] = isset($message->flag->flagstatus) && (int) $message->flag->flagstatus === SYNC_FLAGSTATUS_ACTIVE;
		}
		$this->setKeywords($email, $changes);
		return $this->StatMessage($folderid, $id);
	}

	public function SetReadFlag($folderid, $id, $flags, $contentParameters)
	{
		$email = $this->email($folderid, $id);
		if (!$email) {
			return false;
		}
		$this->setKeywords($email, ['$seen' => (bool) $flags]);
		return true;
	}

	/**
	 * Add or remove keywords, like Email/set does
	 *
	 * Marking as read and flagging need "Delegated" on the account, marking as unread "Use account", as for
	 * {@see Mailbox::getMyRights()}.
	 *
	 * @param array<string, bool> $changes Keyword => whether the message has it
	 * @throws StatusException
	 */
	public function setKeywords(Email $email, array $changes): void
	{
		$new = self::newKeywords($email, $changes);
		if (!isset($new)) {
			return;
		}
		$level = ($changes['$seen'] ?? true) ? EmailAccount::LEVEL_DELEGATED : EmailAccount::LEVEL_USE;
		$account = $this->accountWithLevel($level, SYNC_STATUS_SYNCCANNOTBECOMPLETED);
		$this->write($account, fn(EmailWriter $writer) => $writer->setKeywords([(int) $email->id => $new]));
	}

	/**
	 * The keywords of a message after the changes, sorted as {@see EmailWriter::setKeywords()} takes them
	 *
	 * @param array<string, bool> $changes Keyword => whether the message has it
	 * @return string[]|null Null when they don't change
	 */
	private static function newKeywords(Email $email, array $changes): ?array
	{
		$keywords = array_keys((array) $email->getKeywords());
		$new = $keywords;
		foreach ($changes as $keyword => $has) {
			$new = $has ? array_merge($new, [$keyword]) : array_diff($new, [$keyword]);
		}
		$new = array_values(array_unique($new));
		sort($new);
		return $new == $keywords ? null : $new;
	}

	/**
	 * Change messages with the writer and write the changes to the change log
	 *
	 * @param Closure(EmailWriter): array<int, SetError> $change
	 * @throws StatusException When the change failed
	 */
	private function write(EmailAccount $account, Closure $change, int $status = SYNC_STATUS_SYNCCANNOTBECOMPLETED): void
	{
		$writer = new EmailWriter($account);
		try {
			$errors = $change($writer);
			$writer->getIndex()->flush();
		} catch (Throwable $e) {
			ErrorHandler::logException($e, "EmailStore: changing messages of account " . $account->id . " failed");
			throw new StatusException("EmailStore: the mail server could not be changed", $status);
		} finally {
			$writer->close();
		}
		if ($errors) {
			$error = reset($errors);
			throw new StatusException("EmailStore: " . ($error->description ?? $error->type), $status);
		}
	}

	/**
	 * Empty a folder from the phone, like "Empty trash": its messages are deleted for good
	 *
	 * A message that is in another mailbox too, like a label on Gmail, is only taken out of this one. With
	 * $includeSubfolders the folders in it are deleted with their messages.
	 *
	 * @throws StatusException
	 */
	public function EmptyFolder($folderid, $includeSubfolders = true)
	{
		$mailbox = $this->mailbox($folderid);
		if (!$mailbox) {
			throw new StatusException("EmailStore: folder " . $folderid . " not found", SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}
		$account = $this->accountWithLevel(EmailAccount::LEVEL_USE, SYNC_ITEMOPERATIONSSTATUS_DL_ACCESSDENIED);
		$mailboxId = (int) $mailbox->id;

		$emailIds = array_map('intval', (new Query())
			->selectSingleValue('emailId')
			->distinct()
			->from('email_map')
			->where(['mailboxId' => $mailboxId])
			->all());
		foreach (array_chunk($emailIds, 1000) as $chunk) {
			/** @var array<int, int[]> $otherMailboxIds By e-mail ID */
			$otherMailboxIds = [];
			$rows = (new Query())
				->select('emailId, mailboxId')
				->from('email_map')
				->where(['emailId' => $chunk])
				->andWhere('mailboxId', '!=', $mailboxId);
			foreach ($rows as $row) {
				$otherMailboxIds[(int) $row['emailId']][] = (int) $row['mailboxId'];
			}
			$destroyIds = array_values(array_diff($chunk, array_keys($otherMailboxIds)));
			$this->write($account, fn(EmailWriter $writer) => ($otherMailboxIds ? $writer->setMailboxes($otherMailboxIds) : [])
				+ ($destroyIds ? $writer->destroy($destroyIds) : []), SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
		}

		if ($includeSubfolders) {
			// the deepest first: a mailbox with mailboxes in it can't be deleted
			$ids = array_reverse($this->descendantIds($mailboxId));
			if ($ids) {
				$result = (new MailboxController())->set(['destroy' => array_map('strval', $ids), 'onDestroyRemoveEmails' => true]);
				foreach ($result['notDestroyed'] ?? [] as $error) {
					throw new StatusException("EmailStore: a folder in the folder could not be deleted: " . ($error->description ?? $error->type), SYNC_ITEMOPERATIONSSTATUS_SERVERERROR);
				}
			}
		}
		return true;
	}

	/**
	 * Accept, tentatively accept or decline the invitation of a message, from the phone's inbox
	 *
	 * The event is looked up in the user's calendars by the UID of the invitation, and added to the personal calendar
	 * when it isn't there yet ({@see Scheduler::eventOfInvitation()}). The response is saved and sent to the organizer by
	 * {@see CalendarStore::MeetingResponse()}, as for a response from the phone's calendar. Then the message is moved to
	 * the trash, like Exchange does.
	 *
	 * @param string $requestid The Email ID of the invitation
	 * @param string $folderid Its folder
	 * @param int $response 1 accepted, 2 tentative, 3 declined
	 * @param string|null $instanceId The occurrence of a series. Optional: Z-Push 2.8 doesn't pass it.
	 * @return string The ID of the event in the calendar
	 * @throws StatusException
	 */
	public function MeetingResponse($requestid, $folderid, $response, $instanceId = null)
	{
		if (!\go\core\model\Module::isAvailableFor('community', 'calendar')) {
			throw new StatusException("EmailStore: the calendar module isn't available", SYNC_MEETRESPSTATUS_SERVERERROR);
		}
		$email = $this->email($folderid, $requestid);
		if (!$email) {
			throw new StatusException("EmailStore: message " . $requestid . " not found", SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
		}
		try {
			$imapMessage = $this->reader()->findMessage($email);
			$vcalendar = $imapMessage ? self::invitation(BodyParts::fromMessage($imapMessage)) : null;
		} catch (Throwable $e) {
			ErrorHandler::logException($e, "EmailStore: reading the invitation of e-mail " . $email->id . " failed");
			throw new StatusException("EmailStore: the invitation could not be read", SYNC_MEETRESPSTATUS_MAILBOXERROR);
		}
		// the move to the trash below connects itself
		$this->Logoff();
		if (!$vcalendar) {
			throw new StatusException("EmailStore: message " . $requestid . " has no invitation", SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
		}

		$from = $email->getFrom()[0] ?? ['email' => '', 'name' => null];
		try {
			$event = Scheduler::eventOfInvitation($vcalendar, go()->getUserId(), (object) ['email' => $from['email'], 'name' => $from['name'] ?? null]);
		} catch (Throwable $e) {
			ErrorHandler::logException($e, "EmailStore: the invitation of e-mail " . $email->id . " could not be put in the calendar");
			throw new StatusException("EmailStore: the invitation could not be put in the calendar", SYNC_MEETRESPSTATUS_SERVERERROR);
		}
		if (!$event) {
			throw new StatusException("EmailStore: message " . $requestid . " is no invitation for the user", SYNC_MEETRESPSTATUS_INVALIDMEETREQ);
		}

		$eventId = (string) (new CalendarStore())->MeetingResponse($event->id, $event->calendarId, $response, $instanceId);

		try {
			$this->DeleteMessage($folderid, $requestid, null);
		} catch (StatusException $e) {
			ZLog::Write(LOGLEVEL_WARN, "EmailStore: the invitation " . $requestid . " stays in its folder: " . $e->getMessage());
		}
		return $eventId;
	}

	/**
	 * Delete a message: move it to the trash, or delete it when it's in the trash or there is none
	 */
	public function DeleteMessage($folderid, $id, $contentParameters)
	{
		$email = $this->email($folderid, $id);
		if (!$email) {
			return false;
		}
		$account = $this->accountWithLevel(EmailAccount::LEVEL_USE, SYNC_STATUS_SYNCCANNOTBECOMPLETED);
		$trashId = $this->mailboxIdWithRole('trash');
		if (isset($trashId) && (string) $trashId !== (string) $folderid) {
			$keywords = self::newKeywords($email, ['$seen' => true]);
			$this->write($account, fn(EmailWriter $writer) => (isset($keywords) ? $writer->setKeywords([(int) $email->id => $keywords]) : [])
				+ $writer->setMailboxes([(int) $email->id => [$trashId]]));
		} else {
			$this->write($account, fn(EmailWriter $writer) => $writer->destroy([(int) $email->id]));
		}
		return true;
	}

	/**
	 * Move a message to another mailbox of the account. It keeps its ID, and its other mailboxes, like Gmail labels.
	 *
	 * @return string The ID of the message
	 * @throws StatusException
	 */
	public function MoveMessage($folderid, $id, $newfolderid, $contentParameters)
	{
		$email = $this->email($folderid, $id);
		if (!$email) {
			throw new StatusException("EmailStore: message " . $id . " not found", SYNC_MOVEITEMSSTATUS_INVALIDSOURCEID);
		}
		$target = $this->mailbox($newfolderid);
		if (!$target) {
			throw new StatusException("EmailStore: folder " . $newfolderid . " not found", SYNC_MOVEITEMSSTATUS_INVALIDDESTID);
		}
		$account = $this->accountWithLevel(EmailAccount::LEVEL_USE, SYNC_MOVEITEMSSTATUS_CANNOTMOVE);
		$mailboxIds = array_map('intval', array_keys($email->getMailboxIds()));
		$mailboxIds = array_values(array_unique(array_merge(array_diff($mailboxIds, [(int) $folderid]), [(int) $target->id])));
		$this->write($account, fn(EmailWriter $writer) => $writer->setMailboxes([(int) $email->id => $mailboxIds]), SYNC_MOVEITEMSSTATUS_CANNOTMOVE);
		return (string) $email->id;
	}

	private function mailboxIdWithRole(string $role): ?int
	{
		$id = (new Query())
			->selectSingleValue('id')
			->from('email_mailbox')
			->where(['emailAccountId' => $this->account()->id, 'role' => $role])
			->single();
		return $id ? (int) $id : null;
	}

	public function GetAttachmentData($attname)
	{
		// Z-Push strips everything but hex digits, ":" and "." from the GET parameter, which is enough for our references
		$reference = $_GET['AttachmentName'] ?? $attname;
		[$emailId, $section] = array_pad(explode(':', (string) $reference, 2), 2, '');
		$section = EmailBodyReader::sectionOf(str_replace('.', '_', $section));
		$blob = ctype_digit($emailId) && isset($section) && $this->account()
			? \go\modules\community\email\Module::get()->blobPart($emailId, str_replace('.', '_', $section))
			: null;
		if (!$blob) {
			throw new StatusException("EmailStore: attachment '" . $reference . "' not found", SYNC_ITEMOPERATIONSSTATUS_INVALIDATT);
		}
		$attachment = new SyncItemOperationsAttachment();
		$attachment->data = fopen($blob->path(), 'r');
		$attachment->contenttype = $blob->type;
		return $attachment;
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * Sending
	 *----------------------------------------------------------------------------------------------------------------*/

	/**
	 * Send a message from the phone, like the web client does: it's added to the sent folder and sent with
	 * EmailSubmission/set, so the events of other modules, like auto-linking, run too.
	 *
	 * The message is sent as the phone made it, which keeps a signed or encrypted message intact. A From that isn't an
	 * address of the account is replaced with the default identity. A SmartReply or SmartForward without ReplaceMime
	 * gets the original message below the text of the phone, and a forward also its attachments.
	 *
	 * @param SyncSendMail $sm
	 * @throws StatusException
	 */
	public function SendMail($sm)
	{
		$account = $this->accountWithLevel(EmailAccount::LEVEL_USE, SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		$source = is_resource($sm->mime) ? stream_get_contents($sm->mime) : (string) $sm->mime;
		$source = preg_replace("/\r?\n/", "\r\n", $source);

		$original = $this->original($sm);
		$forward = !empty($sm->forwardflag);

		$identity = $this->identity($account, self::fromAddress($source));
		if (!$identity) {
			throw new StatusException("EmailStore: e-mail account " . $account->id . " has no sender address", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}

		if (isset($original) && empty($sm->replacemime)) {
			$source = $this->withOriginal($source, $original, $identity, $forward);
		} else {
			$source = self::withFrom($source, $identity);
		}
		$this->submit($account, $source, $identity, $original, $forward);
		return true;
	}

	/**
	 * Send a message: put it in the sent folder and submit it with EmailSubmission/set
	 *
	 * @param Email|null $original The message it replies to or forwards, marked as answered or forwarded
	 * @throws StatusException
	 */
	private function submit(EmailAccount $account, string $source, Identity $identity, ?Email $original, bool $forward): void
	{
		$mailboxId = $this->mailboxIdWithRole('sent') ?? $this->mailboxIdWithRole('drafts');
		if (!isset($mailboxId)) {
			throw new StatusException("EmailStore: e-mail account " . $account->id . " has no sent or drafts folder", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}
		$emailId = $this->addMessage($account, $source, $mailboxId);

		$result = (new EmailSubmissionController())->set([
			'create' => ['s' => ['identityId' => (string) $identity->id, 'emailId' => (string) $emailId]],
		])->getArrayCopy();
		$submission = isset($result['created']['s']) ? EmailSubmission::findById($result['created']['s']['id']) : null;
		if (!$submission) {
			$error = $result['notCreated']['s'] ?? null;
			$this->deleteQuietly($account, $emailId);
			throw new StatusException("EmailStore: sending failed: " . ($error->description ?? $error->type ?? 'unknown error'), SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}

		if ($mailboxId !== $this->mailboxIdWithRole('sent')) {
			// no sent folder: the copy in the drafts folder isn't needed anymore
			$this->deleteQuietly($account, (int) $submission->getEmailId());
		}
		if (isset($original)) {
			try {
				$this->setKeywords($original, [$forward ? '$forwarded' : '$answered' => true]);
			} catch (Throwable $e) {
				ZLog::Write(LOGLEVEL_WARN, "EmailStore: the original message couldn't be marked as answered or forwarded: " . $e->getMessage());
			}
		}
	}

	/**
	 * Put a message in a mailbox of the account
	 *
	 * @throws StatusException
	 */
	private function addMessage(EmailAccount $account, string $source, int $mailboxId, array $keywords = ['$seen'], int $status = SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED): int
	{
		$blob = Blob::fromString($source);
		$blob->name = 'message.eml';
		$blob->type = 'message/rfc822';
		if (!$blob->save()) {
			throw new StatusException("EmailStore: the message could not be stored", $status);
		}
		$emailId = null;
		$this->write($account, function (EmailWriter $writer) use ($blob, $mailboxId, $source, $keywords, &$emailId) {
			$emailId = $writer->import($blob, [$mailboxId], $keywords, self::sentAt($source));
			return $emailId instanceof SetError ? [0 => $emailId] : [];
		}, $status);
		return $emailId;
	}

	/**
	 * When the phone sent the message, from its Date header. Now, without one or when the clock of the phone is more
	 * than a day off.
	 */
	private static function sentAt(string $source): DateTime
	{
		$date = self::headers($source)['date'] ?? null;
		$time = is_string($date) ? strtotime($date) : false;
		return $time !== false && abs($time - time()) < 86400 ? new DateTime('@' . $time) : new DateTime();
	}

	private function deleteQuietly(EmailAccount $account, int $emailId): void
	{
		try {
			$this->write($account, fn(EmailWriter $writer) => $writer->destroy([$emailId]));
		} catch (Throwable $e) {
			ZLog::Write(LOGLEVEL_WARN, "EmailStore: message " . $emailId . " could not be deleted: " . $e->getMessage());
		}
	}

	/**
	 * The message that the phone replies to or forwards
	 *
	 * @param SyncSendMail $sm
	 */
	private function original($sm): ?Email
	{
		if (!isset($sm->source)) {
			return null;
		}
		$folderId = $sm->source->folderid ?? null;
		$itemId = $sm->source->itemid ?? null;
		if (!isset($itemId) && isset($sm->source->longid)) {
			// a search result: "<folder>:<id>", see GetMailboxSearchResults()
			[$folderId, $itemId] = array_pad(explode(':', (string) $sm->source->longid, 2), 2, null);
			$folderId = isset($folderId) && str_contains($folderId, '/') ? substr($folderId, strpos($folderId, '/') + 1) : $folderId;
		}
		return isset($folderId, $itemId) ? $this->email($folderId, $itemId) : null;
	}

	/**
	 * The identity of the account with the address, or else the default identity
	 */
	private function identity(EmailAccount $account, ?string $address): ?Identity
	{
		$identities = Identity::find()->filter(['emailAccountId' => $account->id])->all();
		foreach ($identities as $identity) {
			if (isset($address) && strtolower($identity->getEmail()) === strtolower($address)) {
				return $identity;
			}
		}
		return array_values(array_filter($identities, fn(Identity $i) => $i->getIsDefault()))[0] ?? $identities[0] ?? null;
	}

	/**
	 * The header of a message, up to and with the empty line
	 */
	private static function header(string $source): string
	{
		$end = strpos($source, "\r\n\r\n");
		return $end === false ? $source : substr($source, 0, $end + 4);
	}

	/**
	 * The decoded headers of a message by lower case name
	 */
	private static function headers(string $source): array
	{
		$decoder = new MimeDecode(self::header($source));
		$decoder->includeBodies = false;
		$decoder->decodeHeaders = true;
		try {
			return (array) ($decoder->decodeToArray()->headers ?? []);
		} catch (Throwable $e) {
			return [];
		}
	}

	private static function fromAddress(string $source): ?string
	{
		$from = self::headers($source)['from'] ?? null;
		if (!is_string($from)) {
			return null;
		}
		$list = new AddressList($from);
		return count($list) === 1 ? $list[0]->getEmail() : null;
	}

	/**
	 * The message with the identity as From, when the phone sent it from another address
	 *
	 * Only the header changes, so a signed message stays valid: the signature covers the body.
	 */
	public static function withFrom(string $source, Identity $identity): string
	{
		if (strtolower((string) self::fromAddress($source)) === strtolower($identity->getEmail())) {
			return $source;
		}
		$header = self::header($source);
		$name = $identity->getName();
		$from = 'From: ' . ($name === '' ? '' : (preg_match('/^[\x20-\x7E]*$/', $name)
				? '"' . addcslashes($name, '"\\') . '" '
				: mb_encode_mimeheader($name, 'UTF-8', 'B') . ' ')) . '<' . $identity->getEmail() . ">\r\n";
		$count = 0;
		$header = preg_replace('/^From:.*\r\n(?:[ \t].*\r\n)*/mi', str_replace(['\\', '$'], ['\\\\', '\\$'], $from), $header, 1, $count);
		if (!$count) {
			$header = $from . $header;
		}
		return $header . substr($source, strlen(self::header($source)));
	}

	/**
	 * The message of the phone with the original below its text, for a SmartReply or SmartForward without ReplaceMime
	 *
	 * @throws StatusException
	 */
	private function withOriginal(string $source, Email $original, Identity $identity, bool $forward): string
	{
		$blob = Blob::fromString($source);
		$blob->name = 'message.eml';
		$blob->type = 'message/rfc822';
		if (!$blob->save()) {
			throw new StatusException("EmailStore: the message could not be stored", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}
		$parsed = EmailParser::parse([
			'blobIds' => [$blob->id],
			'properties' => ['to', 'cc', 'bcc', 'subject', 'textBody', 'htmlBody', 'attachments', 'bodyValues'],
			'fetchAllBodyValues' => true,
		])['parsed'][$blob->id] ?? null;
		if (!$parsed) {
			throw new StatusException("EmailStore: the message of the phone could not be read", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}

		$imapMessage = $this->reader()->findMessage($original);
		$parts = $imapMessage ? BodyParts::fromMessage($imapMessage) : null;
		$originalValues = $parts ? EmailBodyReader::readParts($parts,
			fn(SinglePart $part) => EmailBodyReader::partBlobId((string) $original->id, $part->partNumber),
			['htmlBody', 'textBody', 'attachments', 'bodyValues'],
			['fetchTextBodyValues' => true, 'fetchHTMLBodyValues' => true]) : [];

		$html = self::body($parsed, true) . '<br><br><blockquote type="cite">' . self::body($originalValues, true) . '</blockquote>';

		$attachments = [];
		foreach (array_merge($parsed['attachments'] ?? [], $forward ? ($originalValues['attachments'] ?? []) : []) as $part) {
			$attachments[] = array_filter([
				'blobId' => $part['blobId'],
				'type' => $part['type'],
				'name' => $part['name'],
				'disposition' => $part['disposition'] === 'inline' && !empty($part['cid']) ? 'inline' : 'attachment',
				'cid' => $part['disposition'] === 'inline' ? $part['cid'] : null,
			], fn($v) => $v !== null);
		}

		$email = [
			'from' => [['name' => $identity->getName(), 'email' => $identity->getEmail()]],
			'to' => $parsed['to'] ?? [],
			'cc' => $parsed['cc'] ?? [],
			'bcc' => $parsed['bcc'] ?? [],
			'subject' => (string) ($parsed['subject'] ?? ''),
			'htmlBody' => [['partId' => 'html', 'type' => 'text/html']],
			'bodyValues' => ['html' => ['value' => $html]],
			'attachments' => $attachments,
		];
		$messageId = $original->getMessageId()[0] ?? null;
		if (isset($messageId)) {
			if ($forward) {
				$email[DraftBuilder::FORWARDED_MESSAGE_ID] = [$messageId];
			} else {
				$references = array_values(array_diff($original->getReferences() ?? $original->getInReplyTo() ?? [], [$messageId]));
				$email['inReplyTo'] = [$messageId];
				$email['references'] = array_merge($references, [$messageId]);
			}
		}

		try {
			return file_get_contents(DraftBuilder::build($email, (int) $original->emailAccountId)->path());
		} catch (Throwable $e) {
			ErrorHandler::logException($e, "EmailStore: building a reply or forward failed");
			throw new StatusException("EmailStore: the reply or forward could not be made", SYNC_COMMONSTATUS_MAILSUBMISSIONFAILED);
		}
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * Drafts from the phone (ActiveSync 16)
	 *----------------------------------------------------------------------------------------------------------------*/

	/**
	 * Save a draft from the phone, and send it when the phone asks so
	 *
	 * A message on the IMAP server can't be changed, so a change replaces the draft with a new message, like in the web
	 * client: the next sync removes the old draft from the phone and adds the new one. What a change leaves out, like the
	 * body or the recipients, is kept from the old draft, and so are its attachments, except the ones the phone deletes.
	 * A draft with "send" is sent instead, through {@see submit()}, and the old draft is deleted.
	 *
	 * @param string|false $id The draft to change, false for a new one
	 * @return SyncMailResponse With the ID of a new draft, and the file references of the attachments the phone added
	 * @throws StatusException
	 */
	public function saveDraft(string $folderid, $id, SyncMail $message): SyncMailResponse
	{
		$account = $this->accountWithLevel(EmailAccount::LEVEL_USE, SYNC_STATUS_SYNCCANNOTBECOMPLETED);
		$draftsId = $this->mailboxIdWithRole('drafts');
		if (!isset($draftsId) || (string) $draftsId !== $folderid) {
			throw new StatusException("EmailStore: messages are only created in the drafts folder", SYNC_STATUS_SYNCCANNOTBECOMPLETED);
		}
		$old = null;
		if ($id) {
			$old = $this->email($folderid, $id);
			if (!$old) {
				throw new StatusException("EmailStore: draft " . $id . " not found", SYNC_STATUS_OBJECTNOTFOUND);
			}
		}
		$identity = $this->identity($account, null);
		if (!$identity) {
			throw new StatusException("EmailStore: e-mail account " . $account->id . " has no sender address", SYNC_STATUS_SYNCCANNOTBECOMPLETED);
		}

		$added = [];
		if (isset($message->asbody->type, $message->asbody->data) && (int) $message->asbody->type === SYNC_BODYPREFERENCE_MIME) {
			// iOS sends the whole message
			$source = self::withFrom(preg_replace("/\r?\n/", "\r\n", self::streamData($message->asbody->data)), $identity);
		} else {
			try {
				[$draft, $added] = $this->draftValues($message, $old, $identity);
				$blob = DraftBuilder::build($draft, (int) $account->id);
				$source = file_get_contents($blob->path());
			} catch (StatusException $e) {
				throw $e;
			} catch (Throwable $e) {
				ErrorHandler::logException($e, "EmailStore: building a draft failed");
				throw new StatusException("EmailStore: the draft could not be made", SYNC_STATUS_SYNCCANNOTBECOMPLETED);
			}
		}

		$response = new SyncMailResponse();
		if (!empty($message->send)) {
			$this->submit($account, $source, $identity, null, false);
			if ($old) {
				$this->deleteQuietly($account, (int) $old->id);
			}
			return $response;
		}

		$emailId = $this->addMessage($account, $source, $draftsId, ['$seen', '$draft'], SYNC_STATUS_SYNCCANNOTBECOMPLETED);
		if ($old) {
			$this->deleteQuietly($account, (int) $old->id);
		}
		if (!$id) {
			$response->serverid = (string) $emailId;
		}
		if ($added && isset($blob)) {
			$response->asattachments = self::addedAttachments($blob, $added, $emailId);
			$response->hasResponse = true;
		}
		return $response;
	}

	/**
	 * The Email properties of a draft for {@see DraftBuilder::build()}: those of the phone, and of the old draft for what
	 * the phone leaves out
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, array{name: string, cid: ?string}>} The properties, and the
	 *   attachments that the phone added by client ID
	 * @throws StatusException
	 */
	private function draftValues(SyncMail $message, ?Email $old, Identity $identity): array
	{
		$oldValues = [];
		if ($old) {
			$imapMessage = $this->reader()->findMessage($old);
			$parts = $imapMessage ? BodyParts::fromMessage($imapMessage) : null;
			$oldValues = $parts ? EmailBodyReader::readParts($parts,
				fn(SinglePart $part) => EmailBodyReader::partBlobId((string) $old->id, $part->partNumber),
				['htmlBody', 'textBody', 'attachments', 'bodyValues'],
				['fetchTextBodyValues' => true, 'fetchHTMLBodyValues' => true]) : [];
		}

		$draft = [
			'from' => [['name' => $identity->getName(), 'email' => $identity->getEmail()]],
			'to' => isset($message->to) ? self::parseAddresses($message->to) : ($old?->getTo() ?? []),
			'cc' => isset($message->cc) ? self::parseAddresses($message->cc) : ($old?->getCc() ?? []),
			'bcc' => isset($message->bcc) ? self::parseAddresses($message->bcc) : ($old?->getBcc() ?? []),
			'subject' => (string) ($message->subject ?? $old?->subject ?? ''),
		];
		if ($old?->getInReplyTo()) {
			$draft['inReplyTo'] = $old->getInReplyTo();
			$draft['references'] = $old->getReferences() ?? $old->getInReplyTo();
		}

		if (isset($message->asbody->data)) {
			$body = self::streamData($message->asbody->data);
			$html = (int) ($message->asbody->type ?? SYNC_BODYPREFERENCE_PLAIN) === SYNC_BODYPREFERENCE_HTML;
		} else {
			$body = self::body($oldValues, true);
			$html = true;
		}
		if ($html) {
			$draft['htmlBody'] = [['partId' => 'html', 'type' => 'text/html']];
			$draft['bodyValues'] = ['html' => ['value' => $body]];
		} else {
			$draft['textBody'] = [['partId' => 'text', 'type' => 'text/plain']];
			$draft['bodyValues'] = ['text' => ['value' => $body]];
		}

		// the attachments of the old draft, without the ones the phone deleted ("<emailId>:<section>", see attachments())
		$deleted = [];
		foreach ((array) ($message->asattachments ?? []) as $attachment) {
			if ($attachment instanceof SyncBaseAttachmentDelete && isset($old)) {
				[$emailId, $section] = array_pad(explode(':', (string) $attachment->filereference, 2), 2, null);
				if ($emailId === (string) $old->id && isset($section)) {
					$deleted[$section] = true;
				}
			}
		}
		$attachments = [];
		foreach ($oldValues['attachments'] ?? [] as $part) {
			$section = EmailBodyReader::sectionOf((string) $part['partId']);
			if (isset($section, $deleted[$section])) {
				continue;
			}
			$attachments[] = self::draftAttachment($part['blobId'], $part['type'], $part['name'], $part['disposition'] === 'inline' ? $part['cid'] : null);
		}

		$added = [];
		foreach ((array) ($message->asattachments ?? []) as $attachment) {
			if (!$attachment instanceof SyncBaseAttachmentAdd || !isset($attachment->content)) {
				continue;
			}
			$name = (string) ($attachment->displayname ?? 'attachment');
			$blob = Blob::fromString(self::streamData($attachment->content));
			$blob->name = $name;
			$blob->type = !empty($attachment->contenttype) ? (string) $attachment->contenttype : 'application/octet-stream';
			if (!$blob->save()) {
				throw new StatusException("EmailStore: an attachment could not be stored", SYNC_STATUS_SYNCCANNOTBECOMPLETED);
			}
			$cid = !empty($attachment->contentid) ? trim((string) $attachment->contentid, '<>') : null;
			$attachments[] = self::draftAttachment($blob->id, $blob->type, $name, $cid);
			if (isset($attachment->clientid)) {
				$added[(string) $attachment->clientid] = ['name' => $name, 'cid' => $cid];
			}
		}
		$draft['attachments'] = $attachments;
		return [$draft, $added];
	}

	private static function draftAttachment(string $blobId, ?string $type, ?string $name, ?string $cid): array
	{
		return array_filter([
			'blobId' => $blobId,
			'type' => $type,
			'name' => $name,
			'disposition' => !empty($cid) ? 'inline' : 'attachment',
			'cid' => !empty($cid) ? $cid : null,
		], fn($v) => $v !== null);
	}

	/**
	 * The file references of the attachments the phone added to a draft, by client ID
	 *
	 * They're found in the new message by name and content ID, in their order.
	 *
	 * @param array<string, array{name: string, cid: ?string}> $added
	 * @return SyncBaseAttachment[]
	 */
	private static function addedAttachments(Blob $blob, array $added, int $emailId): array
	{
		$parts = EmailParser::parse(['blobIds' => [$blob->id], 'properties' => ['attachments']])['parsed'][$blob->id]['attachments'] ?? [];
		$result = [];
		foreach ($added as $clientId => $attachment) {
			foreach ($parts as $i => $part) {
				if ($part['name'] === $attachment['name'] && ($part['cid'] ?? null) === $attachment['cid']) {
					unset($parts[$i]);
					$section = EmailBodyReader::sectionOf((string) $part['partId']);
					if (isset($section)) {
						$reference = new SyncBaseAttachment();
						$reference->clientid = $clientId;
						$reference->filereference = $emailId . ':' . $section;
						$result[] = $reference;
					}
					break;
				}
			}
		}
		return $result;
	}

	/**
	 * Addresses of the phone, which Z-Push splits at ", "
	 *
	 * @param string|string[] $value
	 * @return array{name: ?string, email: string}[]
	 */
	private static function parseAddresses(string|array $value): array
	{
		$list = new AddressList(is_array($value) ? implode(', ', $value) : $value);
		return array_map(fn($address) => ['name' => $address->getName(), 'email' => $address->getEmail()], $list->toArray());
	}

	/**
	 * @param resource|string $data
	 */
	private static function streamData($data): string
	{
		return is_resource($data) ? (string) stream_get_contents($data) : (string) $data;
	}

	/*------------------------------------------------------------------------------------------------------------------
	 * Search and push
	 *----------------------------------------------------------------------------------------------------------------*/

	public function SupportsType($searchtype)
	{
		return $searchtype === ISearchProvider::SEARCH_MAILBOX;
	}

	public function GetGALSearchResults($searchquery, $searchrange, $searchpicture)
	{
		return false;
	}

	/**
	 * Search the subjects and addresses in the index, like the web client, in one folder or all folders of the account
	 *
	 * @param ContentParameters $cpo
	 * @param string $prefix The backend key and delimiter, eg. "e/"
	 */
	public function GetMailboxSearchResults($cpo, $prefix = self::BACKEND_KEY . '/')
	{
		$account = $this->account();
		if (!$account) {
			return false;
		}
		$find = (bool) $cpo->GetFindSearchId();
		$range = $find ? $cpo->GetFindRange() : $cpo->GetSearchRange();
		$text = (string) ($find ? $cpo->GetFindFreeText() : $cpo->GetSearchFreeText());
		$folderId = $find ? $cpo->GetFindFolderid() : $cpo->GetSearchFolderid();
		if (is_string($folderId) && str_contains($folderId, '/')) {
			$folderId = substr($folderId, strpos($folderId, '/') + 1);
		}
		// eg. to:"Test" OR cc:"Test" OR from:"Test" OR subject:"Test" OR "Test"
		if (preg_match('/"([^"]+)"/', $text, $matches)) {
			$text = $matches[1];
		}

		// the text filter is matched with LIKE
		$filter = ['emailAccountId' => $account->id, 'text' => '%' . addcslashes($text, '%_\\') . '%'];
		if (!empty($folderId)) {
			if (!$this->mailbox($folderId)) {
				return false;
			}
			$filter['inMailbox'] = $folderId;
		}
		$data = $cpo->GetData();
		if (!empty($data['searchdatereceivedgreater'])) {
			$filter['after'] = (new DateTime($cpo->GetSearchValueGreater()))->format('c');
		}
		if (!empty($data['searchdatereceivedless'])) {
			$filter['before'] = (new DateTime($cpo->GetSearchValueLess()))->format('c');
		}

		$max = defined('SEARCH_MAXRESULTS') ? SEARCH_MAXRESULTS : 100;
		[$start, $end] = array_map('intval', array_pad(explode('-', (string) $range), 2, $max));
		$end = min($end, $start + $max);

		$query = Email::find(['id'])->filter($filter)->offset($start)->limit(max(0, $end - $start))->calcFoundRows();
		$ids = $query->fetchMode(PDO::FETCH_COLUMN, 0)->all();
		$total = $query->foundRows();

		$items = ['searchtotal' => $total, 'range' => $start . '-' . ($start + count($ids))];
		foreach ($ids as $id) {
			$mailboxId = $filter['inMailbox'] ?? array_key_first(Email::findById($id)->getMailboxIds());
			$items[] = [
				'class' => 'Email',
				'longid' => $prefix . $mailboxId . ':' . $id,
				'folderid' => $prefix . $mailboxId,
				'serverid' => (string) $id,
			];
		}
		return $items;
	}

	public function TerminateSearch($pid)
	{
		return true;
	}

	public function Disconnect()
	{
		return true;
	}

	public function getSinkEntityName(): ?string
	{
		return 'Email';
	}

	/**
	 * The state of a folder for the push connection (ChangesSink): it changes when a message of the folder changed
	 *
	 * The account is synced with the mail server once a minute while a phone waits, so new mail is pushed without
	 * waiting for the cron job.
	 */
	public function getNotification($folder = null)
	{
		$account = $this->account();
		$mailbox = $this->mailbox($folder);
		if (!$account || !$mailbox) {
			return 'none';
		}

		try {
			if (AccountSync::isWanted($account, self::PUSH_SYNC_SECONDS)) {
				(new AccountSync($account))->run(self::PUSH_SYNC_TIME_LIMIT);
			}
		} catch (Throwable $e) {
			ErrorHandler::logException($e, "EmailStore: syncing account " . $account->id . " failed");
		}

		$modSeqs = EmailChanges::accountModSeqs($account);
		$folder = (string) $folder;
		if (!isset($this->sinkStates[$folder])
			|| EmailChanges::mailboxChanged($account, (int) $mailbox->id, $this->sinkModSeqs[$folder], $modSeqs)) {
			$this->sinkStates[$folder] = implode(':', $modSeqs);
		}
		$this->sinkModSeqs[$folder] = $modSeqs;
		return $this->sinkStates[$folder];
	}
}
