<?php
/**
 * Record an IMAP session of {@see \go\base\mail\imap\ImapScenario} for {@see \go\base\mail\ImapReplayTest}
 *
 * Usage, in the container as www-data, on the instance whose database has the e-mail account:
 *
 *   php tests/go/base/mail/imap/record.php <name> <accountId>
 *
 * <name>      Name of the recording, e.g. "dovecot" or "gmail". Becomes the folder recordings/<name>.
 * <accountId> ID of an e-mail account of the legacy e-mail module. Use a test account: the scenario creates and
 *             removes the folder "GO IMAP scenario" in it. OAuth2 accounts (Google, Microsoft) work as in the app.
 *
 * With the environment variable IMAP_CLIENT=core it records {@see \GO\Base\Mail\CoreImap} instead of
 * {@see \GO\Base\Mail\Imap}, for accounts that log in with a password.
 *
 * The recording starts after the login, so it doesn't contain the password or token. The user name is replaced by a
 * placeholder of the same length, so the byte counts of literals stay right. Everything else the server says, like
 * folder names, quota and server versions, is kept: check the recording before you commit it.
 */

use GO\Base\Mail\CoreImap;
use go\base\mail\imap\ImapRecorder;
use go\base\mail\imap\ImapScenario;
use go\core\App;
use go\core\cli\State;
use go\core\model\User;

if (PHP_SAPI !== 'cli') {
	exit("Run this script on the command line\n");
}
if ($argc !== 3 || !preg_match('/^[a-z0-9_-]+$/', $argv[1]) || !ctype_digit($argv[2])) {
	fwrite(STDERR, "Usage: php " . $argv[0] . " <name> <accountId>\n<name> may contain a-z, 0-9, _ and -\n");
	exit(1);
}
[, $name, $accountId] = $argv;

$autoLoader = require(__DIR__ . '/../../../../../www/vendor/autoload.php');
$autoLoader->add('go\\', __DIR__ . '/../../../..');

App::get()->setAuthState(new State(User::ID_SUPER_ADMIN));

$account = \GO\Email\Model\Account::model()->findByPk((int) $accountId, false, true);
if (!$account) {
	fwrite(STDERR, "E-mail account $accountId not found\n");
	exit(1);
}

ImapScenario::reset();
$recorder = new ImapRecorder();
$client = getenv('IMAP_CLIENT') === 'core' ? 'core' : 'legacy';
if ($client === 'core') {
	$imap = new CoreImap();
	$imap->ignoreInvalidCertificates = $account->imap_allow_self_signed;
	$imap->connect($account->host, $account->port, $account->username, $account->decryptPassword(),
		$account->imap_encryption == 'ssl', $account->imap_encryption == 'tls');
	// record the socket of the connection
	$connection = (fn() => $this->connection)->call($imap);
	$handle = (fn() => $this->handle)->call($connection);
	(fn($handle) => $this->attach($handle))->call($connection, $recorder->attach($handle));
} else {
	$imap = $account->justConnect();
	$imap->handle = $recorder->attach($imap->handle);
}

$username = $imap->username;
$placeholder = placeholder($username);
$meta = [
	'client' => $client,
	'server' => $imap->server,
	'username' => $placeholder,
	'commandCount' => $imap->command_count,
	'recordedAt' => date(DATE_ATOM),
];

$results = redact((new ImapScenario($imap))->run(), $username, $placeholder);
$transcript = array_map(fn($entry) => [$entry[0], redact($entry[1], $username, $placeholder)], $recorder->getTranscript());

$folder = __DIR__ . '/recordings/' . $name;
if (!is_dir($folder) && !mkdir($folder, 0777, true)) {
	fwrite(STDERR, "Can't create $folder\n");
	exit(1);
}
$json = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
file_put_contents($folder . '/meta.json', json_encode($meta, $json) . "\n");
file_put_contents($folder . '/results.json', json_encode($results, $json) . "\n");
ImapRecorder::writeTranscript($folder . '/transcript.jsonl', $transcript);

$errors = array_filter($results, fn($step) => isset($step['exception']));
echo "Recorded " . count($results) . " calls and " . count($transcript) . " transcript entries in $folder\n";
foreach ($errors as $step) {
	echo "Exception in " . $step['call'] . ": " . $step['exception'] . "\n";
}
echo "Run ImapReplayTest to check the recording. A hashed result that contained the user name doesn't match after "
	. "the redaction: then change the scenario so it doesn't hash that value.\n";

/**
 * A placeholder of the same length as the user name, so the byte counts of IMAP literals don't change
 */
function placeholder(string $username): string
{
	$at = strrpos($username, '@');
	if ($at === false) {
		return substr(str_repeat('user', strlen($username)), 0, strlen($username));
	}
	$domainLength = strlen($username) - $at - 1;
	$domain = $domainLength >= 11 ? str_repeat('x', $domainLength - 11) . 'example.com' : substr('example.com', -$domainLength);
	return substr(str_repeat('user', $at), 0, $at) . '@' . $domain;
}

/**
 * Replace the user name in all strings and array keys, in any letter case
 */
function redact(mixed $value, string $username, string $placeholder): mixed
{
	if (is_array($value)) {
		$redacted = [];
		foreach ($value as $key => $item) {
			$redacted[redact($key, $username, $placeholder)] = redact($item, $username, $placeholder);
		}
		return $redacted;
	}
	return is_string($value) && $username !== '' ? str_ireplace($username, $placeholder, $value) : $value;
}
