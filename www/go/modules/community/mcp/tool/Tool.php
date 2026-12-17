<?php

namespace go\modules\community\mcp\tool;

use go\modules\community\mcp\model\McpKey;

/**
 * A tool that an AI client can call
 *
 * The tool runs as the owner of the key and may only use the entities picked for it.
 */
abstract class Tool
{
	public function __construct(protected McpKey $key)
	{
	}

	/**
	 * Name used by the AI client. Letters, digits and "_" only, because some clients reject other characters.
	 */
	abstract public function getName(): string;

	abstract public function getTitle(): string;

	/**
	 * What the tool does, for the model. It decides when to call the tool based on this.
	 */
	abstract public function getDescription(): string;

	/**
	 * JSON Schema of the arguments
	 */
	abstract public function getInputSchema(): array;

	/**
	 * Entity that this tool reads or changes in place of JMAP, like "LinkedEmail", which has no JMAP API
	 *
	 * A JMAP call on this entity refers the model to the tool, see {@see JmapTool}.
	 */
	public function getEntityName(): ?string
	{
		return null;
	}

	/**
	 * Whether the tool only reads data. Clients may run read-only tools without asking the user.
	 */
	public function isReadOnly(): bool
	{
		return true;
	}

	/**
	 * Whether the tool may change or remove existing data. Clients ask the user before they run it.
	 */
	public function isDestructive(): bool
	{
		return !$this->isReadOnly();
	}

	/**
	 * Run the tool
	 *
	 * @param array $arguments The arguments, as described by {@see getInputSchema()}
	 * @return array The result. It's returned to the client as structured content and as JSON text.
	 * @throws ToolError When the tool can't do what was asked. The message is shown to the model so it can correct the call.
	 */
	abstract public function call(array $arguments): array;

	/**
	 * The content blocks and structured content of a result of {@see call()}
	 *
	 * By default the result is returned as JSON text and as structured content. Override it to return other content,
	 * like an image.
	 *
	 * @return array{content: array, structuredContent: array|\stdClass}
	 */
	public function toResult(array $result): array
	{
		return [
			'content' => [['type' => 'text', 'text' => self::encode($result)]],
			'structuredContent' => empty($result) ? new \stdClass() : $result
		];
	}

	/**
	 * The content blocks and structured content of an error
	 *
	 * @return array{content: array, structuredContent: array}
	 */
	public static function toErrorResult(string $message): array
	{
		$result = ['error' => $message];
		return ['content' => [['type' => 'text', 'text' => self::encode($result)]], 'structuredContent' => $result];
	}

	/**
	 * Encode a result as JSON. Invalid UTF-8, like in a file or e-mail, is replaced instead of failing.
	 */
	public static function encode(array $data): string
	{
		return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
	}

	/**
	 * The tool definition for tools/list
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->getName(),
			'title' => $this->getTitle(),
			'description' => $this->getDescription(),
			'inputSchema' => $this->getInputSchema(),
			'annotations' => [
				'title' => $this->getTitle(),
				'readOnlyHint' => $this->isReadOnly(),
				'destructiveHint' => $this->isDestructive(),
				'idempotentHint' => $this->isReadOnly(),
				'openWorldHint' => false
			]
		];
	}

	/**
	 * Schema of an object without properties. An empty PHP array would become a JSON array.
	 */
	protected static function noArguments(): array
	{
		return ['type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false];
	}
}
