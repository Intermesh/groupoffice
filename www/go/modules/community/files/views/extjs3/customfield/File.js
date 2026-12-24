Ext.ns("go.modules.community.files.customfield");

/**
 * Shows the name of a file, and lets the user pick another one. The value is the ID of the file.
 *
 * Only for the custom fields of modules that aren't converted to GOUI yet, see FileCustomField.ts.
 */
go.modules.community.files.customfield.FileField = Ext.extend(Ext.form.TriggerField, {

	triggerClass: "fs-form-file-select",

	nodeId: null,

	// what's shown for nodeId, empty while it loads
	nodeName: "",

	onTriggerClick: function() {
		if (this.disabled) {
			return;
		}
		groupofficeCore.files.pickFiles({multiSelect: false}).then((picked) => {
			if (picked.length) {
				this.setValue(picked[0].id);
				this.fireEvent("change", this, this.nodeId);
			}
		});
	},

	setValue: function(id) {
		this.nodeId = id ? id + "" : null;
		this.showName("");
		if (this.nodeId) {
			const nodeId = this.nodeId;
			go.Db.store("FileNode").single(nodeId).then(node => node.name).catch(() => t("Not found or no access")).then((name) => {
				if (this.nodeId === nodeId && !this.isDestroyed) {
					this.showName(name);
				}
			});
		}
		return this;
	},

	showName: function(name) {
		this.nodeName = name;
		go.modules.community.files.customfield.FileField.superclass.setValue.call(this, name);
	},

	getValue: function() {
		// clearing the text clears the field
		return this.nodeName && this.rendered && this.getRawValue() === "" ? null : this.nodeId;
	},

	beforeBlur: function() {
		if (this.getRawValue() === "" && this.nodeName) {
			this.setValue(null);
		} else if (this.getRawValue() !== this.nodeName) {
			// a file can't be typed
			this.setRawValue(this.nodeName);
		}
	}
});

Ext.reg("filenodefield", go.modules.community.files.customfield.FileField);

go.modules.community.files.customfield.File = Ext.extend(go.customfields.type.Text, {

	name: "File",

	label: t("File"),

	iconCls: "ic-file",

	getDialog: function() {
		return new go.customfields.FieldDialog();
	},

	renderDetailView: function(value, data, customfield, cmp) {
		if (!value) {
			return "";
		}
		return go.Db.store("FileNode").single(value).then((node) => {
			const id = parseInt(node.id);
			const open = node["@type"] === "Directory" ? "openFolder" : "openFile";
			cmp.setValue('<a onclick="groupofficeCore.files.' + open + '(' + id + ')">' + Ext.util.Format.htmlEncode(node.name) + "</a>");
		}).catch(() => {
			cmp.setValue(t("Not found or no access"));
		}).finally(() => {
			cmp.setVisible(true);
		});
	},

	createFormFieldConfig: function(customfield, config) {
		const c = go.modules.community.files.customfield.File.superclass.createFormFieldConfig.call(this, customfield, config);
		c.xtype = "filenodefield";
		return c;
	},

	getFieldDefinition: function(field) {
		// a promise type gets the file before the store loads
		const def = go.modules.community.files.customfield.File.superclass.getFieldDefinition.call(this, field);
		def.type = "promise";
		def.promise = function(record) {
			const id = record[this.name] || (record.customFields && record.customFields[this.customField.databaseName]);
			return id ? go.Db.store("FileNode").single(id).catch(() => null) : Promise.resolve(null);
		};
		return def;
	},

	getRelations: function(customfield) {
		const relations = {};
		relations[customfield.databaseName] = {store: "FileNode", fk: customfield.databaseName};
		return relations;
	},

	getColumn: function(field) {
		const column = go.modules.community.files.customfield.File.superclass.getColumn.call(this, field);
		column.renderer = (node) => node ? Ext.util.Format.htmlEncode(node.name) : "";
		return column;
	}
});
