<?php
/** @var string $GO_SCRIPTS_JS */
if(\go\modules\community\files\service\FilesService::isAvailable()){
	
	$folder = \go\modules\community\files\service\FilesService::system()->ensureFolder('public/customcss');

	$GO_SCRIPTS_JS .= 'GO.customcss.filesFolderId='.$folder->id.';';
}
