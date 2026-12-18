<?php

namespace go\modules\community\mcp\tool;

use go\core\orm\EntityType;

/**
 * The user the AI client acts as, the current date and time in the user's timezone, and the entities of the key
 */
class WhoAmI extends Tool
{
	public function getName(): string
	{
		return 'whoami';
	}

	public function getTitle(): string
	{
		return 'Who am I';
	}

	public function getDescription(): string
	{
		return 'Get the GroupOffice user you act as, the current date and time in the user\'s timezone, the user\'s date '
			. 'and time format, and the entities you may use. Call this first to interpret relative dates like "today" '
			. 'and "tomorrow".';
	}

	public function getInputSchema(): array
	{
		return self::noArguments();
	}

	public function call(array $arguments): array
	{
		$user = go()->getAuthState()->getUser(['id', 'username', 'displayName', 'email', 'timezone', 'dateFormat', 'timeFormat', 'language']);
		$timezone = new \DateTimeZone($user->timezone ?: 'UTC');
		$now = new \DateTimeImmutable('now', $timezone);

		$entities = [];
		foreach ($this->key->getAllEntities() as $entity) {
			try {
				$entities[] = [
					'name' => EntityType::findById((int) $entity->entityTypeId)->getName(),
					'mayWrite' => $entity->mayWrite
				];
			} catch (\Exception $e) {
				// The module of the entity was uninstalled
			}
		}

		return [
			'user' => [
				'id' => (string) $user->id,
				'username' => $user->username,
				'displayName' => $user->displayName,
				'email' => $user->email,
				'language' => $user->language
			],
			'timezone' => $timezone->getName(),
			'now' => $now->format(DATE_ATOM),
			'today' => $now->format('Y-m-d'),
			'dayOfWeek' => $now->format('l'),
			'dateFormat' => $user->dateFormat,
			'timeFormat' => $user->timeFormat,
			'entities' => $entities
		];
	}
}
