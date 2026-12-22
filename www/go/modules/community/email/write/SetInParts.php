<?php

namespace go\modules\community\email\write;

use go\core\jmap\Capabilities;
use go\core\util\ArrayObject;
use go\modules\community\email\controller\Email;

/**
 * Email/set on many messages, in parts of at most maxObjectsInSet, like for Mailbox/empty and Email/setAll. Every
 * message is checked as in Email/set.
 */
final class SetInParts
{
	/**
	 * @param array<int|string> $ids
	 * @param \Closure(array): array $arguments The arguments of Email/set for a part
	 * @param string $done The result property of the messages that were changed
	 * @param string $failed The result property of those that failed
	 * @return ArrayObject With the numbers of $done and $failed
	 */
	public static function run(array $ids, \Closure $arguments, string $done, string $failed): ArrayObject
	{
		go()->getEnvironment()->setMaxExecutionTime(300);
		$counts = [$done => 0, $failed => 0];
		$controller = new Email();
		foreach (array_chunk(array_map('strval', array_unique($ids)), Capabilities::get()->maxObjectsInSet) as $chunk) {
			$result = $controller->set($arguments($chunk));
			$counts[$done] += count((array) ($result[$done] ?? []));
			$counts[$failed] += count((array) ($result[$failed] ?? []));
		}
		return new ArrayObject($counts);
	}
}
