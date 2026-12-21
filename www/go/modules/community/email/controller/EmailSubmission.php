<?php

namespace go\modules\community\email\controller;

use go\core\ErrorHandler;
use go\core\fs\Blob;
use go\core\jmap\EntityController;
use go\core\jmap\exception\InvalidArguments;
use go\core\jmap\exception\StateMismatch;
use go\core\jmap\Response;
use go\core\jmap\SetError;
use go\core\mail\AddressList;
use go\core\mail\Mailer;
use go\core\mail\MimeDecode;
use go\core\model\Acl;
use go\core\orm\EntityType;
use go\core\util\ArrayObject;
use go\core\util\DateTime;
use go\modules\community\email\body\EmailBodyReader;
use go\modules\community\email\model;
use go\modules\community\email\write\EmailWriter;
use go\modules\community\email\write\OutgoingMessage;
use go\modules\community\email\write\UnsendableMessage;
use PHPMailer\PHPMailer\PHPMailer;

/**
 * The JMAP methods of e-mail submissions: sending messages (RFC 8621)
 *
 * Reading needs read permission on the e-mail account. Sending needs "Use account", like in the old e-mail module. A
 * message is sent right away through the SMTP server of the account, see {@see Mailer::sendMime()}, so it can't be
 * cancelled.
 *
 * @extends EntityController<\go\modules\community\email\model\EmailSubmission>
 * @link https://www.rfc-editor.org/rfc/rfc8621.html#section-7
 */
class EmailSubmission extends EntityController
{
	protected function entityClass(): string
	{
		return model\EmailSubmission::class;
	}

	/**
	 * Handles EmailSubmission/query
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-7.3
	 */
	public function query(array $params): ArrayObject
	{
		return $this->defaultQuery($params);
	}

	/**
	 * Handles EmailSubmission/get
	 *
	 * @throws \Exception
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-7.1
	 */
	public function get(array $params): ArrayObject
	{
		return $this->defaultGet($params);
	}

	/**
	 * Handles EmailSubmission/changes
	 *
	 * @throws InvalidArguments
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-7.2
	 */
	public function changes(array $params): ArrayObject
	{
		return $this->defaultChanges($params);
	}

	/**
	 * Handles EmailSubmission/set
	 *
	 * Creating sends an e-mail of the account as it is, with an identity of the account: its From must be the address
	 * of the identity. The envelope is made from the headers, so "envelope" must be null. Updating can only try to
	 * cancel, which isn't possible: "cannotUnsend". Destroying removes the record, not the message.
	 *
	 * Then "onSuccessUpdateEmail" and "onSuccessDestroyEmail" change the e-mails of the submissions that were created,
	 * like moving a draft to the sent folder, in an implicit Email/set with the normal permission checks. Its response
	 * follows this one.
	 *
	 * @throws InvalidArguments
	 * @throws StateMismatch
	 * @see https://www.rfc-editor.org/rfc/rfc8621.html#section-7.5
	 */
	public function set(array $params): ArrayObject
	{
		$allowed = ['accountId', 'ifInState', 'create', 'update', 'destroy', 'onSuccessUpdateEmail', 'onSuccessDestroyEmail'];
		if (array_diff(array_keys($params), $allowed)) {
			throw new InvalidArguments("EmailSubmission/set takes " . implode(", ", $allowed));
		}
		$create = $this->objectParam($params, 'create');
		$update = $this->objectParam($params, 'update');
		$onSuccessUpdate = $this->objectParam($params, 'onSuccessUpdateEmail');
		$destroy = $params['destroy'] ?? [];
		$onSuccessDestroy = $params['onSuccessDestroyEmail'] ?? [];
		if (!is_array($destroy) || !array_is_list($destroy) || !is_array($onSuccessDestroy) || !array_is_list($onSuccessDestroy)) {
			throw new InvalidArguments("destroy and onSuccessDestroyEmail must be lists of IDs");
		}
		foreach ($onSuccessUpdate as $patch) {
			if (!is_array($patch) && !is_object($patch)) {
				throw new InvalidArguments("onSuccessUpdateEmail must have patches");
			}
		}
		if (count($create) + count($update) + count($destroy) > \go\core\jmap\Capabilities::get()->maxObjectsInSet) {
			throw new InvalidArguments("Too many objects, the maximum is " . \go\core\jmap\Capabilities::get()->maxObjectsInSet);
		}
		$oldState = $this->getState();
		if (isset($params['ifInState']) && $params['ifInState'] !== $oldState) {
			throw new StateMismatch("State mismatch. The server state " . $oldState . ' does not match your state ' . $params['ifInState']);
		}

		$result = new ArrayObject([
			'accountId' => $params['accountId'] ?? null,
			'oldState' => $oldState,
			'newState' => null,
			'created' => null,
			'notCreated' => null,
			'updated' => null,
			'notUpdated' => null,
			'destroyed' => null,
			'notDestroyed' => null,
		]);

		// submission ID and "#" + creation ID => e-mail ID, of the submissions created now
		$emailIds = [];
		foreach ($create as $clientId => $submission) {
			$sent = $this->send((array) $submission);
			if ($sent instanceof SetError) {
				$result['notCreated'][$clientId] = $sent;
				continue;
			}
			$result['created'][$clientId] = [
				'id' => $sent->id,
				'threadId' => $sent->getThreadId(),
				'envelope' => $sent->getEnvelope(),
				'sendAt' => $sent->getSendAt(),
				'undoStatus' => $sent->getUndoStatus(),
			];
			if ($sent->getEmailId() !== null) {
				$emailIds['#' . $clientId] = $emailIds[$sent->id] = $sent->getEmailId();
			}
		}

		foreach ($update as $id => $patch) {
			$submission = model\EmailSubmission::findById($id);
			if (!$submission || !$submission->hasPermissionLevel(Acl::LEVEL_READ)) {
				$result['notUpdated'][$id] = new SetError('notFound');
			} else if (((array) $patch) === ['undoStatus' => 'canceled']) {
				$result['notUpdated'][$id] = new SetError('cannotUnsend', "The message has been sent");
			} else {
				$result['notUpdated'][$id] = new SetError('invalidProperties', "Only undoStatus can be changed", array_keys((array) $patch));
			}
		}

		foreach ($destroy as $id) {
			$submission = is_string($id) || is_int($id) ? model\EmailSubmission::findById($id) : null;
			if (!$submission || !$submission->hasPermissionLevel(Acl::LEVEL_READ)) {
				$result['notDestroyed'][$id] = new SetError('notFound');
			} else if (!$submission->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
				$result['notDestroyed'][$id] = new SetError('forbidden', go()->t("Permission denied"));
			} else if (!model\EmailSubmission::delete(['id' => $submission->id])) {
				$result['notDestroyed'][$id] = new SetError('serverFail');
			} else {
				$result['destroyed'][] = $id;
			}
		}

		// write the queued changes, like defaultSet()
		EntityType::push();
		$result['newState'] = $this->getState();

		$this->changeEmails($params['accountId'] ?? null, $emailIds, $onSuccessUpdate, $onSuccessDestroy);

		return $result;
	}

	/**
	 * Send an e-mail, for EmailSubmission/set create
	 *
	 * The permission is checked before connecting to the mail server.
	 *
	 * @param array<string, mixed> $submission
	 */
	private function send(array $submission): model\EmailSubmission|SetError
	{
		// the others may be properties of modules, see model\EmailSubmission::EVENT_BEFORE_SEND
		$extensions = array_diff_key($submission, array_flip(['identityId', 'emailId', 'envelope']));
		if (isset($submission['envelope'])) {
			return new SetError('invalidProperties', "The envelope is made from the message: it must be null", ['envelope']);
		}

		// unknown to a user who may not read them, so it doesn't tell that they exist
		$identityId = $submission['identityId'] ?? null;
		$identity = is_string($identityId) && ctype_digit($identityId) ? model\Identity::findById($identityId) : null;
		if (!$identity || !$identity->hasPermissionLevel(Acl::LEVEL_READ)) {
			return new SetError('invalidProperties', "Unknown identity", ['identityId']);
		}
		$emailId = $submission['emailId'] ?? null;
		$email = is_string($emailId) && ctype_digit($emailId) ? model\Email::findById($emailId) : null;
		if (!$email || !$email->hasPermissionLevel(Acl::LEVEL_READ)) {
			return new SetError('invalidProperties', "Unknown e-mail", ['emailId']);
		}
		if ($identity->getEmailAccountId() !== (string) $email->emailAccountId) {
			return new SetError('invalidProperties', "The identity and the e-mail must be of the same account", ['identityId']);
		}
		$account = model\EmailAccount::findById($email->emailAccountId);
		if (!$account->hasPermissionLevel(model\EmailAccount::LEVEL_USE)) {
			return new SetError('forbidden', go()->t("Permission denied"));
		}
		if (isset(Mailer::$sendingDisabled)) {
			return new SetError('forbiddenToSend', Mailer::$sendingDisabled);
		}

		$outgoing = new OutgoingMessage($account, $identity, $email, fn() => $this->readDraft($email), $extensions);
		try {
			model\EmailSubmission::fireEvent(model\EmailSubmission::EVENT_BEFORE_SEND, $outgoing);
			if ($outgoing->getError()) {
				return $outgoing->getError();
			}
			if ($outgoing->getUnknownProperties()) {
				return new SetError('invalidProperties', "These properties can't be set", $outgoing->getUnknownProperties());
			}
			$envelope = $this->envelope($outgoing->getDraftSource(), $identity);
			if ($envelope instanceof SetError) {
				return $envelope;
			}
			$source = $outgoing->getSource();
		} catch (UnsendableMessage $e) {
			return $e->error;
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Preparing e-mail " . $email->id . " for sending failed");
			return new SetError('serverFail', "The message couldn't be prepared for sending");
		}

		try {
			if (!(new Mailer())->setEmailAccount($account)->sendMime($source)) {
				throw new \Exception("The message wasn't sent");
			}
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Sending e-mail " . $email->id . " of account " . $account->id . " failed");
			// the error of the SMTP server, like a refused recipient, helps the user
			return new SetError('serverFail', $e instanceof \PHPMailer\PHPMailer\Exception ? $e->getMessage() : "The message couldn't be sent");
		}

		try {
			model\EmailSubmission::fireEvent(model\EmailSubmission::EVENT_SENT, $account, $email, $source);
		} catch (\Throwable $e) {
			// it was sent: the client mustn't send it again
			ErrorHandler::logException($e, "E-mail " . $email->id . " was sent, but a listener of the sent event failed");
		}

		if ($outgoing->isChanged()) {
			$email = $this->replaceDraft($account, $email, $source);
		}

		try {
			return model\EmailSubmission::record($account, $identity, $email, $envelope);
		} catch (\Throwable $e) {
			// it was sent: the client mustn't send it again
			ErrorHandler::logException($e, "E-mail " . $email->id . " was sent, but the submission couldn't be saved");
			return new SetError('serverFail', "The message was sent, but it couldn't be recorded");
		}
	}

	/**
	 * The source of the draft to send
	 *
	 * @throws UnsendableMessage
	 */
	private function readDraft(model\Email $email): string
	{
		$reader = new EmailBodyReader();
		try {
			$message = $reader->findMessage($email);
			$source = $message?->getSource();
		} catch (\Throwable $e) {
			ErrorHandler::logException($e, "Reading e-mail " . $email->id . " to send it failed");
			throw new UnsendableMessage(new SetError('serverFail', "The mail server couldn't be reached"), $e);
		} finally {
			$reader->close();
		}
		if (!isset($source)) {
			throw new UnsendableMessage(new SetError('invalidProperties', "The e-mail is no longer on the mail server", ['emailId']));
		}
		return $source;
	}

	/**
	 * Put the message as it was sent in the place of the draft, like a signed or encrypted message, so the sent copy is
	 * what the recipients got and an encrypted message doesn't stay readable on the server
	 *
	 * @return model\Email The new message, or the draft when it couldn't be replaced
	 */
	private function replaceDraft(model\EmailAccount $account, model\Email $draft, string $source): model\Email
	{
		$writer = new EmailWriter($account);
		try {
			$blob = Blob::fromString($source);
			$blob->name = 'message.eml';
			$blob->type = 'message/rfc822';
			if (!$blob->save()) {
				throw new \Exception($blob->getValidationErrorsAsString());
			}
			$mailboxIds = array_map('intval', array_keys($draft->getMailboxIds()));
			$keywords = array_keys((array) $draft->getKeywords());
			$emailId = $writer->import($blob, $mailboxIds, $keywords, new DateTime());
			if ($emailId instanceof SetError) {
				throw new \Exception($emailId->description ?? $emailId->type);
			}
			$errors = $writer->destroy([(int) $draft->id]);
			if ($errors) {
				ErrorHandler::log("The draft " . $draft->id . " stays next to the message that was sent: " . reset($errors)->description);
			}
			EntityType::push();
			return model\Email::findById($emailId) ?? $draft;
		} catch (\Throwable $e) {
			// it was sent: the draft becomes the sent copy
			ErrorHandler::logException($e, "The sent message couldn't replace draft " . $draft->id);
			return $draft;
		} finally {
			$writer->close();
		}
	}

	/**
	 * The SMTP envelope, from the headers as {@see \go\core\mail\PHPMailer::sendMime()} reads them
	 *
	 * The From must be the address of the identity, and so must the Sender when there is one.
	 *
	 * @return array{mailFrom: array, rcptTo: array}|SetError
	 */
	private function envelope(string $source, model\Identity $identity): array|SetError
	{
		$end = strpos($source, "\r\n\r\n");
		$header = $end === false ? $source : substr($source, 0, $end + 4);
		// MimeDecode keeps the first of a repeated From, so a second one could show another sender
		$counts = array_count_values(array_map(fn($field) => strtolower(trim($field['name'])), MimeDecode::parseHeaders($header)));
		foreach (['from', 'sender', 'to', 'cc', 'bcc'] as $name) {
			if (($counts[$name] ?? 0) > 1) {
				return new SetError('invalidEmail', "The e-mail has more than one " . $name . " header", [$name]);
			}
		}

		$decoder = new MimeDecode($header);
		$decoder->includeBodies = false;
		$decoder->decodeHeaders = true;
		try {
			$headers = $decoder->decodeToArray()->headers ?? [];
		} catch (\Throwable $e) {
			return new SetError('invalidEmail', "The headers of the e-mail can't be read");
		}

		$fields = [];
		foreach (['from', 'sender', 'to', 'cc', 'bcc'] as $name) {
			$value = $headers[$name] ?? '';
			if (!is_string($value)) {
				return new SetError('invalidEmail', "The e-mail has more than one " . $name . " header", [$name]);
			}
			// as sendMime() reads them
			$fields[$name] = $name !== 'from' && $name !== 'sender' && str_contains($value, 'undisclosed') ? '' : str_replace('mailto:', '', $value);
		}

		$identityEmail = strtolower($identity->getEmail());
		$from = new AddressList($fields['from']);
		$sender = new AddressList($fields['sender']);
		if (count($from) !== 1 || strtolower($from[0]->getEmail()) !== $identityEmail
			|| count($sender) > 1 || (count($sender) === 1 && strtolower($sender[0]->getEmail()) !== $identityEmail)) {
			return new SetError('forbiddenFrom', "The message must be from the address of the identity");
		}

		$rcptTo = [];
		$invalid = [];
		foreach (['to', 'cc', 'bcc'] as $name) {
			foreach ((new AddressList($fields[$name]))->toArray() as $address) {
				$email = $address->getEmail();
				if (!PHPMailer::validateAddress($email)) {
					$invalid[] = $email;
				}
				$rcptTo[strtolower($email)] = ['email' => $email, 'parameters' => null];
			}
		}
		if ($invalid) {
			$error = new class('invalidRecipients', "Invalid recipients") extends SetError {
				/** @var string[] */
				public array $invalidRecipients = [];
			};
			$error->invalidRecipients = $invalid;
			return $error;
		}
		if (!$rcptTo) {
			return new SetError('noRecipients', "The message has no recipients");
		}

		return ['mailFrom' => ['email' => $identity->getEmail(), 'parameters' => null], 'rcptTo' => array_values($rcptTo)];
	}

	/**
	 * The implicit Email/set of onSuccessUpdateEmail and onSuccessDestroyEmail, for the submissions created now
	 *
	 * @param array<string, string> $emailIds Submission ID and "#" + creation ID => e-mail ID
	 * @param array<string, mixed> $update
	 * @param array<mixed> $destroy
	 */
	private function changeEmails(?string $accountId, array $emailIds, array $update, array $destroy): void
	{
		$emailUpdate = [];
		foreach ($update as $submissionId => $patch) {
			if (isset($emailIds[$submissionId])) {
				$emailUpdate[$emailIds[$submissionId]] = $patch;
			}
		}
		$emailDestroy = [];
		foreach ($destroy as $submissionId) {
			if (is_string($submissionId) && isset($emailIds[$submissionId])) {
				$emailDestroy[] = $emailIds[$submissionId];
			}
		}
		if (!$emailUpdate && !$emailDestroy) {
			return;
		}

		try {
			$response = (new Email())->set(['accountId' => $accountId, 'update' => $emailUpdate, 'destroy' => $emailDestroy]);
			Response::get()->addFollowUp('Email/set', $response);
		} catch (\Throwable $e) {
			// the messages were sent: the submissions stand
			ErrorHandler::logException($e, "Changing the e-mails after sending failed");
			Response::get()->addFollowUp('error', ['type' => 'serverFail', 'message' => "The e-mails couldn't be changed after sending"]);
		}
	}

	/**
	 * An object param of set, like "create"
	 *
	 * @return array<string, mixed>
	 * @throws InvalidArguments
	 */
	private function objectParam(array $params, string $name): array
	{
		$value = $params[$name] ?? [];
		if (!is_array($value) && !is_object($value)) {
			throw new InvalidArguments($name . " must be an object");
		}
		return (array) $value;
	}
}
