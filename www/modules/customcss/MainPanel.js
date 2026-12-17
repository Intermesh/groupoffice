GO.customcss.MainPanel = function(config){
	config = config || {};

	config.items=[{
		xtype:'textarea',
		fieldLabel:'CSS',
		name:'css',
		anchor:'100% 50%',
		plugins: new GO.plugins.InsertAtCursorTextareaPlugin()
	},{
		xtype:'textarea',
		fieldLabel:'Javascript',
		name:'javascript',
		anchor:'100% 50%'
	}];

	config.labelAlign='top';
	config.waitMsgTarget=true;
	
	config.border= false;

	config.tbar=new Ext.Toolbar({
		cls:'go-head-tb',
		items:[{
		        xtype:'htmlcomponent',
		        html:t("Custom CSS styles and scripts", "customcss"),
		        cls:'go-module-title-tbar'
		},{
				iconCls:'btn-save',
				text:t("Save"),
				handler:function(){
					this.form.submit({
						url:GO.url('customcss/customcss/data'),
						waitMsg:t("Saving..."),
						callback:function(){

						}
					});
				},
				scope:this
		},{
			iconCls: 'btn-files',
			text:t("Select file", "customcss"),
			handler:function(){

				window.groupofficeCore.files.pickFiles({rootFolderId: GO.customcss.filesFolderId, extensions: this.filesFilter}).then((files) => {
					if (files.length) {
						this.form.findField('css').insertAtCursor(GO.settings.config.full_url+'index.php?r=files/file/download&id='+files[0].id);
					}
				});

			},
			scope:this
		}]
	});

	GO.customcss.MainPanel.superclass.constructor.call(this,config);
}

Ext.extend(GO.customcss.MainPanel, Ext.form.FormPanel, {
	afterRender : function(){
		GO.customcss.MainPanel.superclass.afterRender.call(this);
		this.form.load({
			url:GO.url('customcss/customcss/data'),
			waitMsg:t("Loading...")
		});
	}
	
});


GO.moduleManager.addModule('customcss', GO.customcss.MainPanel, {
	title : t("Custom CSS styles and scripts", "customcss"),
	iconCls : 'go-tab-icon-customcss',
	admin:true
});
