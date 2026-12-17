<?php
namespace go\core\fs;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Code that loads a blob by an ID from the client must use {@see Blob::findReadable()}, which checks
 * {@see Blob::mayRead()}. {@see Blob::findById()} checks nothing.
 *
 * This test lists every file that still calls Blob::findById() or Blob::findByIds(), with the number of calls. A new
 * call fails the test: use findReadable(), or add the file to the list with the reason the ID can be trusted. The
 * entries marked "TODO" take an ID from the client and still have to be ported: remove them when they are. The list
 * should only shrink.
 */
class BlobFindByIdTest extends TestCase
{
	/**
	 * Path relative to "www" => [number of calls, reason]
	 */
	const ALLOWED = [
		// Trusted: the ID comes from the database or the user may read every blob
		'api/page.php' => [1, 'The logo'],
		'go/core/App.php' => [1, 'The logo'],
		'go/core/model/Settings.php' => [1, 'The logo'],
		'go/core/controller/System.php' => [1, 'Administrators only'],
		'go/core/cli/controller/System.php' => [1, 'CLI. The ID was checked by EntityController::import()'],
		'go/core/orm/Property.php' => [1, 'The check of new blob references itself'],
		'go/core/customfield/Attachments.php' => [1, 'The check of new blob references itself'],
		'go/core/model/EmailTemplate.php' => [3, 'Stored attachments. New ones are checked when the template is saved'],
		'go/core/model/PdfTemplate.php' => [2, 'Stored columns of the template'],
		'go/modules/community/addressbook/convert/VCard.php' => [2, 'Stored columns of the contact'],
		'go/modules/community/carddav/Backend.php' => [1, 'Stored column of the contact'],
		'go/modules/community/tasks/model/Task.php' => [1, 'Stored column of the task'],
		'go/modules/community/tasks/convert/VCalendar.php' => [1, 'Stored column of the task'],
		'go/modules/community/calendar/model/CalendarEvent.php' => [1, 'Stored column of the event'],
		'go/modules/business/finance/controller/FinanceDocument.php' => [1, 'Stored attachments of the document'],
		'go/modules/business/mcp/Endpoint.php' => [1, 'Download token, created by CreateDownloadUrl'],
		'promodules/documenttemplates/controller/DocumentController.php' => [1, 'Stored photo of the contact'],
		'promodules/tickets/controller/SiteController.php' => [1, 'Avatar, readable by every user'],

		// TODO: an ID from the client. Port to Blob::findReadable() and remove the entry.
		'go/core/TemplateParser.php' => [1, 'TODO: blobPath filter in a template'],
		'go/base/mail/Message.php' => [2, 'TODO: blobs in the body and attachments of a mail to send'],
		'go/modules/community/calendar/model/ICalendarHelper.php' => [1, 'TODO: import of an ICS blob'],
		'go/modules/business/forms/controller/Form.php' => [1, 'TODO: attachments of a form submission'],
		'go/modules/business/support/Module.php' => [2, 'TODO'],
		'go/modules/business/newsletters/model/Newsletter.php' => [2, 'TODO'],
		'go/modules/business/mcp/tool/GetBlob.php' => [1, 'TODO'],
		'go/modules/business/mcp/tool/CreateDownloadUrl.php' => [1, 'TODO'],
		'modules/files/mcp/Upload.php' => [1, 'TODO'],
		'modules/files/controller/FolderController.php' => [1, 'TODO'],
		'modules/email/mcp/Draft.php' => [1, 'TODO'],
		'modules/smime/controller/PublicCertificateController.php' => [1, 'TODO'],
	];

	/**
	 * Not scanned: other people's code, and Z-Push, which isn't analysed
	 */
	const SKIP = ['/vendor/', '/node_modules/', '/z-push/', '/activesync/'];

	public function testNoNewUncheckedBlobLookups(): void
	{
		$found = $this->findCalls();

		$new = [];
		foreach ($found as $path => $count) {
			$allowed = self::ALLOWED[$path][0] ?? 0;
			if ($count > $allowed) {
				$new[] = "$path: $count calls, $allowed allowed";
			}
		}

		$this->assertEmpty($new, "Load blob IDs from the client with Blob::findReadable(), not Blob::findById(). " .
			"If the ID can be trusted, add the file to " . self::class . "::ALLOWED with the reason:\n" . implode("\n", $new));
	}

	/**
	 * Fails when a call was removed, so the list shrinks with it
	 */
	public function testListIsUpToDate(): void
	{
		$found = $this->findCalls();

		$stale = [];
		foreach (self::ALLOWED as $path => [$allowed]) {
			$count = $found[$path] ?? 0;
			if ($count < $allowed && is_dir($this->www() . '/' . dirname($path))) {
				$stale[] = "$path: $count calls, $allowed allowed";
			}
		}

		$this->assertEmpty($stale, "Lower the number in " . self::class . "::ALLOWED, or remove the entry:\n" . implode("\n", $stale));
	}

	private function www(): string
	{
		return dirname(__DIR__, 4) . '/www';
	}

	/**
	 * @return array<string, int> Path relative to "www" => number of calls
	 */
	private function findCalls(): array
	{
		$www = $this->www();
		$found = [];
		// "modules" holds symbolic links to "promodules", which aren't followed: promodules is scanned itself
		foreach (['api', 'go', 'modules', 'promodules'] as $dir) {
			if (!is_dir($www . '/' . $dir)) {
				continue;
			}
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($www . '/' . $dir, RecursiveDirectoryIterator::SKIP_DOTS));
			foreach ($files as $file) {
				/** @var \SplFileInfo $file */
				$path = substr($file->getPathname(), strlen($www) + 1);
				if ($file->getExtension() !== 'php' || $path === 'go/core/fs/Blob.php' || $this->skip('/' . $path)) {
					continue;
				}
				// Lines of code only, not comments
				$count = preg_match_all('#^(?!\s*(//|\*|/\*)).*Blob::findByIds?\(#m', file_get_contents($file->getPathname()));
				if ($count) {
					$found[$path] = $count;
				}
			}
		}

		return $found;
	}

	private function skip(string $path): bool
	{
		foreach (self::SKIP as $skip) {
			if (str_contains($path, $skip)) {
				return true;
			}
		}
		return false;
	}
}
