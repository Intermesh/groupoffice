<?php

namespace go\modules\community\email\sync;

use go\core\db\Query;
use go\core\http\PostResponseProcessor;
use go\core\imap\Mailbox as ImapMailbox;
use go\modules\community\email\model\EmailAccount;
use Throwable;

/**
 * Reads the previews of indexed messages that don't have one yet, after the response
 *
 * The sync reads the previews of new messages and of the messages of the last days ({@see MailboxSync::PREVIEW_DAYS}).
 * Older messages get theirs when a client reads them with Email/get: the list shows them without a preview first, and
 * with it after the change of the e-mails.
 */
final class PreviewFill
{
	/**
	 * The most messages of one request
	 */
	const MAX = 200;

	/**
	 * Seconds that the mail server may take
	 */
	const TIME_LIMIT = 20;

	/**
	 * @var array<int, true> The e-mails of this request that will be filled already
	 */
	private static array $requested = [];

	/**
	 * Read the previews of the e-mails without one after the response
	 *
	 * The caller checked that the user may read them.
	 *
	 * @param array<int|string> $emailIds
	 */
	public static function request(array $emailIds): void
	{
		$ids = [];
		foreach ($emailIds as $id) {
			if (!isset(self::$requested[(int) $id])) {
				$ids[] = self::$requested[(int) $id] = (int) $id;
			}
		}
		$ids = array_slice(array_filter($ids), 0, self::MAX);
		if ($ids && self::findMissing($ids)) {
			PostResponseProcessor::get()->addTask(fn() => self::run($ids));
		}
	}

	/**
	 * The location of the e-mails without a preview: one mailbox each
	 *
	 * @param int[] $emailIds
	 * @return array<int, array<int, array<int, int>>> E-mail ID by UID, by mailbox ID, by account ID
	 */
	private static function findMissing(array $emailIds): array
	{
		$rows = (new Query())
			->select('e.id, e.emailAccountId, m.mailboxId, m.uid')
			->from('email_email', 'e')
			->join('email_map', 'm', 'm.emailId = e.id')
			->where('e.id', 'IN', $emailIds)
			->andWhere('e.preview', 'IS', null)
			->orderBy(['m.mailboxId' => 'ASC'])
			->all();
		$missing = [];
		$found = [];
		foreach ($rows as $row) {
			// one location is enough, like the first of a Gmail message with several labels
			if (!isset($found[$row['id']])) {
				$found[$row['id']] = true;
				$missing[(int) $row['emailAccountId']][(int) $row['mailboxId']][(int) $row['uid']] = (int) $row['id'];
			}
		}
		return $missing;
	}

	/**
	 * Read and save the previews
	 *
	 * An account whose login failed isn't tried: many mail servers block an IP after failed logins. A failure leaves the
	 * previews empty, so the next request tries again.
	 *
	 * @param int[] $emailIds
	 */
	public static function run(array $emailIds): void
	{
		foreach (self::findMissing($emailIds) as $accountId => $mailboxes) {
			$state = AccountSync::findState($accountId);
			if (($state['status'] ?? null) === AccountSync::STATUS_NEEDS_ATTENTION) {
				continue;
			}
			$account = EmailAccount::findById($accountId);
			if (!$account) {
				continue;
			}
			$connection = null;
			try {
				$connection = $account->connectImap();
				$connection->setResponseTimeLimit(self::TIME_LIMIT);
				$index = new EmailIndex($accountId, (int) $account->getAclId());
				foreach ($mailboxes as $mailboxId => $emailIdsByUid) {
					$imapName = (new Query())->selectSingleValue('imapName')->from('email_mailbox')->where('id', '=', $mailboxId)->single();
					if (!is_string($imapName)) {
						continue;
					}
					$imap = ImapMailbox::forName($connection, $imapName);
					$messages = $imap->getMessagesUnsorted(array_keys($emailIdsByUid), ['BODYSTRUCTURE']);
					$previews = [];
					foreach (PreviewReader::read($imap, $messages) as $uid => $preview) {
						if (isset($emailIdsByUid[$uid])) {
							$previews[$emailIdsByUid[$uid]] = $preview;
						}
					}
					$index->setPreviews($previews);
				}
				$index->flush();
			} catch (Throwable $e) {
				go()->debug("Previews of account " . $accountId . " could not be read: " . $e->getMessage());
			} finally {
				try {
					$connection?->disconnect();
				} catch (Throwable $e) {
					// the connection may be gone already, like after the time limit
				}
			}
		}
	}
}
