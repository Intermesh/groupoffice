<?php
namespace go\core\fs;

use go\core\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Code that loads a blob by an ID from the client must use {@see Blob::findReadable()}, which checks
 * {@see Blob::mayRead()}. {@see Blob::findById()} checks nothing.
 *
 * This test lists every file that still calls Blob::findById() or Blob::findByIds(), with the number of calls. A new
 * call fails the test: use findReadable(), or add the file to the list with the reason the ID can be trusted.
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
		'go/modules/community/files/service/FileNodeFilesService.php' => [1, 'Stored column of the file, after the read check of the file'],
		'go/modules/community/files/dav/File.php' => [1, 'Stored column of the node, after the read check of the node'],
		'go/modules/community/files/http/SharedPage.php' => [1, 'Stored column of the node that the share link gives'],
		'go/modules/community/tasks/model/Task.php' => [1, 'Stored column of the task'],
		'go/modules/community/tasks/convert/VCalendar.php' => [1, 'Stored column of the task'],
		'go/modules/community/calendar/model/CalendarEvent.php' => [1, 'Stored column of the event'],
		'go/modules/business/finance/controller/FinanceDocument.php' => [1, 'Stored attachments of the document'],
		'go/modules/community/mcp/Endpoint.php' => [1, 'Download token, created by CreateDownloadUrl'],
		'promodules/tickets/controller/SiteController.php' => [1, 'Avatar, readable by every user'],
		'go/modules/community/files/service/LegacyFilesService.php' => [1, 'Pre-hashed blob of a file, after the read check on the file'],
		'go/modules/community/files/model/FileTemplate.php' => [4, 'Its own blobId, which the entity checks when it is saved'],
		'go/modules/community/files/service/NewDocument.php' => [1, 'Stored column of the template, after the read check of the template'],
		'go/modules/business/documenttemplates/service/DocumentFiller.php' => [1, 'Stored photo of the contact, after the read check of the contact'],
		'go/modules/business/documenttemplates/service/TemplateSources.php' => [1, 'Stored column of the template, after the read check of the template'],
		'go/modules/business/support/Module.php' => [2, 'Stored attachments and images of the comment, checked when it was saved'],
		'go/modules/business/newsletters/model/Newsletter.php' => [2, 'Images in the body and stored attachments, checked on save and by controller\\Newsletter::test()'],
	];

	/**
	 * @return array<string, int> Path relative to "www" => number of calls
	 */
	private function findCalls(): array
	{
		return SourceScanner::count('Blob::findByIds?\(', ['go/core/fs/Blob.php']);
	}

	public function testNoNewUncheckedBlobLookups(): void
	{
		$more = SourceScanner::more($this->findCalls(), self::ALLOWED);
		$this->assertEmpty($more, "Load blob IDs from the client with Blob::findReadable(), not Blob::findById(). " .
			"If the ID can be trusted, add the file to " . self::class . "::ALLOWED with the reason:\n" . implode("\n", $more));
	}

	/**
	 * Fails when a call was removed, so the list shrinks with it
	 */
	public function testListIsUpToDate(): void
	{
		$fewer = SourceScanner::fewer($this->findCalls(), self::ALLOWED);
		$this->assertEmpty($fewer, "Lower the number in " . self::class . "::ALLOWED, or remove the entry:\n" . implode("\n", $fewer));
	}
}
