<?php

namespace go\modules\community\email\mcp;

use go\core\model\Acl;
use go\core\model\EmailTemplate;
use go\core\util\StringUtil;
use go\modules\community\email\template\Templates as EmailTemplates;
use go\modules\community\mcp\tool\ToolError;

/**
 * The e-mail templates the user may use for drafts, and the default template of each picked account
 */
class Templates extends EmailTool
{
	public function getName(): string
	{
		return 'email_templates';
	}

	public function getTitle(): string
	{
		return 'List e-mail templates';
	}

	public function getDescription(): string
	{
		return 'List the e-mail templates you may use for email_draft, and the default template of each account. Give '
			. '"templateId" for the text of one template: your message goes where {body} is, and tags like {salutation} '
			. 'are filled in. Don\'t repeat the greeting or closing that the template already has.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'templateId' => ['type' => 'string', 'description' => 'Only this template, with its text']
			],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		if (isset($arguments['templateId'])) {
			return ['templates' => [self::templateWithText($arguments['templateId'])]];
		}

		$templates = [];
		$query = EmailTemplate::find()
			->where(['moduleId' => EmailTemplates::moduleId()])
			->filter(['permissionLevel' => Acl::LEVEL_READ])
			->orderBy(['name' => 'ASC'])
			->limit(500);
		foreach ($query as $template) {
			$templates[] = self::templateInfo($template);
		}

		$defaults = [];
		foreach ($this->accounts() as $account) {
			$default = EmailTemplates::default((int) $account->id);
			$defaults[] = [
				'accountId' => (string) $account->id,
				'templateId' => $default ? (string) $default->id : '0'
			];
		}

		return ['templates' => $templates, 'defaults' => $defaults];
	}

	/**
	 * @throws ToolError
	 */
	private static function templateWithText(mixed $templateId): array
	{
		$template = is_scalar($templateId) ? EmailTemplates::findReadable((string) $templateId) : null;
		if (!$template) {
			throw new ToolError('E-mail template ' . (is_scalar($templateId) ? $templateId : '') . ' wasn\'t found. Call email_templates for the templates you may use.');
		}

		$text = StringUtil::htmlToText($template->body);
		if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
			$text = mb_substr($text, 0, self::MAX_TEXT_LENGTH) . '…';
		}

		return self::templateInfo($template) + ['subject' => $template->subject, 'text' => $text];
	}

	private static function templateInfo(EmailTemplate $template): array
	{
		return ['templateId' => (string) $template->id, 'name' => $template->name, 'language' => $template->language];
	}
}
