<?php

namespace go\modules\community\email\model;

use go\core\acl\model\AclItemEntity;
use go\core\db\Criteria;
use go\core\orm\Filters;
use go\core\orm\Mapping;
use go\core\util\DateTime;
use go\modules\community\email\write\OutgoingMessage;

/**
 * A message that was sent, with EmailSubmission/set (RFC 8621)
 *
 * It's sent right away, so the undo status is always "final", and delivery status notifications aren't tracked.
 * Reading needs read permission on the e-mail account, sending needs "Use account", see the controller.
 *
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-7
 */
class EmailSubmission extends AclItemEntity
{
	/**
	 * Fired when a message is sent, like savedsentitem of the old e-mail module, eg. to link it to the contacts it was
	 * sent to. A failing listener doesn't fail the submission: the message was sent.
	 *
	 * @param EmailAccount $account
	 * @param Email $email The message that was sent, which may become the sent copy or be deleted after this
	 * @param string $source The MIME source as it was sent, with its Bcc header
	 */
	const EVENT_SENT = 'sent';

	/**
	 * Fired before a message is sent, so a module can change it, like signing or encrypting it, or refuse to send it.
	 * A module can also handle properties of the submission that it adds to JMAP. See {@see OutgoingMessage}.
	 *
	 * @param OutgoingMessage $message
	 */
	const EVENT_BEFORE_SEND = 'beforesend';

	public ?string $id;

	/**
	 * The e-mail account. GroupOffice extension.
	 */
	protected ?int $emailAccountId = null;

	protected ?int $identityId = null;

	/**
	 * Null when the e-mail was deleted, like a draft after sending
	 */
	protected ?int $emailId = null;

	protected ?int $threadId = null;

	/**
	 * The envelope as JSON
	 */
	protected ?string $envelope = null;

	protected ?DateTime $sendAt = null;

	protected string $undoStatus = 'final';

	protected ?int $createdBy = null;

	protected static function defineMapping(): Mapping
	{
		return parent::defineMapping()->addTable('email_submission');
	}

	protected static function aclEntityClass(): string
	{
		return EmailAccount::class;
	}

	protected static function aclEntityKeys(): array
	{
		return ['emailAccountId' => 'id'];
	}

	protected static function defineFilters(): Filters
	{
		return parent::defineFilters()
			->add('emailAccountId', function (Criteria $criteria, $value) {
				$criteria->where('email_submission.emailAccountId', '=', $value);
			})
			->add('identityIds', function (Criteria $criteria, $value) {
				$criteria->where('email_submission.identityId', 'IN', (array) $value);
			})
			->add('emailIds', function (Criteria $criteria, $value) {
				$criteria->where('email_submission.emailId', 'IN', (array) $value);
			})
			->add('threadIds', function (Criteria $criteria, $value) {
				$criteria->where('email_submission.threadId', 'IN', (array) $value);
			})
			->add('undoStatus', function (Criteria $criteria, $value) {
				$criteria->where('email_submission.undoStatus', '=', $value);
			})
			->addDateTime('before', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_submission.sendAt', '<', $value);
			})
			->addDateTime('after', function (Criteria $criteria, $comparator, $value) {
				$criteria->where('email_submission.sendAt', '>=', $value);
			});
	}

	protected static function defaultSort(): array
	{
		return ['sendAt' => 'DESC', 'id' => 'DESC'];
	}

	/**
	 * Record a message that was sent
	 *
	 * @param array{mailFrom: array, rcptTo: array} $envelope
	 * @throws \Exception When it can't be saved
	 */
	public static function record(EmailAccount $account, Identity $identity, Email $email, array $envelope): self
	{
		$submission = new self();
		$submission->emailAccountId = (int) $account->id;
		$submission->identityId = (int) $identity->id;
		$submission->emailId = (int) $email->id;
		$submission->threadId = isset($email->threadId) ? (int) $email->threadId : null;
		$submission->envelope = json_encode($envelope, JSON_THROW_ON_ERROR);
		$submission->sendAt = new DateTime();
		$userId = go()->getUserId();
		$submission->createdBy = isset($userId) ? (int) $userId : null;
		if (!$submission->save()) {
			throw new \Exception("Couldn't save the submission: " . $submission->getValidationErrorsAsString());
		}
		return $submission;
	}

	/**
	 * The e-mail account. GroupOffice extension.
	 */
	public function getEmailAccountId(): ?string
	{
		return isset($this->emailAccountId) ? (string) $this->emailAccountId : null;
	}

	public function getIdentityId(): ?string
	{
		return isset($this->identityId) ? (string) $this->identityId : null;
	}

	public function getEmailId(): ?string
	{
		return isset($this->emailId) ? (string) $this->emailId : null;
	}

	public function getThreadId(): ?string
	{
		return isset($this->threadId) ? (string) $this->threadId : null;
	}

	/**
	 * The SMTP envelope: mailFrom and rcptTo, with addresses like {"email": "...", "parameters": null}
	 */
	public function getEnvelope(): ?array
	{
		return isset($this->envelope) ? json_decode($this->envelope, true) : null;
	}

	public function getSendAt(): ?DateTime
	{
		return $this->sendAt;
	}

	/**
	 * Always "final": a message is sent right away and can't be cancelled
	 */
	public function getUndoStatus(): string
	{
		return $this->undoStatus;
	}

	/**
	 * Delivery isn't tracked
	 */
	public function getDeliveryStatus(): ?array
	{
		return null;
	}

	/**
	 * @return string[] Delivery status notifications aren't tracked
	 */
	public function getDsnBlobIds(): array
	{
		return [];
	}

	/**
	 * @return string[] Read receipts aren't tracked
	 */
	public function getMdnBlobIds(): array
	{
		return [];
	}
}
