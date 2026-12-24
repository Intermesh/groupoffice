import {btn, column, ComboBox, comp, Component, createComponent, displayfield, TableColumn} from "@intermesh/goui";
import {CustomField, CustomFieldDialog, CustomFieldType, files} from "@intermesh/groupoffice-core";
import {t} from "./Translate.js";
import {fileNodeDS, isDirectory, TYPE_FILE} from "./Index.js";
import {openNode} from "./FileHandlers.js";
import {PickDialog} from "./PickDialog.js";

/**
 * Finds a file by its name, or lets the user browse for it. The value is the ID of the file.
 */
class FileCombo extends ComboBox {
	constructor() {
		super(fileNodeDS);
		this.filter = {nodeType: TYPE_FILE};
		this.clearable = true;
		this.buttons = [
			btn({
				icon: "folder",
				title: t("Browse"),
				handler: () => new PickDialog({multiSelect: false}, ([node]) => {
					this.value = node.id;
				}).show()
			})
		];
	}

	async valueToTextField(_field: this, value: string): Promise<string> {
		if (!value) {
			return "";
		}
		const node = await fileNodeDS.single(value).catch(() => undefined);
		return node?.name ?? t("Not found or no access");
	}
}

/**
 * A custom field that refers to a file. Values of the old files module can be a folder too.
 */
export class FileCustomField extends CustomFieldType {
	constructor() {
		super("File", "draft", t("File"));
	}

	getDialog(): CustomFieldDialog {
		return new CustomFieldDialog();
	}

	private renderer = async (id: any): Promise<string | Component> => {
		if (!id) {
			return "";
		}
		const node = await fileNodeDS.single(id).catch(() => undefined);
		if (!node) {
			return t("Not found or no access");
		}
		return comp({
			tagName: "a",
			text: node.name,
			listeners: {
				render: ({target}) => {
					target.el.addEventListener("click", ev => {
						ev.stopPropagation();
						isDirectory(node) ? files.openFolder(node.id) : openNode(node);
					});
				}
			}
		});
	}

	createTableColumn(field: CustomField): TableColumn {
		return column({...this.getColumnConfig(field), width: 160, renderer: this.renderer});
	}

	createDetailField(field: CustomField) {
		return displayfield({...this.getDetailFieldConfig(field), renderer: this.renderer} as any);
	}

	createFormField(field: CustomField) {
		return createComponent(new FileCombo(), this.getFormFieldConfig(field));
	}
}
