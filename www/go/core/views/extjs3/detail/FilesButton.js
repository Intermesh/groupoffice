/**
 * Button that opens the files folder of an item, for dialogs of old modules
 */
go.detail.FilesButton = Ext.extend(Ext.Button, {

	/**
	 * @cfg {String} model_name Name of the entity. The full class name of an old model is fine too.
	 */
	model_name: "",
	model_id: 0,
	// until the item is saved
	disabled: true,

	/**
	 * @param {int} id The id of the item, 0 when it isn't saved yet
	 */
	setId: function (id) {
		this.model_id = id;
		this.setDisabled(!id);
	},

	initComponent: function () {
		Ext.applyIf(this, {
			text: t("Files"),
			scope: this,
			handler: function () {
				window.groupofficeCore.browseEntityFolder(this.model_name.split("\\").pop(), this.model_id).catch((e) => {
					GO.errorDialog.show(e.description || e.message || e);
				});
			}
		});

		go.detail.FilesButton.superclass.initComponent.call(this);
	}
});

Ext.reg("gofilesbutton", go.detail.FilesButton);
