<?php

namespace go\modules\community\files;

use go\core\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Other modules use the files service ({@see service\FilesService}) instead of the models of the old files module
 * (GO\Files), so the new files module can replace the old one.
 *
 * This test lists the files outside the old module that still name a GO\Files class, with the number of lines. A new
 * use fails the test: use the files service. The list may only shrink: lower the number or remove the entry when a
 * file is ported.
 */
class LegacyFilesUsersTest extends TestCase
{
	/**
	 * Path relative to "www" => [number of lines, reason when it isn't ported]
	 */
	const ALLOWED = [
		// Not ported
		'go/core/orm/EntityType.php' => [1, 'The ACL of legacy Folder models, removed with the old module'],
		'go/core/customfield/Base.php' => [1, 'The File custom field of the old module, replaced in phase 2'],
		'go/core/install/updates.php' => [3, 'Updates that already ran: never changed. Two are the names of the old file handlers in the database, to take over the choices of users'],
		'modules/dav/fs/Directory.php' => [3, 'Rewritten in phase 5'],
		'modules/dav/fs/File.php' => [4, 'Rewritten in phase 5'],
		'modules/dav/fs/RootDirectory.php' => [1, 'Rewritten in phase 5'],
		'modules/dav/fs/SharedDirectory.php' => [3, 'Rewritten in phase 5'],
		'promodules/email2folder/model/Attachmentfolder.php' => [1, 'Dropped with the old e-mail module'],
		'promodules/emailencrypt/controller/EncryptController.php' => [1, 'Dropped with the old e-mail module'],

		// To port to the files service
		'go/base/db/ActiveRecord.php' => [4, 'getFilesFolder() for the modules that are not ported yet, and the ACL of legacy Folder models in checkAcl(), removed with the old module'],
		'go/base/view/JsonView.php' => [1, 'Uses the responses of the old folder controller, replaced in phase 2'],
		'go/modules/community/addressbook/filehandler/VCard.php' => [4, 'File handler of the old module, replaced in phase 2'],
		'go/modules/community/calendar/filehandlers/Ics.php' => [4, 'File handler of the old module, replaced in phase 2'],
		'go/modules/community/documentserver/filehandler/DocumentServer.php' => [4, 'File handler of the old module, replaced in phase 2'],
		'go/modules/community/documentserver/mcp/DocumentTool.php' => [1, 'Extends the MCP files tools of the old module, replaced in phase 2'],
		'go/modules/community/documentserver/mcp/DocumentToolProvider.php' => [2, 'Uses the MCP files tools of the old module, replaced in phase 2'],
		'go/modules/community/history/Module.php' => [2, 'History of the models of the old module, removed with it'],
		'go/modules/community/history/model/LogEntry.php' => [1, 'The ACL of legacy Folder models, removed with the old module'],
		'go/modules/community/pdfeditor/filehandler/PdfFileHandler.php' => [4, 'File handler of the old module, replaced in phase 2'],
		'go/modules/community/wopi/filehandler/Collabora.php' => [2, 'File handler of the old module, replaced in phase 2'],
		'go/modules/community/wopi/filehandler/Office365.php' => [2, 'File handler of the old module, replaced in phase 2'],
		'modules/site/controller/MultifileController.php' => [2, 'Grid of the old File model in the multi file field of the site module, replaced in phase 2'],
		'modules/site/model/MultifileFile.php' => [1, 'Relation to the old File model, replaced in phase 2'],
		'promodules/assistant/filehandler/Assistant.php' => [2, 'File handler of the old module, replaced in phase 2'],
		'promodules/eliteaddressbookfolder/model/Checker.php' => [1, 'Sets up the access lists of folders, which the files service does not do. Phase 2'],
		'promodules/eliteodsextractor/EliteodsextractorModule.php' => [2, 'Listens to saving files of the old module, replaced in phase 2'],
		'promodules/filesearch/FilesearchModule.php' => [2, 'Indexes the files of the old module, replaced in phase 2'],
		'promodules/filesearch/controller/DocbundleController.php' => [2, 'Indexes the files of the old module, replaced in phase 2'],
		'promodules/filesearch/controller/FilesearchController.php' => [5, 'Indexes the files of the old module, replaced in phase 2'],
		'promodules/filesearch/controller/MaildirController.php' => [1, 'Indexes the files of the old module, replaced in phase 2'],
		'promodules/filesearch/export/FullTextPDF.php' => [1, 'Indexes the files of the old module, replaced in phase 2'],
		'promodules/filesearch/model/DocBundle.php' => [1, 'Indexes the files of the old module, replaced in phase 2'],
		'promodules/filesearch/model/Filesearch.php' => [4, 'Indexes the files of the old module, replaced in phase 2'],
		'promodules/projects2/Projects2Module.php' => [2, 'Listens to creating folders of the old module, replaced in phase 2'],
		'promodules/projects2/controller/ProjectController.php' => [1, 'Migration from the old projects module'],
		'promodules/projects2/customfield/Project.php' => [1, 'Only the namespace, which identifies the stored field type'],
		'promodules/savemailas/filehandler/EmailViewer.php' => [4, 'File handler of the old module, replaced in phase 2'],
		'promodules/tickets/controller/TicketController.php' => [3, 'Uses the responses of the old folder controller, replaced in phase 2'],
		'promodules/workflow/WorkflowModule.php' => [7, 'Workflows run on the files of the old module, replaced in phase 2'],
		'promodules/workflow/action/Copy.php' => [2, 'Workflows run on the files of the old module, replaced in phase 2'],
		'promodules/workflow/action/EmailFile.php' => [2, 'Workflows run on the files of the old module, replaced in phase 2'],
		'promodules/workflow/action/HistoryPdf.php' => [2, 'Workflows run on the files of the old module, replaced in phase 2'],
		'promodules/workflow/action/HistoryPdfInCopy.php' => [2, 'Workflows run on the files of the old module, replaced in phase 2'],
		'promodules/workflow/controller/WorkflowController.php' => [1, 'Workflows run on the files of the old module, replaced in phase 2'],
	];

	/**
	 * @return array<string, int>
	 */
	private function findUses(): array
	{
		// "GO\Files\" and "GO\\Files\\" in a string, not GO\Filesearch
		return SourceScanner::count('GO(\\\\){1,2}Files\\\\', ['modules/files/', 'go/modules/community/files/']);
	}

	public function testNoNewUses(): void
	{
		$more = SourceScanner::more($this->findUses(), self::ALLOWED);
		$this->assertEmpty($more, "Use go\\modules\\community\\files\\service\\FilesService instead of GO\\Files:\n" . implode("\n", $more));
	}

	/**
	 * Fails when a use was removed, so the list shrinks with it
	 */
	public function testListIsUpToDate(): void
	{
		$fewer = SourceScanner::fewer($this->findUses(), self::ALLOWED);
		$this->assertEmpty($fewer, "Lower the number in " . self::class . "::ALLOWED, or remove the entry:\n" . implode("\n", $fewer));
	}
}
