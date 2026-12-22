/**
 * The files of an item in a detail panel: the FilesDetailPanel of GOUI
 *
 * It's made when the item loads, because the panel knows its entity then.
 */
go.detail.FilesPanel = Ext.extend(Ext.Container, {

	onLoad: function (dv) {
		// Old modules may give the full class name
		const entity = (dv.entity || dv.model_name || dv.entityStore.entity.name).split("\\").pop();

		if (!this.panel) {
			this.panel = new window.groupofficeCore.FilesDetailPanel(entity);
			this.add(new go.GOUIWrapper({comp: this.panel}));
			this.doLayout();
		}
		this.panel.onLoad(dv.data);
	},

	/**
	 * Load the files again, from another folder when it's given
	 */
	reload: function (folderId) {
		this.panel && this.panel.reload(folderId);
	}
});

Ext.reg("gofilespanel", go.detail.FilesPanel);

/**
 * The panel of the files module that's in use
 */
go.detail.createFilesPanel = function () {
	return window.groupofficeCore.files.provider ? new go.detail.FilesPanel() : new go.modules.files.FilesDetailPanel();
};
