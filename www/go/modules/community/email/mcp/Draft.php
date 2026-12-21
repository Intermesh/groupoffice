<?php

namespace go\modules\community\email\mcp;

use go\core\fs\Blob;
use go\core\mail\AddressList;
use go\core\util\StringUtil;
use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\Identity;
use go\modules\community\email\model\Mailbox;
use go\modules\community\email\template\TemplateFiller;
use go\modules\community\email\template\Templates;
use go\modules\community\email\write\AutoLinkTags;
use go\modules\community\mcp\model\McpKey;
use go\modules\community\mcp\tool\ToolError;
use go\core\model\EmailTemplate;

/**
 * Save a draft in the Drafts folder of an e-mail account, with Email/set create like the composer
 *
 * It's never sent: the user reviews and sends it in GroupOffice. The sender is one of the account's identities, never
 * an address chosen by the model. The template and the signature are put in the HTML as the composer does, so the
 * composer replaces them when the user picks another template or identity.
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

	/**
	 * The most Message-IDs a reply keeps in References, like the composer
	 */
	const MAX_REFERENCES = 20;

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
			. 'it in GroupOffice. Write the message as "html" or as plain "text". The signature of the identity is added '
			. 'at the end, so don\'t write a signature yourself; email_mailboxes lists the identities and their '
			. 'signatures. The default e-mail template of the account is used too, unless you give another "templateId" '
			. 'or "0" for none. A template often has its own greeting and closing around your message: check it with '
			. 'email_templates. For a reply, give the emailId of the message as "inReplyTo". Attach files with the '
			. 'blobIds of create_blob or email_attachment. With "links" the message is linked to items, like a contact or '
			. 'project, when the user sends it, and the user sees the links in the composer.';
	}

	public function getInputSchema(): array
	{
		$addresses = ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Addresses like "john@example.com" or "John Doe <john@example.com>"'];
		return [
			'type' => 'object',
			'properties' => [
				'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account, from email_mailboxes'],
				'identityId' => ['type' => 'string', 'description' => 'ID of the identity of the account to send from, from email_mailboxes. Default: the default identity.'],
				'to' => $addresses,
				'cc' => $addresses,
				'bcc' => $addresses,
				'subject' => ['type' => 'string'],
				'text' => ['type' => 'string', 'description' => 'The message as plain text. With "html" it\'s the plain text version.'],
				'html' => ['type' => 'string', 'description' => 'The message as HTML, for the body element. Use inline styles: style elements, scripts and event handlers are removed.'],
				'signature' => ['type' => 'boolean', 'description' => 'Add the signature of the identity. Default: true.'],
				'templateId' => ['type' => 'string', 'description' => 'ID of an e-mail template from email_templates, or "0" for none. Default: the default template of the account.'],
				'inReplyTo' => ['type' => 'string', 'description' => 'emailId of the message this is a reply to, in the same account'],
				'attachments' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'blobIds of create_blob or email_attachment'],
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
		$draft = $this->properties($arguments);

		try {
			$result = (new EmailController())->set(['create' => ['draft' => $draft['email']]])->getArrayCopy();
		} catch (\Exception $e) {
			throw new ToolError('The draft could not be saved: ' . $e->getMessage());
		}
		if (!isset($result['created']['draft'])) {
			throw new ToolError('The draft could not be saved: ' . self::setErrorText($result['notCreated']['draft'] ?? null));
		}

		return [
			'emailId' => (string) $result['created']['draft']['id'],
			'accountId' => (string) $draft['account']->id,
			'mailboxId' => (string) $draft['mailbox']->id,
			'subject' => $draft['email']['subject'],
			'from' => $draft['identity']->getEmail(),
			'templateId' => $draft['template'] ? (string) $draft['template']->id : '0',
			'links' => array_map(fn($l) => ['toEntity' => $l['entity'], 'toId' => (string) $l['entityId']], $draft['email']['autoLinks']),
			'sent' => false,
			'note' => 'Saved as a draft. The user can check and send it in GroupOffice.'
		];
	}

	/**
	 * Check the arguments and make the properties of Email/set create
	 *
	 * @return array{email: array<string, mixed>, account: EmailAccount, mailbox: Mailbox, identity: Identity, template: EmailTemplate|null}
	 * @throws ToolError
	 */
	public function properties(array $arguments): array
	{
		$account = $this->account($arguments['accountId'] ?? null, EmailAccount::LEVEL_USE);
		$drafts = Mailbox::find()->where(['emailAccountId' => $account->id, 'role' => 'drafts'])->single();
		if (!$drafts) {
			throw new ToolError('E-mail account ' . $account->id . ' has no Drafts folder. The user can set one in the account settings.');
		}
		$identity = self::identity($account, $arguments['identityId'] ?? null);
		$links = $this->links($arguments['links'] ?? null);

		$email = [
			'mailboxIds' => [$drafts->id => true],
			'keywords' => ['$draft' => true, '$seen' => true],
			'from' => [['name' => $identity->getName(), 'email' => $identity->getEmail()]],
			'sentAt' => gmdate('Y-m-d\TH:i:s\Z'),
			'autoLinks' => $links
		];
		foreach (['to', 'cc', 'bcc'] as $field) {
			$addresses = self::addresses($arguments[$field] ?? [], $field);
			if ($addresses) {
				$email[$field] = $addresses;
			}
		}

		$subject = $arguments['subject'] ?? '';
		if (!is_string($subject) || mb_strlen($subject) > 500 || preg_match('/[\x00-\x1F\x7F]/', $subject)) {
			throw new ToolError('"subject" must be a single line of text');
		}
		$signature = $arguments['signature'] ?? true;
		if (!is_bool($signature)) {
			throw new ToolError('"signature" must be true or false');
		}

		$template = self::template($account, $arguments['templateId'] ?? null);
		$filled = null;
		if ($template) {
			$contact = TemplateFiller::findContact(null, $email['to'][0]['email'] ?? null);
			$filled = TemplateFiller::fill($template, $identity, $contact);
			if ($subject === '' && !isset($arguments['inReplyTo'])) {
				$subject = $filled['subject'];
			}
		}

		$email += self::body($arguments['text'] ?? null, $arguments['html'] ?? null, $signature ? $identity : null, $filled['html'] ?? null);

		if (isset($arguments['inReplyTo'])) {
			$subject = $this->reply($email, $account, $arguments['inReplyTo'], $subject);
		}
		$email['subject'] = $subject;

		$email['attachments'] = $this->attachments($arguments['attachments'] ?? [], $filled);

		return ['email' => $email, 'account' => $account, 'mailbox' => $drafts, 'identity' => $identity, 'template' => $template];
	}

	/**
	 * Whether "Link" is picked for the key with write access
	 */
	public static function keyMayLink(McpKey $key): bool
	{
		$link = $key->findEntity('Link');
		return $link && $link->mayWrite;
	}

	/**
	 * The items to link the message to, as the property autoLinks of Email/set
	 *
	 * Only with "Link" picked for the key with write access, and only to items of entity types picked for the key that
	 * the user may read.
	 *
	 * @return array{entity: string, entityId: string}[]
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

		$result = [];
		foreach ($links as $link) {
			$entity = is_array($link) ? ($link['toEntity'] ?? null) : null;
			$id = is_array($link) ? ($link['toId'] ?? null) : null;
			if (!is_string($entity) || !preg_match('/^[A-Za-z][A-Za-z0-9_]{0,99}$/', $entity) || !is_scalar($id) || !ctype_digit((string) $id)) {
				throw new ToolError('"links" must be a list of items with "toEntity", an entity name like "Contact", and "toId"');
			}
			if (!$this->key->findEntity($entity)) {
				throw new ToolError('Entity ' . $entity . ' isn\'t allowed for this key. Call list_entities for the entities you may use.');
			}
			$item = ['entity' => $entity, 'entityId' => (string) $id];
			if (!AutoLinkTags::readable([$item])) {
				throw new ToolError($entity . ' ' . $id . ' wasn\'t found, or you may not read it');
			}
			if (!in_array($item, $result, true)) {
				$result[] = $item;
			}
		}
		return $result;
	}

	/**
	 * The identity to send from: the default identity, or an identity of the same account
	 *
	 * @throws ToolError
	 */
	private static function identity(EmailAccount $account, mixed $identityId): Identity
	{
		if ($identityId === null) {
			$identities = Identity::find()->filter(['emailAccountId' => $account->id])->all();
			$identity = array_values(array_filter($identities, fn(Identity $i) => $i->getIsDefault()))[0] ?? $identities[0] ?? null;
			if (!$identity) {
				throw new ToolError('E-mail account ' . $account->id . ' has no sender address');
			}
			return $identity;
		}

		$identity = is_scalar($identityId) && ctype_digit((string) $identityId) ? Identity::findById($identityId) : null;
		if (!$identity || $identity->getEmailAccountId() !== (string) $account->id) {
			throw new ToolError('"identityId" must be the ID of an identity of e-mail account ' . $account->id . ' from email_mailboxes');
		}
		return $identity;
	}

	/**
	 * The template to use: the one of the model, or else the default template of the account
	 *
	 * A default template the user can't read anymore is skipped, like the composer does.
	 *
	 * @return EmailTemplate|null null for no template
	 * @throws ToolError
	 */
	private static function template(EmailAccount $account, mixed $templateId): ?EmailTemplate
	{
		if ($templateId === null) {
			return Templates::default((int) $account->id);
		}
		if (!is_scalar($templateId) || !ctype_digit((string) $templateId)) {
			throw new ToolError('"templateId" must be the ID of a template from email_templates, or "0" for none');
		}
		if ((int) $templateId === 0) {
			return null;
		}
		$template = Templates::findReadable((string) $templateId);
		if (!$template) {
			throw new ToolError('E-mail template ' . $templateId . ' wasn\'t found. Call email_templates for the templates you may use.');
		}
		return $template;
	}

	/**
	 * The body properties of Email/set create from the text or HTML of the model
	 *
	 * The HTML of the model is sanitized. In HTML, the message goes in a block of the template, where "{body}" is, and the
	 * signature in a block of its own, like the composer makes them. Plain text without a template stays plain text, with
	 * the signature at the end.
	 *
	 * @param Identity|null $identity The identity of the signature, null for none
	 * @param string|null $templateHtml The filled template, see {@see TemplateFiller::fill()}
	 * @return array<string, mixed> textBody and/or htmlBody, and bodyValues
	 * @throws ToolError
	 */
	public static function body(mixed $text, mixed $html, ?Identity $identity, ?string $templateHtml): array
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
		$textSignature = $identity ? trim($identity->getTextSignature()) : '';

		if ($html === null && $templateHtml === null) {
			if ($textSignature !== '') {
				$text = rtrim($text) . "\n\n" . $textSignature . "\n";
			}
			return ['textBody' => [['partId' => 'text', 'type' => 'text/plain']], 'bodyValues' => ['text' => ['value' => $text]]];
		}

		// Without style extraction: that prefixes the rules for display in GroupOffice
		$body = $html === null ? StringUtil::textToHtml($text) : StringUtil::sanitizeHtml($html, false);
		$block = $body;
		if ($templateHtml !== null) {
			$at = strpos($templateHtml, '{body}');
			$block = $at === false ? $body . $templateHtml : substr($templateHtml, 0, $at) . $body . str_replace('{body}', '', substr($templateHtml, $at + 6));
		}
		$full = '<div data-template="1">' . $block . '</div>';
		$signature = self::signatureHtml($identity);
		if ($signature !== '') {
			$full .= '<div data-signature="1">' . $signature . '</div>';
		}

		$properties = ['htmlBody' => [['partId' => 'html', 'type' => 'text/html']], 'bodyValues' => ['html' => ['value' => $full]]];
		if ($html !== null && $text !== null) {
			// the plain text version of the model
			if ($textSignature !== '') {
				$text = rtrim($text) . "\n\n" . $textSignature . "\n";
			}
			$properties['textBody'] = [['partId' => 'text', 'type' => 'text/plain']];
			$properties['bodyValues']['text'] = ['value' => $text];
		}
		return $properties;
	}

	/**
	 * The signature as the composer puts it in the HTML
	 */
	private static function signatureHtml(?Identity $identity): string
	{
		if (!$identity) {
			return '';
		}
		$html = trim($identity->getHtmlSignature());
		if ($html !== '') {
			return '<br>' . StringUtil::sanitizeHtml($html, false);
		}
		$text = trim($identity->getTextSignature());
		return $text === '' ? '' : '<br>' . StringUtil::textToHtml($text, false);
	}

	/**
	 * Parse addresses of the model. Only valid addresses on one line.
	 *
	 * @return array{name: string, email: string}[]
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
			$addresses[] = ['name' => (string) $list[0]->getName(), 'email' => $list[0]->getEmail()];
		}
		return $addresses;
	}

	/**
	 * Make the draft a reply: inReplyTo and references, and "Re: " before the subject, like the composer
	 *
	 * @param array<string, mixed> $email The properties of the draft
	 * @return string The subject
	 * @throws ToolError
	 */
	private function reply(array &$email, EmailAccount $account, mixed $inReplyTo, string $subject): string
	{
		$original = $this->email($inReplyTo, null, 'inReplyTo');
		if ((string) $original->emailAccountId !== (string) $account->id) {
			throw new ToolError('"inReplyTo" must be a message of e-mail account ' . $account->id);
		}
		$read = (new EmailController())->get(['ids' => [(string) $original->id], 'properties' => ['id', 'subject', 'messageId', 'inReplyTo', 'references']])->getArray()['list'][0];

		$messageId = $read['messageId'][0] ?? null;
		if ($messageId !== null) {
			$parents = !empty($read['references']) ? $read['references'] : ($read['inReplyTo'] ?? []);
			$references = array_values(array_filter($parents, fn($id) => $id !== $messageId));
			$references[] = $messageId;
			$email['inReplyTo'] = [$messageId];
			$email['references'] = array_slice($references, -self::MAX_REFERENCES);
		}

		if ($subject === '') {
			$subject = (string) $read['subject'];
			if (!preg_match('/^re:/i', $subject)) {
				$subject = 'Re: ' . $subject;
			}
		}
		return $subject;
	}

	/**
	 * The attachments of the model and those of the template, with the images of the template inline
	 *
	 * @param array|null $filled The filled template, see {@see TemplateFiller::fill()}
	 * @throws ToolError
	 */
	private function attachments(mixed $blobIds, ?array $filled): array
	{
		if (!is_array($blobIds) || !array_is_list($blobIds) || count($blobIds) > 20) {
			throw new ToolError('"attachments" must be a list of at most 20 blobIds');
		}

		$parts = [];
		$size = 0;
		foreach ($filled['inline'] ?? [] as $part) {
			$parts[] = ['blobId' => $part['blobId'], 'type' => $part['type'], 'name' => $part['name'], 'disposition' => 'inline', 'cid' => $part['blobId']];
			$size += $part['size'];
		}
		foreach ($filled['attachments'] ?? [] as $part) {
			$parts[] = ['blobId' => $part['blobId'], 'type' => $part['type'], 'name' => $part['name'], 'disposition' => 'attachment'];
			$size += $part['size'];
		}
		foreach ($blobIds as $blobId) {
			$blob = is_string($blobId) ? Blob::findReadable($blobId) : null;
			if (!$blob) {
				throw new ToolError('Unknown blobId in "attachments": ' . (is_string($blobId) ? $blobId : ''));
			}
			$size += (int) $blob->size;
			if ($size > self::MAX_ATTACHMENTS_SIZE) {
				throw new ToolError('The attachments are larger than 25 MB together');
			}
			$parts[] = ['blobId' => $blob->id, 'type' => $blob->type, 'name' => $blob->name, 'disposition' => 'attachment'];
		}
		return $parts;
	}
}
