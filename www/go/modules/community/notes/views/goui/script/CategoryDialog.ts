import {checkbox, colorfield, ColorPicker, combobox, comp, t, textfield} from "@intermesh/goui";
import {AclLevel, FormWindow, modules} from "@intermesh/groupoffice-core";
import {noteBookDS, NoteCategory} from "./Index";

/**
 * Dialog for a personal category, a category of a note book or a global category
 */
export class CategoryDialog extends FormWindow<NoteCategory> {
	constructor() {
		super("NoteCategory");

		this.width = 380;
		this.height = 390;

		this.on("beforerender", () => {
			this.title = this.form.currentId ? t("Edit category") : t("Create category");
		});

		const noteBookFld = combobox({
			label: t("Notebook"),
			name: "noteBookId",
			placeholder: t("All"),
			clearable: true,
			dataSource: noteBookDS,
			displayProperty: "name",
			filter: {permissionLevel: AclLevel.MANAGE}
		});

		this.generalTab.items.add(
			comp({cls: "flow pad"},
				textfield({
					name: "name",
					label: t("Name"),
					required: true,
					flex: 1
				}),

				colorfield({
					name: "color",
					label: t("Color"),
					value: ColorPicker.randomColor(),
					width: 100
				}),

				noteBookFld,

				checkbox({
					hidden: !modules.get("community", "notes")!.userRights.mayChangeCategories,
					name: "isGlobal",
					label: t("Global category"),
					listeners: {
						setvalue: ({newValue}) => {
							noteBookFld.disabled = !!newValue;
						}
					}
				})
			)
		);

		this.form.on("beforesave", ({data}) => {
			// a global category can't belong to a note book
			if (data.isGlobal) {
				data.noteBookId = null;
			}
		});
	}
}
