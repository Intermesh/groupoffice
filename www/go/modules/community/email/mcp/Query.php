<?php

namespace go\modules\community\email\mcp;

use go\modules\community\email\controller\Email as EmailController;
use go\modules\community\mcp\tool\ToolError;

/**
 * Search the messages of a folder, from the index; text in the body is searched by the IMAP server
 */
class Query extends EmailTool
{
	const MAX_LIMIT = 50;

	public function getName(): string
	{
		return 'email_query';
	}

	public function getTitle(): string
	{
		return 'Search e-mail';
	}

	public function getDescription(): string
	{
		return 'Search the messages in a folder of an e-mail account, newest first. All given fields must match. Returns '
			. 'the sender, recipients, subject and date of each message, and its emailId for email_get and the other '
			. 'e-mail tools. The folders are synchronised about every minute, so a message that just arrived may be missing.';
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'accountId' => ['type' => 'string', 'description' => 'ID of the e-mail account, from email_mailboxes'],
				'mailboxId' => ['type' => 'string', 'description' => 'ID of the folder, from email_mailboxes. Default: the inbox.'],
				'from' => ['type' => 'string', 'description' => 'Text in the sender'],
				'to' => ['type' => 'string', 'description' => 'Text in the recipients'],
				'subject' => ['type' => 'string', 'description' => 'Text in the subject'],
				'text' => ['type' => 'string', 'description' => 'Text in the subject, the addresses or the body. The body is searched by the mail server, which is slow in a large folder: use from, to or subject when you can, or add a date range with after and before.'],
				'after' => ['type' => 'string', 'description' => 'Received on or after this date, "YYYY-MM-DD"'],
				'before' => ['type' => 'string', 'description' => 'Received before this date, "YYYY-MM-DD"'],
				'unreadOnly' => ['type' => 'boolean', 'description' => 'Only unread messages'],
				'label' => ['type' => 'string', 'description' => 'Only messages with this label, from email_mailboxes'],
				'flagged' => ['type' => 'boolean', 'description' => 'True for only flagged messages, false for only messages without a flag'],
				'position' => ['type' => 'integer', 'minimum' => 0, 'description' => 'Skip this many results'],
				'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_LIMIT, 'description' => 'Default 10']
			],
			'required' => ['accountId'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$account = $this->account($arguments['accountId'] ?? null);
		$mailbox = self::mailbox($account, $arguments['mailboxId'] ?? null);

		$position = max(0, (int) ($arguments['position'] ?? 0));
		$limit = min(self::MAX_LIMIT, max(1, (int) ($arguments['limit'] ?? 10)));

		$controller = new EmailController();
		try {
			$result = $controller->query([
				'filter' => self::filter($arguments, (string) $mailbox->id, $account->id),
				'position' => $position,
				'limit' => $limit,
				'calculateTotal' => true
			])->getArray();
		} catch (ToolError $e) {
			throw $e;
		} catch (\Exception $e) {
			throw new ToolError('Could not search folder "' . $mailbox->name . '": ' . $e->getMessage()
				. (isset($arguments['text']) && $arguments['text'] !== ''
					? '. A search in the text reads every message: search with from, to or subject instead, or add a date range with after and before.'
					: ''));
		}

		$list = [];
		if ($result['ids']) {
			$emails = $controller->get([
				'ids' => $result['ids'],
				'properties' => ['id', 'from', 'to', 'subject', 'receivedAt', 'keywords', 'hasAttachment', 'threadId']
			])->getArray()['list'];
			$byId = array_column($emails, null, 'id');
			$labels = self::labels($account);
			foreach ($result['ids'] as $id) {
				$email = $byId[$id] ?? null;
				if (!$email) {
					continue;
				}
				$keywords = (array) ($email['keywords'] ?? []);
				$list[] = [
					'emailId' => (string) $email['id'],
					'threadId' => (string) $email['threadId'],
					'from' => self::addressText($email['from'] ?? null),
					'to' => self::addressText($email['to'] ?? null),
					'subject' => (string) $email['subject'],
					'date' => $email['receivedAt'] instanceof \DateTimeInterface ? $email['receivedAt']->format('c') : $email['receivedAt'],
					'unread' => empty($keywords['$seen']),
					'flagged' => !empty($keywords['$flagged']),
					'labels' => self::labelNames($keywords, $labels),
					'hasAttachments' => (bool) $email['hasAttachment']
				];
			}
		}

		return [
			'accountId' => (string) $account->id,
			'mailboxId' => (string) $mailbox->id,
			'total' => (int) ($result['total'] ?? count($list)),
			'position' => $position,
			'messages' => $list
		];
	}

	/**
	 * The Email/query filter of the arguments
	 *
	 * @throws ToolError
	 */
	public static function filter(array $arguments, string $mailboxId, string|int $accountId): array
	{
		$condition = ['inMailbox' => $mailboxId];
		foreach (['from', 'to', 'subject'] as $name) {
			if (isset($arguments[$name]) && $arguments[$name] !== '') {
				$condition[$name] = self::line($arguments[$name], $name);
			}
		}
		foreach (['after', 'before'] as $name) {
			if (isset($arguments[$name]) && $arguments[$name] !== '') {
				$condition[$name] = self::date($arguments[$name], $name);
			}
		}
		if (!empty($arguments['unreadOnly'])) {
			$condition['notKeyword'] = '$seen';
		}
		if (isset($arguments['label']) && $arguments['label'] !== '') {
			$condition['hasKeyword'] = self::labelKeyword($accountId, $arguments['label']);
		}
		if (isset($arguments['flagged'])) {
			if (!is_bool($arguments['flagged'])) {
				throw new ToolError('"flagged" must be true or false');
			}
			// notKeyword may already be $seen
			$conditions = [$condition, [($arguments['flagged'] ? 'hasKeyword' : 'notKeyword') => '$flagged']];
		} else {
			$conditions = [$condition];
		}

		if (isset($arguments['text']) && $arguments['text'] !== '') {
			$text = self::line($arguments['text'], 'text');
			// the subject and the addresses are in the index, the body is searched by the IMAP server
			$conditions[] = ['operator' => 'OR', 'conditions' => [['text' => $text], ['inMailbox' => $mailboxId, 'body' => $text]]];
		}

		return count($conditions) === 1 ? $conditions[0] : ['operator' => 'AND', 'conditions' => $conditions];
	}

	/**
	 * @throws ToolError
	 */
	private static function line(mixed $value, string $name): string
	{
		if (!is_string($value) || strlen($value) > 200 || preg_match('/[\x00-\x1F\x7F]/', $value)) {
			throw new ToolError('"' . $name . '" must be a single line of text');
		}
		return $value;
	}

	/**
	 * The start of a day in the time zone of the user, in UTC as the filters of Email/query take it
	 *
	 * @throws ToolError
	 */
	private static function date(mixed $value, string $name): string
	{
		$timezone = new \DateTimeZone(go()->getAuthState()?->getUser(['timezone'])?->timezone ?: 'UTC');
		// not go\core\util\DateTime, which returns the time in UTC
		$date = is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone) : false;
		if (!$date || $date->format('Y-m-d') !== $value) {
			throw new ToolError('"' . $name . '" must be a date like "2026-11-16"');
		}
		return $date->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
	}
}
