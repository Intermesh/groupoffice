<?php

namespace go\modules\community\mcp\tool;

use go\core\jmap\MethodSchema;
use go\core\jmap\Response;
use go\core\jmap\Router;
use go\core\orm\EntityType;
use go\modules\community\mcp\model\McpKeyEntity;
use go\modules\community\mcp\Server;

/**
 * Runs JMAP methods, like Foo/get or Foo/set, on the entities picked for the key
 *
 * The calls go through the JMAP router as the user, so the same permissions apply as in the web client. Subclasses
 * decide which methods they may call.
 */
abstract class JmapTool extends Tool
{
	const MAX_CALLS = 10;

	/**
	 * Maximum number of entities a call may return or change, so one call can't fill the model's context or change too
	 * much at once
	 */
	const MAX_RESULTS = 100;

	const DEFAULT_LIMIT = 25;

	/**
	 * Standard methods that only read
	 */
	const READ_METHODS = ['get', 'query', 'changes'];

	/**
	 * Standard methods that change data. Others, like import and merge, aren't available to AI assistants.
	 */
	const WRITE_METHODS = ['set'];

	/**
	 * Whether this tool may call a method of an entity
	 */
	abstract protected function mayCall(EntityType $entityType, McpKeyEntity $entity, string $methodName): bool;

	/**
	 * Description of the methods this tool may call, for the error of a refused call
	 */
	abstract protected function allowedMethodsText(): string;

	/**
	 * Limit a read call, so it can't return too much at once
	 *
	 * @throws ToolError
	 */
	protected static function limitRead(string $methodName, array $params, int $index): array
	{
		switch ($methodName) {
			case 'query':
				$limit = (int) ($params['limit'] ?? 0);
				$params['limit'] = $limit <= 0 ? self::DEFAULT_LIMIT : min($limit, self::MAX_RESULTS);
				break;

			case 'get':
				// Without IDs all entities would be returned
				if (!isset($params['#ids'])) {
					if (!isset($params['ids']) || !is_array($params['ids'])) {
						throw new ToolError('Call ' . $index . ': get needs "ids", or "#ids" with the result of a query');
					}
					if (count($params['ids']) > self::MAX_RESULTS) {
						throw new ToolError('Call ' . $index . ': get at most ' . self::MAX_RESULTS . ' IDs at a time');
					}
				}
				break;

			case 'changes':
				$max = (int) ($params['maxChanges'] ?? 0);
				$params['maxChanges'] = $max <= 0 ? self::MAX_RESULTS : min($max, self::MAX_RESULTS);
				break;
		}

		return $params;
	}

	/**
	 * Check and change the params of a call, like limits
	 *
	 * @throws ToolError
	 */
	abstract protected function limit(string $methodName, array $params, int $index): array;

	/**
	 * The custom methods of an entity's controller and whether they only read
	 *
	 * @return array<string, bool> Method name => only reads, by its "@apiReadOnly" tag
	 */
	public static function customMethods(EntityType $entityType): array
	{
		$controllerClass = Router::entityControllerClass($entityType);
		$standard = array_keys(Router::STANDARD_METHODS);
		$methods = [];
		foreach (array_keys(Router::getEntityMethods($entityType)) as $name) {
			if (!in_array($name, $standard, true)) {
				$methods[$name] = MethodSchema::isReadOnly((new \ReflectionMethod($controllerClass, $name))->getDocComment());
			}
		}
		return $methods;
	}

	/**
	 * The methods of an entity that a key may call, for describe_entity
	 *
	 * @return string[]
	 */
	public static function availableMethods(EntityType $entityType, bool $mayWrite): array
	{
		$methods = self::READ_METHODS;
		if ($mayWrite) {
			$methods = array_merge($methods, self::WRITE_METHODS);
		}
		// Only read-only custom methods, see JmapWrite::mayCall()
		foreach (self::customMethods($entityType) as $name => $readOnly) {
			if ($readOnly) {
				$methods[] = $name;
			}
		}
		return $methods;
	}

	public function getInputSchema(): array
	{
		return [
			'type' => 'object',
			'properties' => [
				'calls' => [
					'type' => 'array',
					'minItems' => 1,
					'maxItems' => self::MAX_CALLS,
					'description' => 'Method calls as [method, params, callId], for example ["Note/query", {"filter": {"text": "budget"}, "limit": 10}, "q"].',
					'items' => [
						'type' => 'array',
						'prefixItems' => [
							['type' => 'string', 'description' => 'For example "CalendarEvent/query"'],
							['type' => 'object'],
							['type' => 'string']
						],
						'minItems' => 3,
						'maxItems' => 3
					]
				]
			],
			'required' => ['calls'],
			'additionalProperties' => false
		];
	}

	public function call(array $arguments): array
	{
		$calls = $arguments['calls'] ?? null;
		if (!is_array($calls) || !array_is_list($calls) || empty($calls)) {
			throw new ToolError('"calls" must be a list of [method, params, callId]');
		}
		if (count($calls) > self::MAX_CALLS) {
			throw new ToolError('At most ' . self::MAX_CALLS . ' calls at a time');
		}

		$requests = [];
		foreach ($calls as $i => $call) {
			$requests[] = $this->validateCall($call, $i);
		}

		$responses = $this->runRouter($requests, $createdIds);
		$responses = $this->compactResponses($requests, $responses, $createdIds);
		$result = ['responses' => $responses];
		if (!empty($createdIds)) {
			$result['createdIds'] = $createdIds;
		}
		return $result;
	}

	/**
	 * Change the responses before they're returned, like leaving out what the model already knows
	 *
	 * @param array[] $requests [method, params, callId] for each call
	 * @param array[] $responses [method, result, callId] for each call
	 * @param array $createdIds IDs of the created entities by creation ID
	 * @return array[]
	 */
	protected function compactResponses(array $requests, array $responses, array $createdIds): array
	{
		return $responses;
	}

	/**
	 * Check that a call is an allowed method of a picked entity and limit it
	 *
	 * @return array{string, array, string} The call for the router
	 * @throws ToolError
	 */
	private function validateCall(mixed $call, int $index): array
	{
		if (!is_array($call) || !array_is_list($call) || count($call) != 3) {
			throw new ToolError('Call ' . $index . ' must be [method, params, callId]');
		}
		[$method, $params, $callId] = $call;

		if (!is_string($method) || !preg_match('/^([A-Za-z0-9_]+)\/([A-Za-z]+)$/', $method, $matches)) {
			throw new ToolError('Call ' . $index . ': the method must be like "Note/get"');
		}
		[, $entityName, $methodName] = $matches;

		$entity = $this->key->findEntity($entityName);
		if (!$entity) {
			$tools = (new Server($this->key))->findToolsForEntity($entityName);
			if (!empty($tools)) {
				throw new ToolError('Call ' . $index . ': ' . $entityName . ' has no JMAP methods. Use the tool '
					. implode(' or ', array_map(fn(Tool $tool) => $tool->getName(), $tools)) . ' instead.');
			}
			throw new ToolError('Call ' . $index . ': unknown entity or not allowed for this key: ' . $entityName . '. Call list_entities for the entities you may use.');
		}

		if (!$this->mayCall(EntityType::findByName($entityName), $entity, $methodName)) {
			throw new ToolError('Call ' . $index . ': ' . $this->allowedMethodsText() . ' can be called with this tool on ' . $entityName);
		}

		if ($params === null) {
			$params = [];
		}
		if (!is_array($params) || (!empty($params) && array_is_list($params))) {
			throw new ToolError('Call ' . $index . ': params must be an object');
		}

		if (!is_string($callId) || $callId === '') {
			throw new ToolError('Call ' . $index . ': the callId must be a string');
		}

		// The router replaces a "#" key at any depth by the result of another call. Other keys than "#ids" could
		// replace the limits.
		self::checkResultReferences($params, $index, true);

		return [$method, $this->limit($methodName, $params, $index), $callId];
	}

	/**
	 * Only "#ids" may refer to the result of another call
	 *
	 * @throws ToolError
	 */
	private static function checkResultReferences(array $params, int $index, bool $topLevel): void
	{
		foreach ($params as $name => $value) {
			// The router only resolves a "#" key with "resultOf". Others, like "#n" in "update", refer to a created entity.
			if (is_string($name) && str_starts_with($name, '#') && isset($value['resultOf']) && !($topLevel && $name === '#ids')) {
				throw new ToolError('Call ' . $index . ': only "#ids" may refer to the result of another call');
			}
			if (is_array($value)) {
				self::checkResultReferences($value, $index, false);
			}
		}
	}

	/**
	 * Run the calls through the JMAP router and return their responses
	 *
	 * The history stores the request ID with every change, so it shows which AI assistant made it.
	 *
	 * @param array|null $createdIds Set to the IDs of the created entities by their creation ID
	 * @return array[] [method, result, callId] for each call. The method is "error" for a call that failed.
	 */
	private function runRouter(array $requests, ?array &$createdIds = null): array
	{
		$before = self::responseCount();
		$router = new Router();
		// Short, because the history stores the request ID in a limited column, and the name is chosen by the client
		$router->requestIdPrefix = 'MCP: ' . mb_substr($this->key->name, 0, 50);
		$router->run($requests, false);
		$createdIds = $router->getCreatedIds();
		return array_slice(Response::get()->getData(), $before);
	}

	private static function responseCount(): int
	{
		try {
			return count(Response::get()->getData());
		} catch (\TypeError $e) {
			// No response was added yet in this request
			return 0;
		}
	}
}
