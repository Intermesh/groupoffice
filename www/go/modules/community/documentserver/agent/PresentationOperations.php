<?php

namespace go\modules\community\documentserver\agent;

/**
 * What an AI assistant can do in a presentation: comment on a slide
 *
 * Presentations have no tracked changes, so the assistant doesn't change slides. See
 * plugin/assistant/runner-slide.js.
 *
 * - addComment: comment on a slide, by its "index" from presentation_read.
 */
final class PresentationOperations extends Operations
{
	public const TYPES = ['addComment'];

	/**
	 * Check and normalise operations from an AI client
	 *
	 * @return array[] Only the known keys of each operation
	 * @throws \InvalidArgumentException With a message for the AI client
	 */
	public static function check(mixed $operations): array
	{
		self::checkList($operations);

		$checked = [];
		foreach ($operations as $i => $op) {
			$at = 'Operation ' . $i . ': ';
			if (!is_array($op) || ($op['type'] ?? null) !== 'addComment') {
				throw new \InvalidArgumentException($at . '"type" must be one of ' . implode(', ', self::TYPES));
			}
			$checked[] = [
				'type' => 'addComment',
				'slide' => self::slide($op, $at),
				'text' => self::text($op, 'text', $at, self::MAX_TEXT_LENGTH, false, true),
			];
		}
		return $checked;
	}

	private static function slide(array $op, string $at): int
	{
		$value = $op['slide'] ?? null;
		if (!is_int($value) || $value < 0 || $value > 100000) {
			throw new \InvalidArgumentException($at . '"slide" must be the "index" of a slide from presentation_read');
		}
		return $value;
	}
}
