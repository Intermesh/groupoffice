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
		'go/core/install/updates.php' => [1, 'Updates that already ran: never changed'],
		'modules/dav/fs/Directory.php' => [3, 'Rewritten in phase 5'],
		'modules/dav/fs/File.php' => [4, 'Rewritten in phase 5'],
		'modules/dav/fs/RootDirectory.php' => [1, 'Rewritten in phase 5'],
		'modules/dav/fs/SharedDirectory.php' => [3, 'Rewritten in phase 5'],
		'promodules/email2folder/model/Attachmentfolder.php' => [1, 'Dropped with the old e-mail module'],
		'promodules/emailencrypt/controller/EncryptController.php' => [1, 'Dropped with the old e-mail module'],

		// To port to the files service
		'go/base/db/ActiveRecord.php' => [4, 'getFilesFolder() for the modules that are not ported yet, and the ACL of legacy Folder models in checkAcl(), removed with the old module'],
		'go/base/view/JsonView.php' => [1],
		'go/modules/business/fileconverter/service/Onlyoffice.php' => [1],
		'go/modules/business/finance/controller/Debtor.php' => [1],
		'go/modules/business/finance/controller/DebtorProfile.php' => [1],
		'go/modules/business/finance/controller/FinanceBook.php' => [1],
		'go/modules/business/finance/controller/FinanceDocument.php' => [1],
		'go/modules/business/finance/controller/Payment.php' => [1],
		'go/modules/business/projects3/Module.php' => [1],
		'go/modules/business/projects3/dav/ProjectDirectory.php' => [1],
		'go/modules/community/addressbook/Module.php' => [1],
		'go/modules/community/addressbook/controller/Contact.php' => [1],
		'go/modules/community/addressbook/filehandler/VCard.php' => [4],
		'go/modules/community/addressbook/model/Contact.php' => [1],
		'go/modules/community/calendar/controller/CalendarEvent.php' => [1],
		'go/modules/community/calendar/filehandlers/Ics.php' => [4],
		'go/modules/community/documentserver/agent/AgentService.php' => [1],
		'go/modules/community/documentserver/agent/BuilderJob.php' => [1],
		'go/modules/community/documentserver/agent/Images.php' => [1],
		'go/modules/community/documentserver/controller/BuilderController.php' => [1],
		'go/modules/community/documentserver/controller/CallbackController.php' => [11],
		'go/modules/community/documentserver/controller/EditorController.php' => [1],
		'go/modules/community/documentserver/filehandler/DocumentServer.php' => [4],
		'go/modules/community/documentserver/guest/GuestPage.php' => [2],
		'go/modules/community/documentserver/mcp/DocumentTool.php' => [1],
		'go/modules/community/documentserver/mcp/DocumentToolProvider.php' => [3],
		'go/modules/community/documentserver/model/Document.php' => [2],
		'go/modules/community/documentserver/model/DocumentInvite.php' => [3],
		'go/modules/community/documentserver/model/EditSession.php' => [1],
		'go/modules/community/history/Module.php' => [2],
		'go/modules/community/history/model/LogEntry.php' => [1],
		'go/modules/community/pdfeditor/api/upload.php' => [1],
		'go/modules/community/pdfeditor/filehandler/PdfFileHandler.php' => [4],
		'go/modules/community/wopi/controller/Edit.php' => [1],
		'go/modules/community/wopi/controller/Wopi.php' => [1],
		'go/modules/community/wopi/filehandler/Collabora.php' => [2],
		'go/modules/community/wopi/filehandler/Office365.php' => [2],
		'modules/customcss/scripts.inc.php' => [1],
		'modules/email/controller/MessageController.php' => [2],
		'modules/email/model/SavedMessage.php' => [1],
		'modules/site/controller/MultifileController.php' => [4],
		'modules/site/model/MultifileFile.php' => [1],
		'promodules/assistant/controller/FileController.php' => [3],
		'promodules/assistant/filehandler/Assistant.php' => [2],
		'promodules/billing/BillingModule.php' => [2],
		'promodules/billing/scripts.inc.php' => [1],
		'promodules/documenttemplates/controller/DocumentController.php' => [1],
		'promodules/eliteaddressbookfolder/model/Checker.php' => [1],
		'promodules/eliteodsextractor/EliteodsextractorModule.php' => [2],
		'promodules/eliteodsextractor/controller/PrivateFileController.php' => [3],
		'promodules/filesearch/FilesearchModule.php' => [2],
		'promodules/filesearch/controller/DocbundleController.php' => [2],
		'promodules/filesearch/controller/FilesearchController.php' => [5],
		'promodules/filesearch/controller/MaildirController.php' => [1],
		'promodules/filesearch/export/FullTextPDF.php' => [1],
		'promodules/filesearch/model/DocBundle.php' => [1],
		'promodules/filesearch/model/Filesearch.php' => [4],
		'promodules/projects2/Projects2Module.php' => [3],
		'promodules/projects2/controller/ProjectController.php' => [1],
		'promodules/projects2/controller/ReportController.php' => [2],
		'promodules/projects2/customfield/Project.php' => [1],
		'promodules/projects2/model/Project.php' => [1],
		'promodules/projects2/report/AbstractReport.php' => [1],
		'promodules/projects2/scripts.inc.php' => [1],
		'promodules/savemailas/controller/LinkedEmailController.php' => [3],
		'promodules/savemailas/filehandler/EmailViewer.php' => [4],
		'promodules/scanbox/controller/ScanboxController.php' => [2],
		'promodules/sendletter/controller/LetterController.php' => [1],
		'promodules/sendletter/model/Receiver.php' => [1],
		'promodules/tickets/controller/SiteController.php' => [1],
		'promodules/tickets/controller/TicketController.php' => [3],
		'promodules/tickets/model/Message.php' => [1],
		'promodules/workflow/WorkflowModule.php' => [7],
		'promodules/workflow/action/Copy.php' => [2],
		'promodules/workflow/action/EmailFile.php' => [2],
		'promodules/workflow/action/HistoryPdf.php' => [2],
		'promodules/workflow/action/HistoryPdfInCopy.php' => [2],
		'promodules/workflow/controller/WorkflowController.php' => [1],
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
