<?php


namespace GO\Site;


class SiteModule extends \GO\Base\Module{
	
	public function autoInstall() {
		return false;
	}

	public function getStatus(): string
	{
		return \go\core\Module::STATUS_DEPRECATED;
	}

	public function author() {
		return 'Wesley Smits';
	}
	
	public function depends() {
		return array('files');
	}

	public function authorEmail() {
		return 'wsmits@intermesh.nl';
	}
	
	/**
	 * Extract a treenode ID to an array
	 * 
	 * @param string $nodeId Examples "1_content_2" or "1_menu_4" or "1_content"
	 * @return mixed array/false
	 */
	public static function extractTreeNode($nodeId){
		$siteId = false;
		$type = false;
		$modelId = false;
		
		$parts = explode('_',$nodeId);
		
		if(is_array($parts)){
			
			if($parts[0] === 'root'){
				return array('siteId'=>false,'type'=>$parts[0],'modelId'=>false);
			} else {
			
				$siteId = $parts[0];
				$type = $parts[1];

				if(isset($parts[2]))
					$modelId = $parts[2];

				return array('siteId'=>$siteId,'type'=>$type,'modelId'=>$modelId);
			}
		}
		
		return false;
	}
	
	/**
	 * Only the submitted attributes a user may edit, so not the owner and the ACL or an internal property of the model
	 *
	 * @param \GO\Base\Db\ActiveRecord $model
	 * @param array $params The request
	 * @return array
	 */
	public static function editableAttributes(\GO\Base\Db\ActiveRecord $model, array $params): array
	{
		$editable = array_merge($model->getColumns(), ['customFields' => true, 'baseslug' => true]);
		unset($editable['id'], $editable['user_id'], $editable['acl_id'], $editable['files_folder_id'], $editable['ctime'], $editable['mtime']);

		return array_intersect_key($params, $editable);
	}

	public static function getModelNameFromTreeNodeType($nodeType){
		
		switch($nodeType){
			
			case 'content':
				return 'GO\Site\Model\Content';
				break;
			case 'site':
				return 'GO\Site\Model\Site';
				break;
			case 'menu':
				return 'GO\Site\Model\Menu';
				break;
			case 'menuitem':
				return 'GO\Site\Model\MenuItem';
				break;
		}
		
		return false;
		
		
	} 
	
	
}
