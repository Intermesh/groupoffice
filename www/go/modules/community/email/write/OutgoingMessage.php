<?php

namespace go\modules\community\email\write;

use go\core\jmap\SetError;
use go\modules\community\email\model\Email;
use go\modules\community\email\model\EmailAccount;
use go\modules\community\email\model\Identity;

/**
 * A message that EmailSubmission/set is about to send, for the listeners of
 * {@see \go\modules\community\email\model\EmailSubmission::EVENT_BEFORE_SEND}
 *
 * A listener can change the message, like signing or encrypting it, and can take the properties of the submission
 * that it adds to JMAP, like "smime". A property that no listener takes is refused. When the message changes, what
 * was sent replaces the draft, so the sent copy is the message as it was sent.
 */
final class OutgoingMessage
{
	private ?string $draftSource = null;

	private ?string $source = null;

	private ?SetError $error = null;

	/**
	 * @var array<string, mixed> The properties of the submission that no listener took yet
	 */
	private array $properties;

	/**
	 * @param \Closure(): string $readDraft Reads the source of the draft from the mail server, throws
	 *   {@see UnsendableMessage}. It's read when it's needed, so a submission with an unknown property is refused
	 *   without connecting.
	 * @param array<string, mixed> $properties The properties of the submission that EmailSubmission doesn't know
	 */
	public function __construct(
		public readonly EmailAccount $account,
		public readonly Identity $identity,
		public readonly Email $email,
		private readonly \Closure $readDraft,
		array $properties
	) {
		$this->properties = $properties;
	}

	/**
	 * The message as it will be sent, with CRLF line breaks
	 *
	 * @throws UnsendableMessage When the draft can't be read
	 */
	public function getSource(): string
	{
		return $this->source ?? $this->getDraftSource();
	}

	/**
	 * The draft as the composer stored it
	 *
	 * @throws UnsendableMessage When the draft can't be read
	 */
	public function getDraftSource(): string
	{
		return $this->draftSource ??= ($this->readDraft)();
	}

	/**
	 * Send another message instead, like the signed one. The envelope stays as the draft gives it.
	 */
	public function setSource(string $source): void
	{
		$this->source = $source;
	}

	/**
	 * Whether a listener changed the message
	 */
	public function isChanged(): bool
	{
		return isset($this->source) && $this->source !== $this->draftSource;
	}

	/**
	 * Take a property of the submission that the listener handles
	 *
	 * @return mixed The value, or null when the submission doesn't have it
	 */
	public function takeProperty(string $name): mixed
	{
		$value = $this->properties[$name] ?? null;
		unset($this->properties[$name]);
		return $value;
	}

	/**
	 * The properties that no listener took
	 *
	 * @return string[]
	 */
	public function getUnknownProperties(): array
	{
		return array_keys($this->properties);
	}

	/**
	 * Don't send the message, with this error for the client
	 */
	public function refuse(SetError $error): void
	{
		$this->error ??= $error;
	}

	public function getError(): ?SetError
	{
		return $this->error;
	}
}
