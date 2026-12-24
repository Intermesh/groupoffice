<?php


namespace GO\Site\Controller;


class MultifileController extends \GO\Base\Controller\AbstractJsonController {
	
	public function actionStore($params){
		
		if(!isset($params['model_id']))
			Throw new \GO\Base\Exception\NotFound('NO MODEL ID GIVEN');
		
		if(!isset($params['field_id']))
			Throw new \GO\Base\Exception\NotFound('NO FIELD ID GIVEN');

		// Adding and deleting files is checked by the model
		$field = new \GO\Site\Model\MultifileFile();
		$field->model_id = $params['model_id'];
		$field->field_id = $params['field_id'];
		$field->requireSitePermission(\GO\Base\Model\Acl::READ_PERMISSION);
		
		// When a file is added to the multifileview
		if(isset($params['addFileStorageFilesById'])){
			$files = json_decode($params['addFileStorageFilesById'],true);
			foreach($files as $fileId){
				$this->checkFile($fileId);
				\GO\Site\Model\MultifileFile::addFromFileSelector($fileId, $params['model_id'], $params['field_id']);
			}
		}
		
		if(isset($params['delete_keys'])){
			$deleteSuccess = true;
			
			$keys = json_decode($params['delete_keys']);
			unset($params['delete_keys']);
			
			foreach ($keys as $fileId){
				\GO\Site\Model\MultifileFile::deleteFromFileSelector($fileId, $params['model_id'], $params['field_id']);
			}
		}
		
		$results = $this->readableFiles($params['model_id'], $params['field_id']);
		$response = ['success' => true, 'results' => $results, 'total' => count($results)];
		if(isset($deleteSuccess) && $deleteSuccess){
			$response['deleteSuccess']=true;
		}

		echo json_encode($response);
	}

	/**
	 * The files of a multi file field that the user may read, in their order
	 *
	 * @return array[]
	 */
	private function readableFiles($modelId, $fieldId): array
	{
		$results = [];
		$findParams = \GO\Base\Db\FindParams::newInstance()->order('order');
		$stmt = \GO\Site\Model\MultifileFile::model()->findByAttributes(['model_id' => $modelId, 'field_id' => $fieldId], $findParams);
		$files = \go\modules\community\files\service\FilesService::get();
		foreach ($stmt as $multifileFile) {
			try {
				$file = $files->getFile((int) $multifileFile->file_id);
			} catch (\go\core\exception\NotFound|\go\core\exception\Forbidden) {
				continue;
			}
			$results[] = [
				'id' => $file->id,
				'folder_id' => $file->folderId,
				'name' => $file->name,
				'extension' => $file->extension(),
				'size' => $file->size,
				'mtime' => $file->modifiedAt->getTimestamp(),
				'locked_user_id' => $file->lock?->userId ?? 0,
				'order' => (int) $multifileFile->order,
				'model_id' => (int) $multifileFile->model_id,
				'field_id' => (int) $multifileFile->field_id
			];
		}
		return $results;
	}

	/**
	 * Only files the user may read can be added
	 *
	 * @throws \GO\Base\Exception\AccessDenied
	 */
	private function checkFile($fileId): void
	{
		try {
			\go\modules\community\files\service\FilesService::get()->getFile((int) $fileId);
		} catch (\go\core\exception\NotFound|\go\core\exception\Forbidden) {
			throw new \GO\Base\Exception\AccessDenied();
		}
	}

	public function getThumbURL($urlParams=array("lw"=>100, "ph"=>100, "zc"=>1)) {
		
		$urlParams['filemtime']=$this->mtime;
		$urlParams['src']=$this->path;
		return \GO::url('core/thumb', $urlParams);
	}
	
	
	public function actionAdd($params){
		
		$this->checkFile($params['file_id'] ?? 0);

		$model = new \GO\Site\Model\MultifileFile();
		$model->setAttributes(\GO\Site\SiteModule::editableAttributes($model, $params));
		$model->save();
		
		echo $this->renderSubmit($model);
	}

	/**
	 * Save the sort of the multifiles
	 * 
	 * @param array $params
	 * @throws \GO\Base\Exception
	 */
	public function actionSaveSort($params){

		if(!isset($params['sort']))
			Throw new \GO\Base\Exception('Failed to save the sort.');
		
		$sortOrder = json_decode($params['sort']);
		
		foreach($sortOrder as $order){
			$file = \GO\Site\Model\MultifileFile::model()->findByPk(array(
				'model_id' => $order->model_id,
				'field_id' => $order->field_id,
				'file_id' => $order->file_id
			));
			
			if(!$file)
				continue;
			
			$file->order = $order->sort_index;
			$file->save();
		}
		
		echo $this->renderJson(array('success'=>true));
	}
}
