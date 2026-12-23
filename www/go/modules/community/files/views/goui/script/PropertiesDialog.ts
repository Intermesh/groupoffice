import {btn, datefield, DateField, fieldset, form, tbar, textarea, TextAreaField, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {FileNode, fileNodeDS, isDirectory, rightsOf} from "./Index.js";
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
 * The description of a file or folder, and the date that the content of a file expires
 */
export class PropertiesDialog extends Window {
	private readonly commentField: TextAreaField;
	private readonly expiresField: DateField;

	constructor(private readonly node: FileNode) {
		super();
		this.title = t("Properties") + ": " + folderName(node);
		this.width = 480;
		this.modal = true;
		this.resizable = true;

		this.items.add(form({
				cls: "vbox",
				flex: 1,
				handler: () => void this.save()
			},
			fieldset({flex: 1, cls: "scroll vbox gap"},
				this.commentField = textarea({
					name: "comment",
					label: t("Description"),
					value: node.comment ?? "",
					autoHeight: true
				}),
				this.expiresField = datefield({
					name: "expiresAt",
					label: t("Content expires at"),
					hint: t("The file is marked from this day. It isn't deleted."),
					hidden: isDirectory(node),
					value: node.expiresAt ? dayOf(node.expiresAt) : undefined
				})
			),
			tbar({cls: "border-top"},
				"->",
				btn({type: "submit", cls: "filled primary", text: t("Save")})
			)
		));
		this.on("show", () => this.commentField.focus());
	}

	private async save() {
		const changes: Partial<FileNode> = {};
		const comment = (this.commentField.value as string ?? "").trim() || null;
		if (comment !== (this.node.comment ?? null)) {
			changes.comment = comment;
		}
		const day = this.expiresField.value as string || undefined;
		if (day !== (this.node.expiresAt ? dayOf(this.node.expiresAt) : undefined)) {
			const [year, month, date] = (day ?? "").split("-").map(Number);
			// from the start of that day, for the user
			changes.expiresAt = day ? new Date(year, month - 1, date).toISOString() : null;
		}

		if (Object.keys(changes).length) {
			this.mask();
			try {
				await fileNodeDS.update(this.node.id, changes);
			} catch (e) {
				void Window.error(e);
				return;
			} finally {
				this.unmask();
			}
		}
		this.close();
	}
}
