<?php

namespace GO\Email\Mcp;

use GO\Base\Db\FindParams;
use GO\Base\Exception\AccessDenied;
use GO\Base\Model\Acl;
use GO\Base\Model\Template;
use GO\Email\Model\Account;
use GO\Email\Model\SavedMessage;
use go\core\util\StringUtil;
use go\modules\community\mcp\tool\ToolError;

/**
 * The e-mail templates the user may use for drafts
 *
 * Templates aren't picked for the key: like in the composer, the user may use every template they can read. The tool is
 * only offered with {@see Draft}.
 */
class Templates extends EmailTool
{
	/**
	 * Maximum length of the text of a template
	 */
	const MAX_TEXT_LENGTH = 5000;

	public function getName(): string
	{
		return 'email_templates';
	}

	public function getTitle(): string
	{
		return 'E-mail templates';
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

		$findParams = FindParams::newInstance()
			->permissionLevel(Acl::READ_PERMISSION)
			->order('name')
			->limit(500);
		$findParams->getCriteria()->addCondition('type', Template::TYPE_EMAIL);

		$templates = [];
		foreach (Template::model()->find($findParams) as $template) {
			$templates[] = self::templateInfo($template);
		}

		$defaults = [];
		foreach ($this->accounts() as $account) {
			$defaults[] = [
				'accountId' => (string) $account->id,
				'email' => EmailToolProvider::accountName($account),
				'templateId' => (string) $account->getDefaultTemplateId()
			];
		}

		return ['templates' => $templates, 'defaults' => $defaults];
	}

	/**
	 * @throws ToolError
	 */
	private static function templateWithText(mixed $templateId): array
	{
		if (!is_scalar($templateId) || !ctype_digit((string) $templateId)) {
			throw new ToolError('"templateId" must be the ID of a template from email_templates');
		}
		try {
			$template = Template::model()->findByPk($templateId);
		} catch (AccessDenied $e) {
			$template = null;
		}
		if (!$template || (int) $template->type !== Template::TYPE_EMAIL) {
			throw new ToolError('E-mail template ' . $templateId . ' wasn\'t found');
		}

		$saved = SavedMessage::model()->createFromMimeData($template->content, false);
		$text = StringUtil::htmlToText($saved->getHtmlBody());
		if (mb_strlen($text) > self::MAX_TEXT_LENGTH) {
			$text = mb_substr($text, 0, self::MAX_TEXT_LENGTH) . '…';
		}

		$info = self::templateInfo($template);
		$info['subject'] = (string) $saved->subject;
		$info['text'] = $text;
		return $info;
	}

	private static function templateInfo(Template $template): array
	{
		return [
			'templateId' => (string) $template->id,
			'name' => $template->name,
			'group' => $template->group_id ? $template->getGroupName() : null
		];
	}
}
