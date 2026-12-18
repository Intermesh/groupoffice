<?php

namespace go\modules\legacy\email;

use GO\Base\Mail\Imap;
use GO\Email\Model\Account;
use GO\Email\Model\ImapMailbox;
use PHPUnit\Framework\TestCase;

/**
 * Dovecot doesn't return a parent folder of a shared folder when the user may not look it up. The folder tree must
 * still show the subscribed shared folders below it.
 */
class SharedFolderHierarchyTest extends TestCase
{
	private function folder(string $name, array $attributes = []): array
	{
		return array_merge([
			'delimiter' => '/',
			'name' => $name,
			'marked' => false,
			'noselect' => false,
			'nonexistent' => false,
			'noinferiors' => false,
			'haschildren' => false,
			'hasnochildren' => true,
			'subscribed' => true,
		], $attributes);
	}

	/**
	 * @param array $list LIST responses by pattern
	 * @param array $lsub Subscribed folders by name
	 */
	private function account(array $list, array $lsub): Account
	{
		$imap = new class($list, $lsub) extends Imap {
			public $commands = [];

			public function __construct(private array $list, private array $lsub)
			{
			}

			public function list_folders($listSubscribed = true, $withStatus = false, $namespace = '', $pattern = '*', $isRoot = false)
			{
				$this->commands[] = ($listSubscribed ? 'LSUB ' : 'LIST ') . $pattern;
				if ($listSubscribed) {
					if ($pattern === '*') {
						return $this->lsub;
					}
					$prefix = substr($pattern, 0, -1);
					return array_filter($this->lsub, fn($name) => strpos($name, $prefix) === 0 && strpos(substr($name, strlen($prefix)), '/') === false, ARRAY_FILTER_USE_KEY);
				}
				return $this->list[$pattern] ?? [];
			}

			public function __destruct()
			{
			}
		};

		$account = new class extends Account {
			public Imap $imap;

			public function openImapConnection(string $mailbox = 'INBOX'): Imap
			{
				return $this->imap;
			}
		};
		$account->imap = $imap;
		return $account;
	}

	private function childNames(ImapMailbox $mailbox): array
	{
		$names = [];
		foreach ($mailbox->getChildren(false, false) as $child) {
			if ($child->isVisible()) {
				$names[$child->name] = (bool)$child->noselect;
			}
		}
		ksort($names);
		return $names;
	}

	public function testMissingParentsOfSharedFoldersAreAdded(): void
	{
		$owner = 'Shared/owner@example.com';
		$account = $this->account([
			// Dovecot returns PKO, but not INBOX
			"$owner/%" => ["$owner/PKO" => $this->folder("$owner/PKO", ['noselect' => true, 'haschildren' => true, 'hasnochildren' => false, 'subscribed' => false])],
			"$owner/INBOX/*" => ["$owner/INBOX/Spam" => $this->folder("$owner/INBOX/Spam")],
			"$owner/INBOX/%" => ["$owner/INBOX/Spam" => $this->folder("$owner/INBOX/Spam")],
		], [
			$owner => $this->folder($owner, ['noselect' => true]),
			"$owner/PKO/TEST200" => $this->folder("$owner/PKO/TEST200"),
			"$owner/INBOX/Spam" => $this->folder("$owner/INBOX/Spam"),
		]);

		$mailbox = new ImapMailbox($account, ['name' => $owner, 'delimiter' => '/']);
		$this->assertSame(["$owner/INBOX" => true, "$owner/PKO" => true], $this->childNames($mailbox));

		$inbox = new ImapMailbox($account, ['name' => "$owner/INBOX", 'delimiter' => '/']);
		$this->assertSame(["$owner/INBOX/Spam" => false], $this->childNames($inbox));
	}

	public function testStaleSubscriptionIsNotShown(): void
	{
		$account = $this->account([
			'INBOX/%' => ['INBOX/Sub' => $this->folder('INBOX/Sub')],
		], [
			'INBOX/Sub' => $this->folder('INBOX/Sub'),
			// deleted folder that is still subscribed
			'INBOX/Old/Older' => $this->folder('INBOX/Old/Older'),
		]);

		$mailbox = new ImapMailbox($account, ['name' => 'INBOX', 'delimiter' => '/']);
		$this->assertSame(['INBOX/Sub' => false], $this->childNames($mailbox));
	}

	public function testNoExtraCommandsWhenNothingIsMissing(): void
	{
		$account = $this->account([
			'INBOX/%' => ['INBOX/Sub' => $this->folder('INBOX/Sub', ['haschildren' => true, 'hasnochildren' => false])],
		], [
			'INBOX/Sub' => $this->folder('INBOX/Sub'),
			'INBOX/Sub/Deeper' => $this->folder('INBOX/Sub/Deeper'),
		]);

		$mailbox = new ImapMailbox($account, ['name' => 'INBOX', 'delimiter' => '/']);
		$this->assertSame(['INBOX/Sub' => false], $this->childNames($mailbox));
		$this->assertSame(['LIST INBOX/%', 'LSUB *'], $account->imap->commands);
	}
}
