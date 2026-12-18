<?php

namespace go\modules\community\mcp\tool;

use go\core\orm\EntityType;
use go\modules\community\mcp\model\McpKeyEntity;

/**
 * Create and update entities with JMAP, like Foo/set
 *
 * Only on entities the user gave write access for this key. Deleting isn't possible: the user deletes in GroupOffice.
 */
class JmapWrite extends JmapTool
{
	/**
	 * Maximum number of entities one set call may create and update
	 */
	const MAX_CHANGES = 50;

	public function getName(): string
	{
		return 'jmap_write';
	}

	public function getTitle(): string
	{
		return 'Change with JMAP';
	}

	public function getDescription(): string
	{
		return 'Create and update GroupOffice entities with "<Entity>/set" (JMAP), on the entities you may change '
			. '(list_entities shows mayWrite). "create" has new entities by a client '
			. 'ID, "update" has patches by ID. A later call can use a new entity\'s ID as "#<client ID>", for example '
			. '[["NoteBook/set", {"create": {"b": {...}}}, "1"], ["Note/set", {"create": {"n": {"noteBookId": "#b", ...}}}, "2"]]. '
			. 'Responses only have the new IDs and the values the server saved differently than sent; add a "<Entity>/get" '
			. 'call to read more, like a total. Deleting isn\'t '
			. 'possible. At most ' . self::MAX_CHANGES . ' entities per call. Read describe_entity and its recipe first. '
			. 'Confirm with the user before you change something.';
	}

	public function isReadOnly(): bool
	{
		return false;
	}

	/**
	 * Only Foo/set. Custom methods that change data aren't available: they aren't limited to their own entity (like
	 * reading mail) and may delete or change many items. Each one must be reviewed before it's allowed.
	 */
	protected function mayCall(EntityType $entityType, McpKeyEntity $entity, string $methodName): bool
	{
		// Reads like in jmap_read, so the result of a change can be checked in the same call
		if (in_array($methodName, self::READ_METHODS, true) || (self::customMethods($entityType)[$methodName] ?? false)) {
			return true;
		}
		return $entity->mayWrite && in_array($methodName, self::WRITE_METHODS, true);
	}

	protected function allowedMethodsText(): string
	{
		return 'only read methods like in jmap_read, and set on entities with write access,';
	}

	protected function limit(string $methodName, array $params, int $index): array
	{
		if ($methodName !== 'set') {
			return self::limitRead($methodName, $params, $index);
		}

		if (!empty($params['destroy'])) {
			throw new ToolError('Call ' . $index . ': deleting isn\'t possible. Ask the user to delete it in GroupOffice.');
		}
		unset($params['destroy']);

		// E-mail isn't sent during MCP requests. Refused here, so the model can tell the user instead of a failure later.
		if (!empty($params['sendSchedulingMessages'])) {
			throw new ToolError('Call ' . $index . ': invitations can\'t be sent by an AI assistant. Save the event without "sendSchedulingMessages"; participants with a GroupOffice account see it in their calendar. Ask the user to send the invitations in GroupOffice.');
		}

		$count = count((array) ($params['create'] ?? [])) + count((array) ($params['update'] ?? []));
		if ($count === 0) {
			throw new ToolError('Call ' . $index . ': set needs "create" or "update"');
		}
		if ($count > self::MAX_CHANGES) {
			throw new ToolError('Call ' . $index . ': create and update at most ' . self::MAX_CHANGES . ' entities at a time');
		}

		return $params;
	}

	/**
	 * Only what the model doesn't know yet of a set call: the IDs of the created entities and the properties the server
	 * saved differently than sent, like a date that was corrected. Not the whole entity, which the web client needs but
	 * which would fill the model's context. Other entities that were saved along are only listed by ID.
	 */
	protected function compactResponses(array $requests, array $responses, array $createdIds): array
	{
		$params = [];
		foreach ($requests as [, $callParams, $callId]) {
			$params[$callId] = $callParams;
		}

		foreach ($responses as $i => [$method, $result, $callId]) {
			if (!str_ends_with($method, '/set') || !isset($params[$callId])) {
				continue;
			}
			$result = self::asArray($result);
			$create = (array) ($params[$callId]['create'] ?? []);

			// By the real ID. A key may be a creation ID reference like "#n" that the router resolved.
			$update = [];
			foreach ((array) ($params[$callId]['update'] ?? []) as $id => $patch) {
				$id = (string) $id;
				if (str_starts_with($id, '#') && isset($createdIds[substr($id, 1)])) {
					$id = (string) $createdIds[substr($id, 1)];
				}
				$update[$id] = (array) $patch;
			}

			$other = [];
			foreach ((array) ($result['created'] ?? []) as $clientId => $created) {
				$created = self::asArray($created);
				if (!array_key_exists($clientId, $create)) {
					$other['created'][] = $created['id'] ?? $clientId;
					unset($result['created'][$clientId]);
					continue;
				}
				$result['created'][$clientId] = ['id' => $created['id'] ?? null] + self::changedScalars((array) $create[$clientId], $created);
			}

			foreach ((array) ($result['updated'] ?? []) as $id => $updated) {
				if (!isset($update[(string) $id])) {
					$other['updated'][] = (string) $id;
					unset($result['updated'][$id]);
					continue;
				}
				$changed = self::changedScalars($update[(string) $id], self::asArray($updated));
				$result['updated'][$id] = empty($changed) ? null : $changed;
			}

			if (!empty($other)) {
				$result['otherChanges'] = $other;
			}
			unset($result['accountId'], $result['oldState']);
			$responses[$i][1] = array_filter($result, fn($v) => $v !== null && $v !== []);
		}

		return $responses;
	}

	/**
	 * The properties that were sent with a scalar value and that the server saved differently
	 *
	 * Nested values, like the items of an invoice, always differ because the server adds IDs, so they're left out.
	 */
	private static function changedScalars(array $sent, array $saved): array
	{
		$changed = [];
		foreach ($sent as $prop => $value) {
			if (is_array($value) || !array_key_exists($prop, $saved) || is_array($saved[$prop])) {
				continue;
			}
			if (!self::sameValue($value, $saved[$prop])) {
				$changed[$prop] = $saved[$prop];
			}
		}
		return $changed;
	}

	/**
	 * Whether a sent and a saved value are the same, like "2026-11-15" and a date of that day, or "1" and 1
	 */
	private static function sameValue(mixed $sent, mixed $saved): bool
	{
		if (is_numeric($sent) && is_numeric($saved)) {
			return (float) $sent == (float) $saved;
		}
		if (is_string($sent) && is_string($saved) && str_starts_with($saved, $sent)) {
			// A date that the server returns with a time
			return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $sent);
		}
		return $sent === $saved;
	}

	private static function asArray(mixed $value): array
	{
		if ($value instanceof \JsonSerializable) {
			$value = $value->jsonSerialize();
		}
		return (array) $value;
	}
}
