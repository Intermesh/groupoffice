/**
 * Field to pick a folder of the files module. The value is its path, like "users/john/Reports".
 */
go.form.FolderField = Ext.extend(Ext.form.TriggerField, {

	triggerClass: "fs-form-file-select",

	/**
	 * @cfg {Boolean} writable Only let the user pick a folder that they may add files to
	 */
	writable: false,

	onTriggerClick: function () {
		if (this.disabled) {
			return;
		}
		window.groupofficeCore.files.pickFolder({writable: this.writable}).then((folder) => {
			if (folder) {
				this.setValue(folder.path);
			}
		});
	}
});

Ext.reg("gofolderfield", go.form.FolderField);
