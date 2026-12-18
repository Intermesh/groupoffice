<?php

namespace go\modules\community\files;

use go\core\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Other modules use the files facade of groupoffice-core (`files` in TypeScript, `window.groupofficeCore.files` in
 * ExtJS) instead of the components of the old files module (GO.files), so the new files module can replace the old one.
 *
 * This test lists the JavaScript and TypeScript files outside the old module that still use GO.files, with the number
 * of lines. A new use fails the test: use the files facade. The list may only shrink: lower the number or remove the
 * entry when a file is ported.
 */
class LegacyFilesJsUsersTest extends TestCase
{
	private const COMPONENT = 'ExtJS component of the old module, replaced by a GOUI component in phase 2';

	/**
	 * Path relative to "www" => [number of lines, reason]
	 */
	const ALLOWED = [
		'go/modules/community/documentserver/views/extjs3/ext/FileBrowser.js' => [47, 'Extends the file browser of the old module, replaced in phase 2'],
		'go/modules/community/documentserver/views/extjs3/ext/FilesContextMenu.js' => [4, 'Extends the file browser of the old module, replaced in phase 2'],
		'modules/email/AttachmentContextMenu.js' => [1, 'Dropped with the old e-mail module'],
		'modules/email/EmailClient.js' => [3, 'Dropped with the old e-mail module'],
		'modules/site/views/Extjs3/ContentPanel.js' => [1, self::COMPONENT],
		'promodules/billing/ProductDialog.js' => [1, self::COMPONENT],
		'promodules/email2folder/views/Extjs3/FolderDialog.js' => [1, 'Dropped with the old e-mail module'],
		'promodules/filesearch/Button.js' => [4, 'Searches the files of the old module, replaced in phase 2'],
		'promodules/filesearch/MainPanel.js' => [2, 'Searches the files of the old module, replaced in phase 2'],
		'promodules/filesearch/ResultsGrid.js' => [4, 'Searches the files of the old module, replaced in phase 2'],
		'promodules/filesedittab/views/Extjs3/FileBrowserOverrides.js' => [2, 'Extends the file browser of the old module, replaced in phase 2'],
		'promodules/projects2/ReportDialog.js' => [1, self::COMPONENT],
		'promodules/projects2/views/Extjs3/TemplateDialog.js' => [1, self::COMPONENT],
		'promodules/workflow/views/Extjs3/Overrides.js' => [3, 'Workflows run on the files of the old module, replaced in phase 2'],
		'promodules/workflow/views/Extjs3/StepDialog.js' => [1, self::COMPONENT],
	];

	private function findUses(): array
	{
		// The old module itself, the new one, and the facade and its test: it opens the dialogs of the old module for now
		$skip = ['modules/files/', 'go/modules/community/files/', 'views/goui/goui/', 'views/goui/groupoffice-core/script/files/', 'views/goui/groupoffice-core/tests/files/'];
		return SourceScanner::count('GO\.(files\.|selectFileBrowser)', $skip, ['js', 'ts'], ['go', 'modules', 'promodules', 'views']);
	}

	public function testNoNewUses(): void
	{
		$more = SourceScanner::more($this->findUses(), self::ALLOWED);
		$this->assertEmpty($more, "Use the files facade of groupoffice-core instead of GO.files:\n" . implode("\n", $more));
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
