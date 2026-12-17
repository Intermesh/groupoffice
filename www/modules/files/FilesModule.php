<?php
/*
 * Copyright Intermesh
 * 
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 * 
 * If you have questions write an e-mail to info@intermesh.nl
 *
 */

/**
 * This class is used to parse and write RFC822 compliant recipient lists
 * 
 * @package GO.modules.files
 * @version $Id: RFC822.class.inc 7536 2011-05-31 08:37:36Z mschering $
 * @author Merijn Schering <mschering@intermesh.nl>
 * @copyright Copyright Intermesh BV.
 */


namespace GO\Files;

use Faker\Generator;
use go\core\model\Acl;
use go\core\model\Group;
use go\core\model\User;
use go\core\util\ArrayObject;
use go\core\util\ClassFinder;
use GO\Files\Filehandler\FilehandlerInterface;
use GO\Base\Util\ReflectionClass;
use go\core\Module;
use go\core\model\Module as GoModule;
use GO\Files\Model\Folder;

class FilesModule extends \GO\Base\Module{


	public function getRights()
	{
		return ['mayManage' => 1, 'mayAccessMainPanel' => 2];
	}

	/**
	 * community/files offers the files service that other modules use instead of the models of this module
	 */
	public function depends()
	{
		return ['community/files'];
	}

	public function getCategory(): string
	{
		return go()->t("Files", $this->getPackage(), $this->getName());
	}
	
	public static function initListeners() {

		$c = new \GO\Core\Controller\BatchEditController();
		
		$c->addListener('store', "GO\Files\FilesModule", "afterBatchEditStore");

	}

	public function defineListeners() {
		// Files tools for AI assistants, only when the MCP server module is available. Only Module.php of a business
		// module is not encoded, so check its license before loading Server. Loading an encoded file without the
		// SourceGuardian loader ends the script.
		if (class_exists(\go\modules\business\mcp\Module::class) && \go\modules\business\mcp\Module::get()->isAvailable()) {
			\go\modules\business\mcp\Server::on(\go\modules\business\mcp\Server::EVENT_TOOL_PROVIDERS, static::class, 'onMcpToolProviders');
		}
	}

	/**
	 * Add the files tools to the MCP server
	 *
	 * @param \go\core\util\ArrayObject $providers
	 */
	public static function onMcpToolProviders(\go\core\util\ArrayObject $providers): void
	{
		$providers[] = new \GO\Files\Mcp\FilesToolProvider();
	}

	/**
	 * Default sort order when installing. If null it will be auto generated.
	 * @return int|null
	 */
	public static function getDefaultSortOrder() : ?int{
		return 30;
	}
	

	public function checkDatabase(&$response) {
		
		//create user home folders
		$stmt = \GO\Base\Model\User::model()->find(array('ignoreAcl'=>true));
		
		while($user = $stmt->fetch()){
			$folder = Model\Folder::model()->findHomeFolder($user);

			//In some cases the acl id of the home folder was copied from the user. We will correct that here.
			if(!$folder->acl){
				$folder->setNewAcl($user->id);				
			}
			
			$folder->user_id=$user->id;
			$folder->visible=1;
			$folder->readonly=1;			
			$folder->save();
			
			$folder->fsFolder->create();
			//$folder->syncFilesystem();		
			
		}

		$mod = \go\core\model\Module::findByName(null, "files", null);
		
		$folder = Model\Folder::model()->findByPath("log", true);

		if(!$folder->acl || $folder->acl_id == $mod->getShadowAclId()){
			$folder->setNewAcl();
			$folder->readonly=1;
			$folder->systemSave = true;
			$folder->save(true);
		}

		$folder = Model\Folder::model()->findByPath("tmp", true);
		if(!$folder->acl || $folder->acl_id == $mod->getShadowAclId()) {
			$folder->setNewAcl();
			$folder->readonly = 1;
			$folder->systemSave = true;
			$folder->save(true);
		}

		$folder = Model\Folder::model()->findByPath("trash", true);
		if(!$folder->acl) {
			$folder->setNewAcl();
			$folder->visible = 1;
			$folder->readonly = 1;
			$folder->systemSave = true;
			$folder->save(true);
			$folder->acl->addGroup(\GO::config()->group_root, \GO\Base\Model\Acl::MANAGE_PERMISSION);
		}

		go()->getDbConnection()->exec("update fs_folders set acl_id = 0 where acl_id not in (select id from core_acl);");

		go()->getDbConnection()->exec("update fs_folders set readonly=1, acl_id = ".$mod->getShadowAclId()." where acl_id=0 and parent_id=0;");
		go()->getDbConnection()->exec("delete s from core_search s inner join fs_folders f on f.id=s.entityId where entityTypeId=(select id from core_entity where name='Folder') and f.visible=0;");

		parent::checkDatabase($response);
	}


	public static function cleanup() {

		echo "Cleaning up home folders...\n";
		$users = Folder::model()->findByPath('users');

		foreach($users->folders as $folder) {

			$user = User::find(['id','username'])->where('username', '=', $folder->name)->single();
			if(!$user) {
				echo "Deleting: " . $folder->name . "\n";
				$folder->delete(true);
			}
		}
	}



	public static function deleteUser($user) {
		$folder = Model\Folder::model()->findByPath($user->homeDir);
		if($folder)
			$folder->delete(true);
	}

	public function autoInstall() {
		return true;
	}
	
	private static $fileHandlers;
	/**
	 * 
	 * @return Filehandler\FilehandlerInterface
	 */
	public static function getAllFileHandlers(){
		if(!isset(self::$fileHandlers)){
			
			self::$fileHandlers = \GO::cache()->get('files-file-handlers');
		
			
			if(!self::$fileHandlers){

				$modules = \GO::modules()->getAllModules();

				self::$fileHandlers=array();
				foreach($modules as $module){
					if($module->moduleManager instanceof \GO\Base\Module) {
						self::$fileHandlers = array_merge(self::$fileHandlers, array_map(function($c){return $c->name;}, $module->moduleManager->findClasses('filehandler')));
					}
				}

				//For new framework
				$cf = new ClassFinder();
				$handlers = new ArrayObject(array_merge(self::$fileHandlers, $cf->findByParent(FilehandlerInterface::class)));

				$handlers->sortValueOnTop('go\modules\community\wopi\filehandler\Collabora');
				$handlers->sortValueOnTop('go\modules\community\pdfeditor\filehandler\PdfFileHandler');

				self::$fileHandlers = $handlers->getArrayCopy();

				\GO::cache()->set('files-file-handlers', self::$fileHandlers);
			}
			
			// Check if the found filehandlers are in modules that are enabled for the current user.
			// If not, then delete them from the array
			foreach(self::$fileHandlers as $key=>$handler){
				// $handler->name holds the namespace path of the handler. Based on that we can determine if the module is enabled.
				$nsArr = explode('\\',$handler);

				if($nsArr[0] == "GO") {
					$moduleName = strtolower($nsArr[1]);
					
					if(!\GO::modules()->$moduleName){
						// Remove if the module is not enabled for this user
						unset(self::$fileHandlers[$key]);
					}
				} else {
					if(!GoModule::isAvailableFor($nsArr[2], $nsArr[3])) {
						unset(self::$fileHandlers[$key]);
					}
				}
			}
		}		
		return self::$fileHandlers;
	}
	
	public function install() {
		parent::install();

		\GO\Files\Cron\RecalculateDiskUsageJob::install("24 2 * * *");
		\GO\Files\Cron\CorrectQuotaUserJob::install("0 2 * * *");
		// Off until an administrator switches them on in the scheduled tasks
		\GO\Files\Cron\DeleteExpiredLinksJob::installDisabled("0 3 * * *");
		\GO\Files\Cron\NotifyFolderChangesJob::installDisabled("*/15 * * * *");
		\GO\Files\Cron\PrehashJob::install("*/15 * * * *");
		// Garbage collection finds the tables that reference blobs in a cached list. Clear it, or it misses fs_file_blob.
		go()->getCache()->delete('table-refs-core_blob');
		
		$template = new \GO\files\Model\Template();
		$template->name=\GO::t("Microsoft Word document", "files");
		$template->content = file_get_contents(\GO::modules()->files->path.'install/templates/empty.docx');
		$template->extension='docx';
		$template->save();	
		$template->acl->addGroup(\GO::config()->group_internal, \GO\Base\Model\Acl::READ_PERMISSION);
		
		
		$template = new \GO\files\Model\Template();
		$template->name=\GO::t("Open-Office Text document", "files");
		$template->content = file_get_contents(\GO::modules()->files->path.'install/templates/empty.odt');
		$template->extension='odt';
		$template->save();	
		$template->acl->addGroup(\GO::config()->group_internal, \GO\Base\Model\Acl::READ_PERMISSION);


		//create public shared folder
		$admin = \GO\Base\Model\User::model()->findByPk(1);

		$shared = Folder::model()->findHomeFolder($admin)->addFolder(go()->t("Public"));
		$acl = $shared->setNewAcl(1);
		$acl->addGroup(Group::ID_INTERNAL, \GO\Base\Model\Acl::DELETE_PERMISSION);
		$shared->save();


		// Set access to main screen default
		$stmt = go()->getDbConnection()->replace('core_permission',
			[
				'moduleId' => go()->getDbConnection()->selectSingleValue('id')->from('core_module')->where(['name' => 'files', 'package' => null]),
				'groupId' => \go\core\model\Group::ID_INTERNAL,
				'rights' => 2
			]);
		$stmt->execute();


		$folder = Model\Folder::model()->findByPath("trash", true);
		$folder->setNewAcl();
		$folder->visible = 1;
		$folder->readonly = 1;
		$folder->save(true);
		$folder->acl->addGroup(\GO::config()->group_root, \GO\Base\Model\Acl::MANAGE_PERMISSION);


		$folder = Model\Folder::model()->findByPath("log", true);
		$folder->setNewAcl();
		$folder->readonly=1;
		$folder->save(true);

		$folder = Model\Folder::model()->findByPath("tmp", true);
		$folder->setNewAcl();
		$folder->readonly=1;
		$folder->save(true);


	}
	
	
	public static function afterBatchEditStore($controller, &$response, &$tmpModel, &$params) {
	}

	/**
	 * Puts a letter template in the home folder of the demo user and spreadsheets in the folders of the demo
	 * projects
	 */
	public function demo(Generator $faker)
	{
		$demo = \GO\Base\Model\User::model()->findSingleByAttribute('username', 'demo');

		// The letter template with the letterhead of the demo company
		$demoHome = \GO\Files\Model\Folder::model()->findHomeFolder($demo);
		$name = \go\core\demo\Scenario::COMPANY . ' letter template.docx';
		if (!$demoHome->fsFolder->child($name)) {
			$file = new \GO\Base\Fs\File(\GO::modules()->files->path . 'demo/letter_template.docx');
			$copy = $file->copy($demoHome->fsFolder, $name);
			$zip = new \ZipArchive();
			if ($zip->open($copy->path()) === true) {
				$xml = $zip->getFromName('word/document.xml');
				$xml = str_replace(
					['Acme Rocket-Powered Products, Inc.', '1111 Main street', 'Fairfield, NJ'],
					[\go\core\demo\Scenario::COMPANY, \go\core\demo\Scenario::STREET, \go\core\demo\Scenario::CITY],
					$xml);
				$zip->addFromString('word/document.xml', $xml);
				$zip->close();
			}
			$demoHome->syncFilesystem();
		}

		foreach (\go\core\demo\Scenario::files() as $demoFile) {
			[$projectKey, $name, $rows] = $demoFile;
			$project = \go\core\demo\Scenario::project($projectKey);
			if (!$project) {
				continue;
			}
			$folder = \GO\Files\Model\Folder::model()->findForEntity($project);
			if ($folder->fsFolder->child($name)) {
				continue;
			}
			$path = $folder->fsFolder->path() . '/' . $name;

			if (str_ends_with($name, '.csv')) {
				$fp = fopen($path, 'w');
				foreach ($rows as $i => $row) {
					// Relative days in the sample export become dates
					if ($i > 0) {
						$row[3] = \go\core\demo\Scenario::day((int)$row[3])->format('Y-m-d');
						$row[4] = \go\core\demo\Scenario::day((int)$row[4])->format('Y-m-d');
					}
					fputcsv($fp, $row, ',', '"', '');
				}
				fclose($fp);
			} else if (str_ends_with($name, '.pdf')) {
				self::demoPdf($path, pathinfo($name, PATHINFO_FILENAME), $project->name, $demoFile[3] ?? '', $rows);
			} else {
				$spreadsheet = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
				$sheet = $spreadsheet->getActiveSheet();
				$sheet->fromArray($rows);
				$sheet->getStyle('1:1')->getFont()->setBold(true);
				foreach (range('A', chr(ord('A') + count($rows[0]) - 1)) as $col) {
					$sheet->getColumnDimension($col)->setAutoSize(true);
				}
				(new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($spreadsheet))->save($path);
			}
			$folder->addFile($name);
		}
	}

	/**
	 * Writes a PDF report with the logo of the demo company, an intro and a table
	 *
	 * @param string $path File to write
	 * @param string $title Title of the report
	 * @param string $subtitle Shown below the title, like the project
	 * @param string $intro Paragraph above the table
	 * @param array $rows Table rows, the first row is the header
	 */
	private static function demoPdf(string $path, string $title, string $subtitle, string $intro, array $rows): void
	{
		$pdf = new \go\core\util\PdfRenderer();
		$pdf->setPrintFooter(false);
		$pdf->SetMargins(20, 20, 20);
		$pdf->setTitle($title);
		$pdf->AddPage();
		$pdf->Image(go()->getEnvironment()->getInstallPath() . '/go/core/demo/lakeside-digital-logo.png', 20, 16, 0, 12);
		$pdf->SetY(40);

		$h = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES);
		// Column widths in proportion to their longest text
		$lengths = array_map(fn($col) => max(15, ...array_map(fn($r) => strlen((string) ($r[$col] ?? '')), $rows)), array_keys($rows[0]));
		$widths = array_map(fn($l) => round(100 * $l / array_sum($lengths), 1), $lengths);
		$table = '';
		foreach ($rows as $i => $row) {
			$style = $i == 0 ? ' style="background-color:#1F4E79;color:#FFFFFF;font-weight:bold;"' : ($i % 2 == 0 ? ' style="background-color:#EEF3F8;"' : '');
			$cells = '';
			foreach (array_values($row) as $col => $c) {
				$cells .= '<td width="' . $widths[$col] . '%">' . $h($c) . '</td>';
			}
			$table .= '<tr' . $style . '>' . $cells . '</tr>';
		}

		$pdf->writeHTML('<h1 style="color:#1F4E79;font-size:20pt;">' . $h($title) . '</h1>'
			. '<p style="color:#555555;font-size:12pt;">' . $h($subtitle) . '<br/>' . $h(\go\core\demo\Scenario::COMPANY) . ', '
			. \go\core\demo\Scenario::day(-10)->format('F j, Y') . '</p>');
		$pdf->Ln(6);
		$pdf->writeHTML('<p>' . $h($intro) . '</p>');
		$pdf->Ln(6);
		$pdf->writeHTML('<table cellpadding="5">' . $table . '</table>');
		$pdf->Output($path, 'F');
	}

	public function getDocumentationURL(): ?string
	{
		return "https://www.group-office.com/docs/latest/using/files.html";
	}
}
