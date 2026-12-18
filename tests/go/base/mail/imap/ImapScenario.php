<?php

namespace go\base\mail\imap;

use GO\Base\Mail\Imap;

/**
 * A fixed sequence of calls on {@see Imap}, used to record a session with record.php and to replay it in
 * {@see \go\base\mail\ImapReplayTest}
 *
 * The scenario only changes its own folder: it creates {@see ROOT}, appends the messages of the corpus folder,
 * reads, flags, copies, moves and deletes them and removes the folder again. It refuses to start when the folder
 * already exists, so it never touches mail it didn't create.
 *
 * Every call and its result is returned. Later calls take their arguments from earlier results (UIDs, part numbers),
 * so the scenario runs the same on every server. Don't reorder or change steps without recording all sessions again:
 * a replay must send exactly the commands of the recording.
 */
class ImapScenario
{
	const ROOT = 'GO IMAP scenario';

	/** Strings longer than this are compared by hash */
	const MAX_STRING_LENGTH = 2048;

	private array $steps = [];

	public function __construct(private Imap $imap)
	{
	}

	/**
	 * Clear the state the IMAP client keeps between connections, so a recording and a replay send the same commands
	 *
	 * The client caches the capabilities, the delimiter, disabled capabilities and sort results in the session.
	 */
	public static function reset(): void
	{
		$values = &\GO::session()->values;
		foreach (array_keys($values ?? []) as $key) {
			if (in_array($key, ['GO_IMAP', 'imap_delimiter', 'emailmod'], true) || str_starts_with($key, 'imap_disable_capabilites_')) {
				unset($values[$key]);
			}
		}
		\GO::config()->disable_imap_capabilities = '';
	}

	/**
	 * Run the scenario
	 *
	 * @return array<array{call: string, result: mixed}>
	 */
	public function run(): array
	{
		$timeZone = date_default_timezone_get();
		date_default_timezone_set('UTC');
		try {
			$this->steps = [];
			$this->runSteps();
			return $this->steps;
		} finally {
			date_default_timezone_set($timeZone);
		}
	}

	private function runSteps(): void
	{
		$this->call('get_capability');
		$capabilities = [];
		foreach (['SORT', 'THREAD=REFERENCES', 'QUOTA', 'ACL', 'MOVE', 'NAMESPACE', 'LIST-EXTENDED', 'LIST-STATUS',
							 'SPECIAL-USE', 'UIDPLUS', 'CONDSTORE', 'QRESYNC'] as $capability) {
			$capabilities[$capability] = $this->call('has_capability', [$capability]);
		}
		$delimiter = $this->call('get_mailbox_delimiter');
		$this->call('get_namespaces');

		$folders = $this->call('get_folders', ['', false]);
		if (isset($folders[self::ROOT])) {
			throw new \RuntimeException('The folder "' . self::ROOT . '" already exists. Remove it if an earlier run left it behind.');
		}
		$this->call('get_subscribed_folders');
		$this->call('list_folders', [true, false]);
		$this->call('list_folders', [false, true]);
		if ($capabilities['QUOTA']) {
			$this->call('get_quota');
		}

		$root = self::ROOT;
		$child = $root . $delimiter . 'Ünïcødé € folder';
		$archive = $root . $delimiter . 'Archive';
		$this->call('create_folder', [$root]);
		$this->call('create_folder', [$child]);
		$this->call('create_folder', [$archive]);
		$this->call('get_folder_tree', [$root]);
		$this->call('check_mbroot', ['INBOX']);
		$this->call('check_mbroot', [$root . $delimiter]);

		// A command the server refuses, and the errors the client keeps
		$this->call('select_mailbox', [$root . $delimiter . 'Does not exist']);
		$this->call('last_error', [false]);
		$this->call('clear_errors');
		$this->call('last_error');

		$date = new \DateTimeImmutable('2026-01-02 03:04:05', new \DateTimeZone('UTC'));
		foreach (self::corpus() as $i => $file) {
			$data = preg_replace("/\r?\n/", "\r\n", file_get_contents($file));
			$flags = $i % 2 ? '\Seen' : '';
			$this->call('append_message', [$root, $data, $flags, $date->modify("+$i minutes")], "append_message($root, " . basename($file) . ", '$flags')");
		}

		$this->call('select_mailbox', [$root]);
		$this->call('get_status', [$root]);
		$this->call('get_uidnext', [$root]);
		$this->call('get_unseen', [$root, true]);
		foreach (['ARRIVAL', 'DATE', 'SUBJECT', 'FROM', 'SIZE'] as $sort) {
			$this->call('sort_mailbox', [$sort, false]);
		}
		$this->call('sort_mailbox', ['ARRIVAL', true]);
		$this->call('get_message_headers_set', [0, 50, 'ARRIVAL', true, 'ALL']);
		$this->call('get_message_headers_set', [0, 2, 'SUBJECT', false, 'ALL']);

		$uids = $this->call('search', ['ALL']) ?? [];
		foreach (['UNSEEN', 'SEEN', 'SUBJECT "attachment"', 'FROM "example.com"', 'BODY "Grüße"'] as $terms) {
			$this->call('search', [$terms]);
		}
		$this->call('get_message_headers', [$uids, true]);
		$this->call('get_flags');

		foreach ($uids as $uid) {
			$this->call('get_message_header', [$uid, true]);
			$structure = $this->call('get_message_structure', [$uid]);
			$this->call('has_alternative_body', [$structure], "has_alternative_body(structure of $uid)");
			$this->call('find_body_parts', [$structure, 'text', 'html'], "find_body_parts(structure of $uid, text, html)");
			$this->call('find_body_parts', [$structure, 'text', 'plain'], "find_body_parts(structure of $uid, text, plain)");
			$attachments = $this->call('find_message_attachments', [$structure], "find_message_attachments(structure of $uid)") ?? [];
			foreach ($attachments as $attachment) {
				$encoding = $attachment['encoding'] ?? '';
				$charset = $attachment['charset'] ?? false;
				$this->call('get_message_part_decoded', [$uid, $attachment['number'], $encoding, $charset, true]);
				$this->saveToFile($uid, $attachment['number'], $encoding);
			}
			$this->call('get_message_part', [$uid, 'HEADER', true]);
			$this->saveToFile($uid, -1, '');
		}

		// The client can ask for an attachment that is uuencoded in the body
		$uuencoded = array_search('08-uuencoded.eml', array_map('basename', self::corpus()));
		if (isset($uids[$uuencoded])) {
			$this->call('get_message_part_decoded', [$uids[$uuencoded], 1, 'uuencode', false, true]);
		}

		[$first, $second, $third] = array_pad(array_slice($uids, 0, 3), 3, 0);
		$this->call('set_message_flag', [[$first], '\Flagged']);
		$this->call('set_message_flag', [[$first, $second], '\Seen']);
		$this->call('set_message_flag', [[$second], '\Seen', true]);
		$this->call('get_flags');
		$this->call('copy', [[$first], $archive]);
		$this->call('move', [[$second], $child]);
		$this->call('delete', [[$third]]);
		$this->call('expunge');
		$this->call('search', ['ALL']);
		$this->call('get_status', [$child]);
		$this->call('get_status', [$archive]);
		$this->call('select_mailbox', [$child]);
		$this->call('search', ['ALL']);
		if ($capabilities['ACL']) {
			$this->call('get_acl', [$root]);
			$this->call('set_acl', [$root, 'go-imap-scenario@example.com', 'lr']);
			$this->call('get_acl', [$root]);
			$this->call('delete_acl', [$root, 'go-imap-scenario@example.com']);
			$this->call('get_acl', [$root]);
		}

		$renamed = $root . $delimiter . 'Archive renamed';
		$this->call('rename_folder', [$archive, $renamed]);
		$this->call('unsubscribe', [$renamed]);
		$this->call('subscribe', [$renamed]);

		// Most servers refuse to delete the selected folder
		$this->call('select_mailbox', ['INBOX']);
		$this->call('delete_folder', [$child]);
		$this->call('delete_folder', [$renamed]);
		$this->call('delete_folder', [$root]);
		$this->call('get_folders', ['', false]);
		$this->call('disconnect');
	}

	/**
	 * The messages that are appended to the test folder, in a fixed order
	 *
	 * @return string[]
	 */
	public static function corpus(): array
	{
		$files = glob(__DIR__ . '/corpus/*.eml');
		sort($files);
		return $files;
	}

	/**
	 * Call a method of the client and keep the call and its result
	 *
	 * An exception is kept as the result, so the scenario goes on and removes its folder.
	 */
	private function call(string $method, array $args = [], ?string $label = null): mixed
	{
		try {
			$result = $this->imap->$method(...$args);
			$this->steps[] = ['call' => $label ?? $this->label($method, $args), 'result' => self::normalize($result)];
			return $result;
		} catch (\Throwable $e) {
			$this->steps[] = ['call' => $label ?? $this->label($method, $args), 'exception' => get_class($e) . ': ' . $e->getMessage()];
			return null;
		}
	}

	/**
	 * Save a message or part to a file and keep the result and the hash of the file
	 */
	private function saveToFile($uid, $part, string $encoding): void
	{
		$file = tempnam(sys_get_temp_dir(), 'imapscenario');
		try {
			$saved = $this->imap->save_to_file($uid, $file, $part, $encoding);
			$data = file_get_contents($file);
			$this->steps[] = ['call' => "save_to_file($uid, $part, '$encoding')", 'result' => ['saved' => $saved, 'size' => strlen($data), 'sha1' => sha1($data)]];
		} catch (\Throwable $e) {
			$this->steps[] = ['call' => "save_to_file($uid, $part, '$encoding')", 'exception' => get_class($e) . ': ' . $e->getMessage()];
		} finally {
			unlink($file);
		}
	}

	private function label(string $method, array $args): string
	{
		return $method . '(' . implode(', ', array_map(fn($arg) => json_encode(self::normalize($arg), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $args)) . ')';
	}

	/**
	 * Turn a result into something JSON can store exactly: binary strings are base64 encoded, long strings are hashed
	 * and objects become arrays
	 */
	public static function normalize(mixed $value): mixed
	{
		if (is_array($value)) {
			return array_map([self::class, 'normalize'], $value);
		}
		if ($value instanceof \DateTimeInterface) {
			return $value->format(DATE_ATOM);
		}
		if (is_object($value)) {
			return ['class' => get_class($value)] + self::normalize(get_object_vars($value));
		}
		if (is_float($value) && !is_finite($value)) {
			return (string) $value;
		}
		if (!is_string($value)) {
			return $value;
		}
		if (strlen($value) > self::MAX_STRING_LENGTH) {
			return ['length' => strlen($value), 'sha1' => sha1($value)];
		}
		if (!mb_check_encoding($value, 'UTF-8')) {
			return ['base64' => base64_encode($value)];
		}
		return $value;
	}
}
