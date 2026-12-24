import {FieldSetDialog} from "@intermesh/groupoffice-core";
import {Fieldset, radio, RadioField} from "@intermesh/goui";
import {t} from "./Translate.js";
import {TYPE_DIRECTORY, TYPE_FILE} from "./Index.js";

/**
 * The dialog for a custom field set of files and folders. It can be limited to one of them, see matchesFieldSetFilter()
 */
export class FileFieldSetDialog extends FieldSetDialog {
	private readonly enableFor: RadioField;

	/** The filter as it was loaded, to keep properties that this dialog doesn't know */
	private filter: Record<string, any> = {};

	constructor() {
		super();
		this.stateId = "files-custom-field-set-dialog";

		// it has no name, as it's not a property of the field set but saved in its filter
		this.generalTab.findChildByType(Fieldset)!.items.add(
			this.enableFor = radio({
				label: t("Enable for"),
				type: "button",
				value: "all",
				options: [
					{text: t("All"), value: "all"},
					{text: t("Files"), value: TYPE_FILE},
					{text: t("Folders"), value: TYPE_DIRECTORY}
				]
			})
		);

		this.form.on("load", ({data}) => {
			const filter = (data as any).filter;
			// PHP sends an empty filter as an array
			this.filter = filter && !Array.isArray(filter) ? filter : {};
			this.enableFor.value = this.filter["@type"] ?? "all";
		});

		this.form.on("beforesave", ({data}) => {
			const filter = {...this.filter};
			if (this.enableFor.value === "all") {
				delete filter["@type"];
			} else {
				filter["@type"] = this.enableFor.value;
			}
			(data as any).filter = filter;
		});
	}
}
