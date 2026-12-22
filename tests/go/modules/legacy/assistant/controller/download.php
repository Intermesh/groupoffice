<?php
/**
 * Downloads a file with the address of the old files module, for FileControllerTest. It runs in its own process, because
 * sending a file ends the output buffers of PHPUnit. The content goes to stdout, and the status to stderr.
 *
 * Arguments: the ID of the user, or an empty string for a request without login, and the path of the file. The
 * environment variable GO_TEST_CONFIG has the configuration of the test as JSON.
 */

use go\core\App;
use go\core\auth\TemporaryState;
use go\modules\community\files\http\NodeContent;

require __DIR__ . '/../../../../../../www/vendor/autoload.php';

[, $userId, $path] = $argv;

App::get();
$config = json_decode(getenv('GO_TEST_CONFIG'), true);
go()->setConfig(array_merge(go()->getConfig(), $config));
GO::config()->file_storage_path = rtrim($config['file_storage_path'], '/') . '/';
GO::config()->tmpdir = rtrim($config['tmpdir'], '/') . '/';

go()->setAuthState($userId === '' ? new TemporaryState() : new TemporaryState((int) $userId));
if ($userId !== '') {
	GO::session()->setCurrentUser((int) $userId);
}

(new GO\Base\Router())->runController(['r' => 'files/file/download', 'path' => $path]);

fwrite(STDERR, 'status:' . NodeContent::$lastStatus);
