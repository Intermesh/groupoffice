<?php

namespace go\modules\community\email\template;

use go\core\fs\Blob;
use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\core\model\Module as ModuleModel;
use go\core\template\LegacyTemplateParser;
use go\core\TemplateParser;
use go\modules\community\addressbook\model\Contact;
use go\modules\community\email\model\Identity;

/**
 * Fills an e-mail template of this module for a message that the user writes
 *
 * The template can use the tags of the old e-mail module ({@see LegacyTemplateParser}) and those of the core
 * {@see TemplateParser}. They're filled with the contact the message is written to, the identity it's sent from
 * ("alias", as in the old module) and the current user. "{body}" is left for the composer: the text that the message
 * starts with goes there.
 */
final class TemplateFiller
{
	/**
	 * Fill a template
	 *
	 * @param EmailTemplate $template A template the user may read, see {@see Templates::findReadable()}
	 * @param Identity $identity An identity the user may send with
	 * @param Contact|null $contact A contact the user may read, see {@see findContact()}
	 * @return array{subject: string, html: string, attachments: array, inline: array} The images of the HTML are
	 *   "cid:<blobId>" URLs, of the blobs in "inline"
	 */
	public static function fill(EmailTemplate $template, Identity $identity, ?Contact $contact): array
	{
		$html = self::parser($identity, $contact, null)->parse($template->body ?? '');
		$subject = self::parser($identity, $contact, fn(string $value): string => $value)->parse($template->subject ?? '');

		$attachments = [];
		$inline = [];
		foreach ($template->attachments as $attachment) {
			$blob = Blob::findById($attachment->blobId);
			if (!$blob) {
				continue;
			}
			$part = ['blobId' => $blob->id, 'name' => $attachment->name, 'type' => $blob->type, 'size' => (int) $blob->size];
			if ($attachment->inline) {
				$html = Blob::replaceSrcInHtml($html, $blob->id, 'cid:' . $blob->id);
				$inline[] = $part;
			}
			if ($attachment->attachment) {
				$attachments[] = $part;
			}
		}

		return [
			'subject' => trim(str_replace(["\r", "\n"], ' ', $subject)),
			'html' => $html,
			'attachments' => $attachments,
			'inline' => $inline
		];
	}

	/**
	 * The contact a message is written to, when the user may read it
	 *
	 * @param string|int|null $contactId The contact, which goes before the address
	 * @param string|null $email The address the message is written to
	 * @return Contact|null
	 */
	public static function findContact(string|int|null $contactId, ?string $email): ?Contact
	{
		if (!ModuleModel::isAvailableFor('community', 'addressbook')) {
			return null;
		}
		if (!empty($contactId)) {
			$contact = Contact::find()
				->filter(['permissionLevel' => Acl::LEVEL_READ])
				->where(['c.id' => $contactId])
				->single();
			if ($contact) {
				return $contact;
			}
		}
		if (!empty($email)) {
			return Contact::findByEmail($email)
				->filter(['permissionLevel' => Acl::LEVEL_READ])
				->orderBy(['c.isOrganization' => 'ASC', 'c.id' => 'ASC'])
				->single() ?: null;
		}
		return null;
	}

	/**
	 * @param callable|null $encoder Encodes the values of the old tags, HTML by default
	 */
	private static function parser(Identity $identity, ?Contact $contact, ?callable $encoder): TemplateParser
	{
		$legacy = new LegacyTemplateParser($encoder);
		// also without a contact, so its tags are removed and {contact:salutation} is "Dear sir/madam"
		$legacy->addModel('contact', $contact);
		$legacy->addModel('alias', [
			'name' => $identity->getName(),
			'email' => $identity->getEmail(),
			'signature' => $identity->getTextSignature()
		]);
		// {link} linked the message to an item in the old module, which this module does with links
		$legacy->addValue('link', '');

		$parser = new TemplateParser();
		$parser->addModel('contact', $contact);
		$parser->addModel('identity', $identity);
		return $parser->enableLegacyTags($legacy);
	}
}
