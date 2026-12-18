<?php

namespace GO\Email\Mcp;

use GO\Email\Model\Account;
use GO\Email\Model\Alias;
use GO\Email\Model\ImapMessage;
use GO\Email\Model\SavedMessage;
use go\modules\community\email\write\AutoLinkTags;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Template;
use go\core\mail\Attachment;
use go\core\model\Acl;
use go\modules\community\addressbook\model\Contact;
use go\core\fs\Blob;
use go\core\mail\AddressList;
use go\core\mail\Message;
use go\core\util\StringUtil;
use go\modules\business\mcp\tool\ToolError;

/**
 * Save a draft in the Drafts folder of an e-mail account
 *
 * It's never sent: the user reviews and sends it in GroupOffice. The sender is one of the account's own aliases, never
 * an address chosen by the model. The e-mail template and the signature of the alias are added like the composer does.
 */
class Draft extends EmailTool
{
	/**
	 * Maximum total size of the attachments
	 */
	const MAX_ATTACHMENTS_SIZE = 26214400;

	/**
	 * Maximum size of the text or HTML of the message
	 */
	const MAX_BODY_SIZE = 1048576;

	/**
	 * Maximum number of links of a draft
	 */
	const MAX_LINKS = 20;

	public function getName(): string
	{
		return 'email_draft';
	}

	public function getTitle(): string
	{
		return 'Write an e-mail draft';
	}

	public function getDescription(): string
	{
		return 'Save an e-mail as a draft in the Drafts folder of an account. It is not sent: the user checks and sends '
			. 'it in GroupOffice. Write the message as "html" or as plain "text". The signature of the sender alias is '
			. 'added at the end, so don\'t write a signature yourself; email_mailboxes lists the aliases and their '
			. 'signatures. The default e-mail template of the account is used too, unless you give another "templateId" '
			. 'or "0" for none. A template often has its own greeting and closing around your message: check it with '
			. 'email_templates. For a reply, give "inReplyTo" with the mailbox and uid of the message. Attach files with '
			. 'the blobIds of create_blob. With "links" the message is linked to items, like a contact or project, when the '
			. 'user sends it, and the user sees the links in the composer.';
	}

	public function getInputSchema(): array
	{
		$addresses = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Addresses like "john@example.com" or "John Doe <john@example.com>"'];
		return [
			'type' => 'object',
			'properties' => [
				'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account, from email_mailboxes'],
				'aliasId' => ['type' => 'string', 'description' => 'ID of the alias of the account to send from, from email_mailboxes. Default: the default alias.'],
				'to' => $addresses,
				'cc' => $addresses,
				'bcc' => $addresses,
				'subject' => ['type' => 'string'],
				'text' => ['type' => 'string', 'description' => 'The message as plain text. With "html" it\'s the plain text version.'],
				'html' => ['type' => 'string', 'description' => 'The message as HTML, for the body element. Use inline styles: style elements, scripts and event handlers are removed.'],
				'signature' => ['type' => 'boolean', 'description' => 'Add the signature of the alias. Default: true.'],
				'templateId' => ['type' => 'string', 'description' => 'ID of an e-mail template from email_templates, or "0" for none. Default: the default template of the account.'],
				'inReplyTo' => [
					'type' => 'object',
					'description' => 'The message this is a reply to, in the same account',
					'properties' => [
						'mailbox' => ['type' => 'string'],
						'uid' => ['type' => 'integer']
					],
					'required' => ['mailbox', 'uid'],
					'additionalProperties' => false
				],
				'attachments' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'blobIds of create_blob'],
				'links' => [
					'type' => 'array',
					'maxItems' => self::MAX_LINKS,
					'description' => 'Items to link the message to when it is sent, like a contact or project. Find them with jmap_read. '
						. 'Needs "Link" with write access for this key.',
					'items' => [
						'type' => 'object',
						'properties' => [
							'toEntity' => ['type' => 'string', 'description' => 'Entity name of the item, like "Contact" or "Project3"'],
							'toId' => ['type' => 'string', 'description' => 'ID of the item']
						],
						'required' => ['toEntity', 'toId'],
						'additionalProperties' => false
					]
				]
			],
			'required' => ['accountId'],
			'additionalProperties' => false
		];
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * It only adds a draft
	 */
	public function isDestructive(): bool
	{
		return false;
	}

	public function call(array $arguments): array
	{
		$account = $this->account($arguments['accountId'] ?? null, \GO\Base\Model\Acl::CREATE_PERMISSION);
		if (empty($account->drafts)) {
			throw new ToolError('E-mail account ' . $account->id . ' has no Drafts folder. The user can set one in the account settings.');
		}
		$alias = self::alias($account, $arguments['aliasId'] ?? null);
		$links = $this->links($arguments['links'] ?? null);

		$message = new Message();
		$message->setFrom($alias->email, $alias->name);
		$message->setTo(...self::addresses($arguments['to'] ?? [], 'to'));
		$message->setCc(...self::addresses($arguments['cc'] ?? [], 'cc'));
		$message->setBcc(...self::addresses($arguments['bcc'] ?? [], 'bcc'));

		$subject = $arguments['subject'] ?? '';
		if (!is_string($subject) || mb_strlen($subject) > 500 || preg_match('/[\x00-\x1F\x7F]/', $subject)) {
			throw new ToolError('"subject" must be a single line of text');
		}

		$signature = $arguments['signature'] ?? true;
		if (!is_bool($signature)) {
			throw new ToolError('"signature" must be true or false');
		}
		$template = self::template($account, $arguments['templateId'] ?? null);
		$templateHtml = null;
		if ($template) {
			$to = $message->getTo();
			[$templateHtml, $templateSubject] = self::loadTemplate($message, $template, $alias, isset($to[0]) ? $to[0]->getEmail() : null);
			if ($subject === '' && !isset($arguments['inReplyTo'])) {
				$subject = $templateSubject;
			}
		}
		self::setBody($message, $arguments['text'] ?? null, $arguments['html'] ?? null, $signature ? (string) $alias->signature : '', $templateHtml);
		self::addLinkTags($message, (int) $account->id, $links);

		if (isset($arguments['inReplyTo'])) {
			$subject = $this->reply($message, $account, $arguments['inReplyTo'], $subject);
		}
		$message->setSubject($subject);

		$this->attach($message, $arguments['attachments'] ?? []);

		try {
			$imap = $account->openImapConnection($account->drafts);
			$uid = $imap->get_uidnext();
			if (!$imap->append_message($account->drafts, $message->toString(), "\\Seen \\Draft")) {
				throw new ToolError('The draft could not be saved: ' . $imap->last_error());
			}
		} catch (ToolError $e) {
			throw $e;
		} catch (\Exception $e) {
			throw new ToolError('The draft could not be saved: ' . $e->getMessage());
		}

		return [
			'accountId' => (string) $account->id,
			'mailbox' => $account->drafts,
			'uid' => $uid ? (int) $uid : null,
			'subject' => $subject,
			'from' => $alias->email,
			'templateId' => $template ? (string) $template->id : '0',
			'links' => $links,
			'sent' => false,
			'note' => 'Saved as a draft. The user can check and send it in GroupOffice.'
		];
	}

	/**
	 * The items to link the message to, like the composer sends them
	 *
	 * Only with "Link" picked for the key with write access, and only to items of entity types picked for the key that
	 * the user may read, like email_link.
	 *
	 * @return array<int, array{toEntity: string, toId: string}>
	 * @throws ToolError
	 */
	private function links(mixed $links): array
	{
		if ($links === null || $links === []) {
			return [];
		}
		if (!is_array($links) || !array_is_list($links) || count($links) > self::MAX_LINKS) {
			throw new ToolError('"links" must be a list of at most ' . self::MAX_LINKS . ' items with "toEntity" and "toId"');
		}
		if (!self::keyMayLink($this->key)) {
			throw new ToolError('"links" needs "Link" with write access for this key');
		}
		if (!static::savemailasAvailable()) {
			throw new ToolError('"links" needs the savemailas module, which isn\'t available');
		}

		$result = [];
		foreach ($links as $link) {
			if (!is_array($link)) {
				throw new ToolError('"links" must be a list of items with "toEntity" and "toId"');
			}
			$this->linkItem($link['toEntity'] ?? null, $link['toId'] ?? null, 'links');
			$item = ['toEntity' => $link['toEntity'], 'toId' => (string) $link['toId']];
			if (!in_array($item, $result, true)) {
				$result[] = $item;
			}
		}
		return $result;
	}

	/**
	 * Add the autolink tags of the links to the body, and to the plain text version, like the composer does
	 *
	 * The composer shows them as links when the user opens the draft, and savemailas links the message when it's sent.
	 *
	 * @param array<int, array{toEntity: string, toId: string}> $links
	 */
	public static function addLinkTags(Message $message, int $accountId, array $links): void
	{
		if (empty($links)) {
			return;
		}
		$html = $message->getContentType() === 'text/html';
		$message->setBody(AutoLinkTags::apply($message->getBody(), $html, $accountId, $links), $message->getContentType());

		$alternate = $message->getAlternateBody();
		if ($alternate !== null) {
			$message->setAlternateBody(AutoLinkTags::apply($alternate, false, $accountId, $links));
		}
	}

	/**
	 * The alias to send from: the default alias, or an alias of the same account
	 *
	 * @throws ToolError
	 */
	private static function alias(Account $account, mixed $aliasId): Alias
	{
		if ($aliasId === null) {
			$alias = $account->getDefaultAlias();
			if (!$alias) {
				throw new ToolError('E-mail account ' . $account->id . ' has no sender address');
			}
			return $alias;
		}

		$alias = is_scalar($aliasId) && ctype_digit((string) $aliasId) ? Alias::model()->findByPk($aliasId, false, true) : null;
		if (!$alias || (int) $alias->account_id !== (int) $account->id) {
			throw new ToolError('"aliasId" must be the ID of an alias of e-mail account ' . $account->id . ' from email_mailboxes');
		}
		return $alias;
	}

	/**
	 * The template to use: the one of the model, or else the default template of the account
	 *
	 * A default template the user can't read anymore is skipped, like the composer does.
	 *
	 * @return Template|null null for no template
	 * @throws ToolError
	 */
	private static function template(Account $account, mixed $templateId): ?Template
	{
		$explicit = $templateId !== null;
		if (!$explicit) {
			$templateId = $account->getDefaultTemplateId();
		} else if (!is_scalar($templateId) || !ctype_digit((string) $templateId)) {
			throw new ToolError('"templateId" must be the ID of a template from email_templates, or "0" for none');
		}
		if ((int) $templateId === 0) {
			return null;
		}

		try {
			$template = Template::model()->findByPk($templateId);
		} catch (AccessDenied $e) {
			$template = null;
		}
		if (!$template || (int) $template->type !== Template::TYPE_EMAIL) {
			if ($explicit) {
				throw new ToolError('E-mail template ' . $templateId . ' wasn\'t found. Call email_templates for the templates you may use.');
			}
			return null;
		}
		return $template;
	}

	/**
	 * Fill a template like the composer does and add its images and attachments to the message
	 *
	 * The tags of the template are filled with the user, the alias and the contact of the first recipient. The position of
	 * the message is marked with {@see bodyPlaceholder()}: the text of the model is put in after the tags are replaced, so
	 * tags in it stay as they are. Otherwise a tag like {user:email} in a mail that the model quotes would be filled in.
	 *
	 * @param string|null $to The first recipient, for the contact tags
	 * @return array{0: string, 1: string} The HTML with the placeholder, and the subject of the template
	 */
	public static function loadTemplate(Message $message, Template $template, Alias $alias, ?string $to): array
	{
		$saved = SavedMessage::model()->createFromMimeData($template->content, false);
		$html = $saved->getHtmlBody();

		if (str_contains($html, '{body}')) {
			$html = str_replace('{body}', self::bodyPlaceholder(), $html);
		} else {
			$html = self::bodyPlaceholder() . '<br />' . $html;
		}
		// Only means something in the composer
		$html = str_replace('{link}', '', $html);

		$contact = $to === null ? null : Contact::find()
			->filter(['email' => $to, 'permissionLevel' => Acl::LEVEL_READ])
			->single();
		$parser = Template::model();
		if ($contact) {
			$html = $parser->replaceContactTags($html, $contact, true);
		} else {
			$html = $parser->replaceCustomTags($html, ['contact:salutation' => go()->t("Dear sir/madam")], true);
			$html = $parser->replaceUserTags($html, true);
		}
		$html = $parser->replaceModelTags($html, $alias, 'alias:', true);
		// Remove the tags that are left
		$html = $parser->replaceCustomTags($html, [], false);

		foreach ($saved->getAttachments() as $part) {
			$data = $part->getData();
			if ($data === null) {
				continue;
			}
			$attachment = Attachment::fromString($data, $part->name, $part->mime);
			if ($part->content_id !== '' && str_contains($html, 'cid:' . $part->content_id)) {
				$attachment->setId($part->content_id);
				$attachment->setInline(true);
			}
			$message->attach($attachment);
		}

		return [$html, (string) $saved->subject];
	}

	/**
	 * Marks the position of the message in a template
	 *
	 * Letters and digits only, so the template parser and the HTML sanitizer leave it alone. Random, so it can't be in the
	 * template or a tag value.
	 */
	public static function bodyPlaceholder(): string
	{
		static $placeholder;
		if (!isset($placeholder)) {
			$placeholder = 'gomcpbody' . bin2hex(random_bytes(16));
		}
		return $placeholder;
	}

	/**
	 * Set the body of the draft from the text or HTML of the model, with the signature at the end
	 *
	 * The signature is plain text. In HTML it's escaped and put in a div with ID "EmailSignature", like the composer does,
	 * so the composer replaces it when the user picks another alias. The HTML of the model is sanitized and gets a plain
	 * text version.
	 *
	 * With a template the draft is always HTML: the message and signature replace {@see bodyPlaceholder()} in it.
	 *
	 * @param string $signature Plain text signature, or "" for none
	 * @param string|null $templateHtml The filled template of {@see loadTemplate()}
	 * @throws ToolError
	 */
	public static function setBody(Message $message, mixed $text, mixed $html, string $signature, ?string $templateHtml = null): void
	{
		if ($text === null && $html === null) {
			throw new ToolError('Give the message as "text" or "html"');
		}
		if ($text !== null && (!is_string($text) || strlen($text) > self::MAX_BODY_SIZE)) {
			throw new ToolError('"text" must be the message as plain text of at most 1 MB');
		}
		if ($html !== null && (!is_string($html) || strlen($html) > self::MAX_BODY_SIZE)) {
			throw new ToolError('"html" must be the message as HTML of at most 1 MB');
		}

		$signature = trim($signature);

		if ($templateHtml !== null) {
			$body = $html === null ? StringUtil::textToHtml($text) : StringUtil::sanitizeHtml($html, false);
			if ($signature !== '') {
				$body .= '<br /><div id="EmailSignature">' . StringUtil::textToHtml($signature) . '</div>';
			}
			$html = str_replace(self::bodyPlaceholder(), $body, $templateHtml);
			$message->setBody($html, 'text/html');
			$message->setAlternateBody(StringUtil::htmlToText($html));
			return;
		}

		if ($html === null) {
			if ($signature !== '') {
				$text = rtrim($text) . "\n\n" . $signature . "\n";
			}
			$message->setBody($text, 'text/plain');
			return;
		}

		// Without style extraction: that prefixes the rules for display in GroupOffice
		$html = StringUtil::sanitizeHtml($html, false);
		if ($signature !== '') {
			$html .= '<br /><div id="EmailSignature">' . StringUtil::textToHtml($signature) . '</div><br />';
		}
		$message->setBody($html, 'text/html');

		if ($text === null) {
			$text = StringUtil::htmlToText($html);
		} else if ($signature !== '') {
			$text = rtrim($text) . "\n\n" . $signature . "\n";
		}
		$message->setAlternateBody($text);
	}

	/**
	 * Parse addresses of the model. Only valid addresses on one line.
	 *
	 * @return \go\core\mail\Address[]
	 * @throws ToolError
	 */
	private static function addresses(mixed $value, string $name): array
	{
		if (!is_array($value) || !array_is_list($value) || count($value) > 100) {
			throw new ToolError('"' . $name . '" must be a list of e-mail addresses');
		}
		$addresses = [];
		foreach ($value as $address) {
			if (!is_string($address) || preg_match('/[\x00-\x1F\x7F]/', $address)) {
				throw new ToolError('"' . $name . '" must be a list of e-mail addresses');
			}
			try {
				$list = (new AddressList($address, true))->toArray();
			} catch (\Exception $e) {
				$list = [];
			}
			if (count($list) !== 1 || !filter_var($list[0]->getEmail(), FILTER_VALIDATE_EMAIL)) {
				throw new ToolError('Invalid e-mail address in "' . $name . '": ' . $address);
			}
			$addresses[] = $list[0];
		}
		return $addresses;
	}

	/**
	 * Make the draft a reply: the In-Reply-To and References headers, and "Re: " before the subject
	 *
	 * @return string The subject
	 * @throws ToolError
	 */
	private function reply(Message $message, Account $account, mixed $inReplyTo, string $subject): string
	{
		if (!is_array($inReplyTo) || !isset($inReplyTo['uid']) || !(is_int($inReplyTo['uid']) || ctype_digit((string) $inReplyTo['uid']))) {
			throw new ToolError('"inReplyTo" must have the mailbox and uid of a message from email_query');
		}
		$mailbox = self::mailbox($inReplyTo['mailbox'] ?? null);

		$original = ImapMessage::model()->findByUid($account, $mailbox, (int) $inReplyTo['uid']);
		if (!$original) {
			throw new ToolError('The message to reply to wasn\'t found');
		}

		$messageId = trim((string) $original->message_id);
		if ($messageId !== '' && !preg_match('/[\x00-\x1F\x7F]/', $messageId)) {
			$message->setInReplyTo($messageId);
			$message->setReferences($messageId);
		}

		if ($subject === '') {
			$subject = (string) $original->subject;
			if (!preg_match('/^re:/i', $subject)) {
				$subject = 'Re: ' . $subject;
			}
		}
		return $subject;
	}

	/**
	 * @throws ToolError
	 */
	private function attach(Message $message, mixed $blobIds): void
	{
		if (!is_array($blobIds) || !array_is_list($blobIds) || count($blobIds) > 20) {
			throw new ToolError('"attachments" must be a list of at most 20 blobIds');
		}
		// The images and attachments of the template count too
		$size = 0;
		foreach ($message->getAttachments() as $attachment) {
			$size += strlen($attachment->getString());
		}
		foreach ($blobIds as $blobId) {
			$blob = is_string($blobId) && Blob::isValidId($blobId) ? Blob::findById($blobId) : null;
			if (!$blob) {
				throw new ToolError('Unknown blobId in "attachments": ' . (is_string($blobId) ? $blobId : ''));
			}
			$size += (int) $blob->size;
			if ($size > self::MAX_ATTACHMENTS_SIZE) {
				throw new ToolError('The attachments are larger than 25 MB together');
			}
			$message->addBlob($blob);
		}
	}
}
