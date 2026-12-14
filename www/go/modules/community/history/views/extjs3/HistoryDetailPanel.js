/**
 * Who created and who last modified the item, with a tool that opens its history in a window
 */
Ext.define('go.modules.community.history.HistoryDetailPanel',{
	extend: go.detail.CreateModifyPanel,

	entityId: null,
	entity: null,

	// the history tool left of the collapse tool, like in GOUI
	collapseFirst: false,

	initComponent: function () {
		this.tools = [{
			id: "history",
			qtip: t("History"),
			handler: this.showHistory,
			scope: this
		}];

		this.callParent();

		this.on("afterrender", function () {
			// the theme has no x-tool-history, the ic- classes give the icon
			this.tools.history.addClass("ic-history");
		}, this);
	},

	onLoad: function (dv) {
		this.entityId = dv.model_id ? dv.model_id : dv.currentId; //model_id is from old display panel
		this.entity = dv.entity || dv.model_name || dv.entityStore.entity.name;
	},

	showHistory: function () {
		const grid = new go.modules.community.history.LogEntryGrid();

		grid.store.setFilter('entity', {
			entity: this.entity,
			entityId: this.entityId
		});

		new go.Window({
			title: t("History"),
			width: dp(800),
			height: dp(600),
			layout: "fit",
			items: [grid]
		}).show();

		grid.store.load();
	}
});
