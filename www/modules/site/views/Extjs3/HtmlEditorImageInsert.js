/** 
 * Copyright Intermesh
 * 
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 * 
 * If you have questions write an e-mail to info@intermesh.nl
 * 
 * @version $Id: HtmlEditorImageInsert.js 10290 2012-05-02 08:08:30Z mschering $
 * @copyright Copyright Intermesh
 * @author Merijn Schering <mschering@intermesh.nl>
 */

GO.site.HtmlEditorImageInsert = function(config) {
    
	config = config || {};
    
	Ext.apply(this, config);
    
	this.init = function(htmlEditor) {
		this.editor = htmlEditor;
		this.editor.on('render', this.onRender, this);
	};
	this.imageEditorDialog = false,
	this.filesFilter='jpg,png,gif,jpeg,bmp';
	this.addEvents({
		'insert' : true
	});
};

Ext.extend(GO.site.HtmlEditorImageInsert, Ext.util.Observable, {
	toolbarPosition : 18,
	toolbarSeparatorBefore : false,
	toolbarSeparatorAfter : false,
	
	root_folder_id : 0,
	model_name: "GO\\Site\\Model\\Site",
	folder_id : 0,
	
	isTempFile : true,
	
	onRender :  function() {

		var element={};

		element.itemId='htmlEditorImage';
		element.cls='x-btn-icon go-edit-insertimage';
		element.enableToggle=false;
		element.scope=this;
		element.clickEvent='mousedown';
		element.tabIndex=-1;
		element.tooltip={
			title:t("Image"),
			text:t("Insert image in the text")
		};
		element.overflowText=t("Insert image in the text");

		if(go.Modules.isAvailable("legacy", "files")){
			element.handler = function(){
				this.showFileBrowser();
			};
		}
		
		if(this.toolbarSeparatorBefore)
			this.editor.tb.insert(this.toolbarPosition,'-');
		
		this.editor.tb.insert(this.toolbarPosition,element);
		
		if(this.toolbarSeparatorAfter)
			this.editor.tb.insert((this.toolbarPosition+1),'-');
	},
	
	showFileBrowser : function (){
		GO.request({
			url:'files/folder/checkModelFolder',
			params:{								
				mustExist:true,
				model:this.model_name,
				id:this.id
			},
			success:function(response, options, result){														
				window.groupofficeCore.files.pickFiles({rootFolderId: result.files_folder_id, extensions: this.filesFilter}).then((files) => {
					if (files.length) {
						this.selectImage(files[0]);
					}
				});
			},
			scope:this
		});
	},

	selectImage : function(file){
		
		this.selectedRecord = file;
		this.selectedPath = file.path;
	
		this.showImageEditor(file.id,this.selectedPath);
	},
	setSiteId : function(site_id){
		this.id = site_id;
	},
	showImageEditor : function(id,path){
		
		var selectedUrl = GO.url("files/file/download",{id:id});
		
		if(!this.imageEditorDialog){
			this.imageEditorDialog = new GO.site.HtmlEditorImageDialog();
			
			this.imageEditorDialog.on('hide', function(){
			//var html = '<site:img id="'+r.data.id+'" path="'+this.selectedPath+'" lightbox="1"><img src="'+this.selectedUrl+'" /></site:img>';
			var html = this.imageEditorDialog.getTag();
			
			if(html){
				this.editor.focus();
				this.editor.insertAtCursor(html);
			}
		},this);
			
		}
		
		var dialogconfig = [];

		dialogconfig.id = id;
		dialogconfig.path = path;
		dialogconfig.url = selectedUrl;
		
		this.imageEditorDialog.show(dialogconfig);
	}
});
