<?php

namespace go\core\imap;

/**
 * Everything the IMAP server answered to one command: the untagged responses and the tagged status at the end
 *
 * ```
 * $result = $connection->execute('UID SEARCH UNSEEN');
 * if ($result->isOk()) {
 *   foreach ($result->find('SEARCH') as $response) {
 *     $uids = array_slice($response->tokens, 1);
 *   }
 * }
 * ```
 */
final readonly class CommandResponse
{
	/**
	 * @param Response[] $responses The untagged responses
	 * @param Response $status The tagged response that ended the command
	 */
	public function __construct(
		public array $responses,
		public Response $status
	) {
	}

	/**
	 * Whether the command succeeded
	 */
	public function isOk(): bool
	{
		return $this->status->isOk();
	}

	/**
	 * The status and text of the tagged response, eg. "NO Mailbox doesn't exist", for an error message
	 */
	public function getStatusText(): string
	{
		return trim($this->status->status . ' ' . $this->status->text);
	}

	/**
	 * The untagged data responses of a kind
	 *
	 * @param string $name The first token, like "LIST" or "SEARCH", or the token after the number, like "FETCH" or
	 *   "EXISTS"
	 * @return Response[]
	 */
	public function find(string $name): array
	{
		return array_values(array_filter($this->responses, fn(Response $response) => $response->getName() === strtoupper($name)));
	}

	/**
	 * The response code with this name, from the tagged status or an untagged status
	 *
	 * @param string $name eg. "COPYUID"
	 * @return array<int, mixed>|null The tokens of the code, like ["COPYUID", "1700000001", "1:2", "10:11"]
	 */
	public function getCode(string $name): ?array
	{
		foreach ([$this->status, ...$this->responses] as $response) {
			if ($response->getCodeName() === strtoupper($name)) {
				return $response->code;
			}
		}
		return null;
	}
}
