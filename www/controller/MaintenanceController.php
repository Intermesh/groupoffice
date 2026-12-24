<?php
/**
 * WARNING: This controller does not check authentication!
 * 
 * Controller with some maintenance functions
 */

namespace GO\Core\Controller;

use Exception;
use GO;
use GO\Base\Controller\AbstractController;
use GO\Base\Db\PDO;
use GO\Base\Exception\AccessDenied;
use go\core\App;
use go\core\auth\TemporaryState;
use go\core\db\Table;
use go\core\db\Utils;
use go\core\exception\NotFound;
use go\core\orm\EntityType;
use go\core\orm\PrincipalTrait;
use go\core\orm\SearchableTrait;
use go\modules\community\history\Module;
use http\Exception\InvalidArgumentException;
use PDOException;
use ReflectionClass;
use go\core\util\ClassFinder;
use go\core\orm\Entity;
use ReflectionMethod;

class MaintenanceController extends AbstractController {
	
	protected function allowGuests() {
		return array('upgrade','checkdatabase','servermanagerreport','test','downloadfromshop', 'removeduplicates','buildsearchcache', "buildprincipals", "getnewacl");
	}
	
	/**
	 * The guest actions are for the command line. They skip the login check and with it the security token, so a link
	 * on another website could start a database check or rebuild for an administrator who is logged in. In the browser
	 * they need the token like every other action. A request without it gets a page that asks to confirm.
	 *
	 * @param string $action
	 * @return bool
	 */
	protected function _checkPermission($action) {
		if(!$this->isCli() && GO::user() && in_array($action, $this->allowGuests())) {
			try {
				$this->checkSecurityToken();
			} catch(\GO\Base\Exception\SecurityTokenMismatch $e) {
				$this->confirm();
			}
		}
		return parent::_checkPermission($action);
	}

	/**
	 * Ask to confirm an action that was opened without the security token, for example from a typed address
	 *
	 * @return never
	 */
	private function confirm(): void {
		$enc = function($v): string {
			return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		};

		$fields = '';
		foreach($_GET as $name => $value) {
			if(is_scalar($value) && $name !== 'security_token') {
				$fields .= '<input type="hidden" name="' . $enc($name) . '" value="' . $enc($value) . '">';
			}
		}
		$fields .= '<input type="hidden" name="security_token" value="' . $enc(GO::session()->securityToken()) . '">';

		header('Content-Type: text/html; charset=UTF-8');
		header('Cache-Control: no-store');
		header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
		echo '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>' . $enc(go()->getSettings()->title) . '</title></head><body>' .
			'<h1>' . $enc(go()->t("Confirm")) . '</h1>' .
			'<p>' . $enc(str_replace('{action}', GO::router()->getControllerRoute(), go()->t("Do you want to run '{action}'?"))) . '</p>' .
			'<form method="get" action="">' . $fields . '<button type="submit">' . $enc(go()->t("Yes")) . '</button></form>' .
			'</body></html>';
		exit();
	}

	/**
	 * Maintenance is for administrators and the CLI only
	 *
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	private function requireAdmin(): void {
		if(!$this->isCli() && (!GO::user() || !GO::user()->isAdmin())) {
			throw new \GO\Base\Exception\AccessDenied();
		}
	}
	
	protected function init() {
		GO::$disableModelCache=true; //for less memory usage
		GO::setMaxExecutionTime(0); //allow long runs
		GO::setMemoryLimit(256);
		ini_set('display_errors','on');		
	}
	
	public function actionTestCache($params){
		$this->requireAdmin();
		
		GO::cache()->set('test','test');
	}
	
	protected function actionCollectGarbage() {
		$this->requireAdmin();
		$cg = new \go\core\fs\GarbageCollector;
		$cg->execute();
	}

//	protected function ignoreAclPermissions() {
//		return array('*');
//	}
	
	protected function actionGetNewAcl($params){
		$this->requireAdmin();

    if(!empty($params['source_acl_id'])) {
      $sourceAcl = \GO\Base\Model\Acl::model()->findByPk($params['source_acl_id']);
      $params['user_id'] = $sourceAcl->ownedBy;
      $params['description'] = $sourceAcl->usedIn;
    }
		$acl = new \GO\Base\Model\Acl();
		$acl->ownedBy=isset($params['user_id']) ? $params['user_id'] : GO::user()->id;
		$acl->usedIn=$params['description'];
		$acl->save();

		if(!empty($sourceAcl)) {
		  $sourceAcl->copyPermissions($acl);
    }
		
		echo $acl->id;
	}
	
	protected function actionCopyAcl($params){
		$this->requireAdmin();
		$acl = \GO\Base\Model\Acl::model()->findByPk($params['id']);
		$copy = $acl->duplicate();
		$acl->copyPermissions($copy);
		
		echo $copy->id;
	}
	
	protected function actionRemoveDuplicates($params){
				
		if(!GO::user()->isAdmin())
			throw new \GO\Base\Exception\AccessDenied();
		
		GO::session()->runAsRoot();

		
		\GO\Base\Fs\File::setAllowDeletes(false);
		//VERY IMPORTANT:
		\GO\Files\Model\Folder::$deleteInDatabaseOnly=true;
		\GO\Files\Model\File::$deleteInDatabaseOnly=true;
		
		$this->lockAction();
		
		GO::session()->closeWriting(); //close writing otherwise concurrent requests are blocked.
		
		$checkModels = array(
//				"GO\Calendar\Model\Event"=>array('name', 'start_time', 'end_time', 'calendar_id', 'rrule'),
//				"GO\Tasks\Model\Task"=>array('name', 'start_time', 'due_time', 'tasklist_id', 'rrule', 'user_id'),
				"GO\Files\Model\Folder"=>array('name', 'parent_id'),
//				"GO\Calendar\Model\Participant"=>array('event_id', 'email'),
				//"GO\Billing\Model\Order"=>array('order_id','book_id','btime')
			);
		
		echo '<p style="color:red;"><font style="font-size:18px;" >Warning: This script only checks for duplicate items on the displayed columns!</font></p>';
		
		foreach($checkModels as $modelName=>$checkFields){
			
			if(empty($params['model']) || $modelName==$params['model']){

				echo '<h1>'.$modelName.'</h1>';

				$checkFieldsStr = 't.'.implode(', t.',$checkFields);
				$findParams = \GO\Base\Db\FindParams::newInstance()
								->ignoreAcl()
								->select('t.id, count(*) AS n, '.$checkFieldsStr)
								->group($checkFields)
								->having('n>1');

				$stmt1 = GO::getModel($modelName)->find($findParams);

				echo '<table border="1">';
				echo '<tr><td>ID</th><th>'.implode('</th><th>',$checkFields).'</th></tr>';

				$count = 0;

				while($dupModel = $stmt1->fetch()){
					
					$select = 't.id';
					
					if(GO::getModel($modelName)->hasFiles()){
						$select .= ', t.files_folder_id';
					}

					$findParams = \GO\Base\Db\FindParams::newInstance()
								->ignoreAcl()
								->select($select.', '.$checkFieldsStr)
								->order('id','ASC');

					$criteria=$findParams->getCriteria();

					foreach($checkFields as $field){
						$criteria->addCondition($field, $dupModel->getAttribute($field));
					}							

					$stmt = GO::getModel($modelName)->find($findParams);

					$first = true;

					while($model = $stmt->fetch()){
						echo '<tr><td>';
						if(!$first)
							echo '<span style="color:red">';
						echo $model->id;
						if(!$first)
							echo '</span>';
						echo '</th>';				

						foreach($checkFields as $field)
						{
							echo '<td>'.$model->getAttribute($field,'html').'</td>';
						}

						echo '</tr>';

						if(!$first){							
							if(!empty($params['delete'])){
								if(empty($params['ignore_links']) && $model->hasLinks() && $model->countLinks()){
									echo '<tr><td colspan="99">Skipped delete because model has links</td></tr>';
								}elseif(($filesFolder = $model->getFilesFolder(false)) && ($filesFolder->hasFileChildren() || $filesFolder->hasFolderChildren())){
									echo '<tr><td colspan="99">Skipped delete because model has folder or files</td></tr>';
								}else{									
									$model->delete(true);
								}
							}

							$count++;
						}

						$first=false;
					}
				}	
					

				echo '</table>';

				echo '<p>Found '.$count.' duplicates</p>';
				echo '<br /><br /><a href="'. GO::url('maintenance/removeDuplicates', array('delete'=>true, 'model'=>$modelName)).'">Click here to delete the newest duplicates marked in red for model '.$modelName.'.</a>';
				
			}
		}
		
		if(empty($params['model'])) {
			echo '<br /><br /><a href="'. GO::url('maintenance/removeDuplicates', array('delete'=>true)).'">Click here to delete the newest duplicates marked in red.</a>';

			echo '<br /><br /><a href="'. GO::url('maintenance/removeDuplicates', array('delete'=>true, 'ignore_links' => true)).'">Click here to delete the newest duplicates marked in red also when they have links.</a>';
		} else {
			echo '<br /><br /><a href="'. GO::url('maintenance/removeDuplicates').'">Show all models.</a>';
		}
	}

	protected function actionBuildPrincipals($params) {

		GO::session()->closeWriting();

		if(!$this->isCli() && !GO::user()->isAdmin() && GO::router()->getControllerAction()!='upgrade')
			throw new \GO\Base\Exception\AccessDenied();

		go()->setAuthState(new TemporaryState(1));
		\go\core\jmap\Entity::$trackChanges = false;
		Module::$enabled = false;
		if(!$this->lockAction()) {
			exit("Already running!");
		}
		//speed things up
		go()->getDbConnection()->exec("SET unique_checks=0; SET foreign_key_checks=0");


		if(!$this->isCli()){
			echo '<pre>';
		}
//		if(!empty($params['reset'])) {
//			echo "Resetting cache!\n";
//			go()->getDbConnection()->exec("TRUNCATE core_principal");
//		}

		echo "Checking principal cache\n\n";
		echo ".: Record cached, E: Error while occurred, S: Record skipped (probably normal)\n"
			.    "==============================================================================\n\n";

		$classFinder = new ClassFinder();
		$entities = $classFinder->findByTrait(PrincipalTrait::class);

		foreach ($entities as $cls) {
			$cls::rebuildPrincipalForEntity();
			echo "\nDone\n\n";
		}

		go()->getDbConnection()->exec("SET unique_checks=1; SET foreign_key_checks=1");

		echo "Resettings JMAP sync state\n";
		go()->rebuildCache();

		echo "\n\nAll done!\n\n";

		if(!$this->isCli()){
			echo '</pre>';
		}
	}

	/**
	 * Calls buildSearchIndex on each Module class.
	 *
	 * You can give a model classname to only build up the searchcache for that model type:
	 * EG: ?r=maintenance/buildSearchCache&modelName=GO\Savemailas\Model\LinkedEmail
	 *
	 * @param array $paramns
	 * @throws AccessDenied
	 * @throws Exception
	 */
	protected function actionBuildSearchCache(array $params) {
		
		if(!$this->isCli() && !GO::user()->isAdmin() && GO::router()->getControllerAction()!='upgrade') {
			throw new \GO\Base\Exception\AccessDenied();
		}

		// Admin or CLI only maintenance job on the data of all users. ACL checks stay off until the request ends.
		// nosemgrep: go-acl-bypass-not-restored
		GO::setIgnoreAclPermissions(true);
		GO::session()->runAsRoot();

		go()->setAuthState(new TemporaryState(1));

		\go\core\jmap\Entity::$trackChanges = false;
		Module::$enabled = false;

		if(!$this->lockAction()) {
			exit("Already running!");
		}

		if(!$this->isCli()){
			echo '<pre>';
		}

		//speed things up
		go()->getDbConnection()->exec("SET unique_checks=0; SET foreign_key_checks=0");
		
		if(!empty($params['reset'])) {
			echo "Resetting cache!\n";
			//change mtime's so they will be updated
			if(!empty($params['modelName'])){
				// Admin or CLI only.
				// nosemgrep: go-class-from-request
				$entityTypeId = $params['modelName']::entityType()->getId();
				// Admin or CLI only, and the ID is an integer from the database.
				// nosemgrep: go-sql-from-request
				go()->getDbConnection()->exec("update core_search set `rebuild` = true WHERE entityTypeId=" . $entityTypeId);
			} else {
				go()->getDbConnection()->exec("update core_search set `rebuild` = true");
			}
		}
		
		echo "Checking search cache\n\n";
		echo ".: Record cached, E: Error while occurred, S: Record skipped (probably normal)\n"
		.    "==============================================================================\n\n";
		
		GO::session()->closeWriting(); //close writing otherwise concurrent requests are blocked.

		
		$response = array();

		if(!empty($params['modelName'])){;
			$m = $params['modelName'];

			if(is_a($m, Entity::class, true)){
				$cls = new ReflectionClass($m);
				$mthd = $cls->getMethod('rebuildSearchForEntity');
				$mthd->invoke($cls->newInstance(), $m);
//				SearchableTrait::rebuildSearchForEntity($params['modelName']);
			}else {
				$models = array(new ReflectionClass($params['modelName']));

				foreach ($models as $model) {
					if ($model->isSubclassOf("GO\Base\Db\ActiveRecord") && !$model->isAbstract()) {
						GO::getModel($model->getName())->rebuildSearchCache();
					}
				}
			}
		} else {
			GO::modules()->callModuleMethod('buildSearchCache', array(&$response));
			go()->rebuildSearch();
		}

		go()->getDbConnection()->exec("SET unique_checks=1; SET foreign_key_checks=1");

		echo "Resettings JMAP sync state\n";
		go()->rebuildCache();

		echo "\n\nAll done!\n\n";
		
		if(!$this->isCli()){
			echo '</pre>';
		}
	}

	/**
	 * Calls checkDatabase on each Module class.
	 * @return array 
	 */
	protected function actionCheckDatabase($params) {
		

		if(!$this->isCli() && !GO::user()->isAdmin())
			throw new \GO\Base\Exception\AccessDenied();		 
		
		// Admin or CLI only maintenance job on the data of all users. ACL checks stay off until the request ends.
		// nosemgrep: go-acl-bypass-not-restored
		GO::setIgnoreAclPermissions(true);
		GO::session()->runAsRoot();	
		
		//$this->run("upgrade",$params);		
		
		$this->lockAction();

		\go\core\jmap\Entity::$trackChanges = false;
		Module::$enabled = false;

		\GO\Base\Db\ActiveRecord::$updateSearch = false;
		
		$response = array();
		
		$oldAllowDeletes = \GO\Base\Fs\File::setAllowDeletes(false);

		if(!$this->isCli()){
				echo '<pre>';
		}

		go()->getInstaller()->fixCollations();
		
				
		if(!empty($params['module'])){
			if($params['module']=='base' || $params['module']=='core'){
				$this->_checkCoreModels();
			}else {
				if (empty($params['package']) || $params['package'] == 'legacy') {

					$class = 'GO\\' . ucfirst($params['module']) . '\\' . ucfirst($params['module']) . 'Module';
					if (class_exists($class)) {
						// Admin or CLI only.
						// nosemgrep: go-class-from-request
						$module = $class::get();
						$module->checkDatabase($response);
					}
				} else {
					$class = 'go\\modules\\' . $params['package'] . '\\' . $params['module'] . '\\Module';
					// Admin or CLI only.
					// nosemgrep: go-class-from-request
					$module = $class::get();
					$module->checkDatabase($response);
				}
			}
		}else
		{
			$this->_checkCoreModels();
			GO::modules()->callModuleMethod('checkDatabase', array(&$response));
		}


//		$cf = new ClassFinder();
//		$entities = $cf->findByParent(Entity::class);
//
//		foreach($entities as $entity) {
//			echo "Checking ". $entity."\n";
//			$entity::check();
//		}


		echo "Resettings JMAP sync state\n";
		go()->rebuildCache();
		
		echo "All Done!\n";
		
		if(!$this->isCli()){
				echo '</pre>';
		}
        
		\GO\Base\Fs\File::setAllowDeletes($oldAllowDeletes);
		
		return $response;
	}
	
	private function _checkCoreModels(){
		
		$sql = "delete from core_acl where id = 0;";
		GO::getDbConnection()->query($sql);

		EntityType::checkDatabase();
		
		$classes= GO::findClasses('model');
		foreach($classes as $model){
			if($model->isSubclassOf('GO\Base\Db\ActiveRecord') && !$model->isAbstract()){

				$m = GO::getModel($model->getName());

				if($m->hasColumn('user_id')) {
					//correct missing user_id values
					$stmt = go()->getDbConnection()->updateIgnore(
						$m->tableName(),
						['user_id' => 1],
						(new \go\core\orm\Query())
							->where("user_id not in (select id from core_user)"));
					$stmt->execute();
					if($stmt->rowCount()) {
						echo "Changed " . $stmt->rowCount() . " missing user id's into the admin user\n";
					}
				}

				if($m->hasColumn('acl_id')) {
					//correct missing user_id values
					$stmt = go()->getDbConnection()->update(
						$m->tableName(),
						['acl_id' => 0],
						(new \go\core\orm\Query())
							->where("acl_id not in (select id from core_acl)"));

					$stmt->execute();

					if($stmt->rowCount()) {
						echo "Set " . $stmt->rowCount() . " missing ACL id's to zero\n";
					}
				}
		
				echo "Processing ".$model->getName()."\n";
				flush();

				$m = GO::getModel($model->getName());

				if($m->checkDatabaseSupported()){		
//					$stmt = $m->find(array(
//							'ignoreAcl'=>true
//					));
//
//					$stmt->callOnEach('checkDatabase');


					//to avoid memory errors
					$start = 0;

					//per thousands to keep memory low
					$stmt = $m->find(array(
						'ignoreAcl'=>true,
						'start' => $start,
						'limit' => 1000
					));

					while($stmt->rowCount()) {
						$stmt->callOnEach('checkDatabase', true);

						$stmt = $m->find(array(
							'ignoreAcl'=>true,
							'start' => $start+=1000,
							'limit' => 1000
						));
					}

					unset($stmt);
					
				}
			}
		}
	}

	protected function actionCheckDefaultModels(){
		
		if(!$this->isCli() && !GO::user()->isAdmin())
			throw new \GO\Base\Exception\AccessDenied();
		
		GO::session()->closeWriting();
		
		// Admin or CLI only maintenance job on the data of all users. ACL checks stay off until the request ends.
		// nosemgrep: go-acl-bypass-not-restored
		GO::setIgnoreAclPermissions(true);
		
		if(!$this->isCli())			
			echo '<pre>';
		
		$stmt = \GO\Base\Model\User::model()->find();
		
		foreach($stmt as $user){
			echo "Checking ".$user->username."\n";
			$user->checkDefaultModels();
		}
		
		echo "Done\n\n";
	}
	
	protected function actionResetState($params){
		// Users may reset their own state. Only admins may reset it for others.
		if(intval($params['user_id']) !== intval(GO::user()->id)) {
			$this->requireAdmin();
		}
		
		GO::getDbConnection()->query("DELETE FROM go_state WHERE name!='summary-active-portlets' AND user_id=".intval($params['user_id']));

		return array('success'=>true);
	}


	protected function actionRemoveEmptyStuff($params){

		if(!$this->isCli() && !GO::user()->isAdmin())
			throw new \GO\Base\Exception\AccessDenied();

		GO::session()->closeWriting();

		// Admin or CLI only maintenance job on the data of all users. ACL checks stay off until the request ends.
		// nosemgrep: go-acl-bypass-not-restored
		GO::setIgnoreAclPermissions(true);

		if(!$this->isCli())
			echo '<pre>';



		if(GO::modules()->isInstalled("calendar")){
			echo "\n\nProcessing calendar\n";
			flush();

			$stmt = \GO\Calendar\Model\Calendar::model()->find();
			while($calendar = $stmt->fetch()){
				$eventStmt = $calendar->events();

				if(!$eventStmt->rowCount()){
					echo "Removing ".$calendar->name."\n";
					$calendar->delete();
					flush();
				}
			}
		}


	}


	protected function actionConvertToInnoDB(){
		$this->requireAdmin();
		GO::getDbConnection()->query("SET sql_mode = '';");
		
		$stmt = GO::getDbConnection()->query("SHOW TABLES");
		$stmt->setFetchMode(PDO::FETCH_NUM);
		
		echo '<pre>';
		
		foreach($stmt as $record){
			
			if($record[0]!='fs_filesearch' && $record[0] != 'cms_files'){//filesearch requires fulltext index
				$sql = "ALTER TABLE `".$record[0]."` ENGINE=InnoDB;";
				echo $sql."\n";
				
				GO::getDbConnection()->query($sql);
			}


		}
	}
	
		
		
	protected function actionCheckVersion(){
		$this->requireAdmin();
		$rssUrl = "https://sourceforge.net/api/file/index/project-id/76359/mtime/desc/limit/20/rss";
		
		$httpClient = new  \GO\Base\Util\HttpClient();
		
		$response = $httpClient->request($rssUrl);
		
	
		$sXml = simplexml_load_string($response);	
		
		$firstItem = $sXml->channel->item[0];		
		
		$link = (string) $firstItem->link;
		
		preg_match('/-([0-9]\.[0-9]{1,2}\.[0-9]{1,2})\./', $link, $matches);
		
		$version = $matches[1];
			
		$ret = version_compare(GO::config()->version, $version);
		
		if($ret!== -1){
			echo "A new version ($version) is available at $link";
		}else
		{
			echo "Your running the latest version";
		}
		
	}
}
