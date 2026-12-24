import {datefield, DateField, fieldset, textarea} from "@intermesh/goui";
import {customFields, FormFieldset, FormWindow, matchesFieldSetFilter} from "@intermesh/groupoffice-core";
import {t} from "./Translate.js";
import {FileNode, isDirectory, rightsOf} from "./Index.js";
import {folderName} from "./FolderTree.js";

/**
 * Whether the user may change the properties of a file or folder: outside the trash, and not of the home folder and the
 * trash itself
 *
 * @param node
 * @param parent The folder that it's in, when it's known
 */
export function mayEditProperties(node: FileNode, parent?: FileNode): boolean {
	return !node.role && !node.trashedFrom && parent?.role !== "trash" && rightsOf(node, parent).mayModifyContent;
}

/**
 * Whether the expiry date of the file has passed. It's a reminder that the content must be checked: nothing is deleted.
 */
export function isExpired(node: Pick<FileNode, "expiresAt">): boolean {
	return !!node.expiresAt && new Date(node.expiresAt) <= new Date();
}

/**
 * The day in the time zone of the user, as the value of a date field
 */
function dayOf(date: string): string {
	const d = new Date(date);
	return [d.getFullYear(), d.getMonth() + 1, d.getDate()].map(n => String(n).padStart(2, "0")).join("-");
}

/**
 * The description and custom fields of a file or folder, and the date that the content of a file expires
 */
export class PropertiesDialog extends FormWindow<FileNode> {
	private readonly expiresField: DateField;

	constructor(node: FileNode) {
		super("FileNode");
		this.title = t("Properties") + ": " + folderName(node);
		this.stateId = "files-properties-dialog";
		this.modal = true;

		const comment = textarea({
			name: "comment",
			label: t("Description"),
			autoHeight: true
		});
		this.generalTab.items.add(
			fieldset({},
				comment,
				this.expiresField = datefield({
					name: "expiresAt",
					label: t("Content expires at"),
					hint: t("The file is marked from this day. It isn't deleted."),
					hidden: isDirectory(node)
				})
			)
		);
		this.addFieldSets(node);

		this.form.on("load", ({data}) => {
			// a time in UTC can be another day for the user
			this.expiresField.value = data.expiresAt ? dayOf(data.expiresAt) : undefined;
			this.expiresField.trackReset();
			comment.focus();
		});

		this.form.on("beforesave", ({data}) => {
			if ("comment" in data) {
				data.comment = (data.comment ?? "").trim() || null;
			}
			if ("expiresAt" in data) {
				const [year, month, date] = (data.expiresAt ?? "").split("-").map(Number);
				// from the start of that day, for the user
				data.expiresAt = data.expiresAt ? new Date(year, month - 1, date).toISOString() : null;
			}
		});

		void this.load(node.id);
	}

	/**
	 * Add the custom field sets that are for files, or for folders
	 */
	private addFieldSets(node: FileNode) {
		customFields.getFieldSets(this.entityName)
			.filter(fieldSet => matchesFieldSetFilter(fieldSet, node))
			.forEach(fieldSet => {
				const fields = new FormFieldset(fieldSet);
				if (fieldSet.isTab) {
					fields.title = fieldSet.name;
					fields.legend = "";
					this.cards.items.add(fields);
				} else {
					this.generalTab.items.add(fields);
				}
			});
	}
}
