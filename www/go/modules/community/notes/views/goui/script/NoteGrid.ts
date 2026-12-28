import {column, datasourcestore, DataSourceStore, datetimecolumn, t, Table} from "@intermesh/goui";
import {NoteDialog} from "./NoteDialog";
import {Note, noteDS} from "./Index.js";
import {Encrypt} from "./Encrypt";
import {categoryLabels} from "./CategoryChips";
	import {AclLevel, customFields, Markdown, principalDS} from "@intermesh/groupoffice-core";

/**
 * How the list looks on a large screen: rows of two lines or a table with columns. See the user setting listView.
 */
export type ListView = "compact" | "table";

/**
 * The start of the text of a note on one line
 */
function preview(note: Note): string {
	const content = note.content ?? "";
	if (Encrypt.isEncrypted(content)) {
		return t("Encrypted data", "community", "notes");
	}

	// The start is enough for one line, long notes would make the list slow
	const start = content.replace(/<style\b.*?<\/style>/gis, "").slice(0, 5000);

	const html = note.type === "markdown"
		// without the images, because the browser loads them when the markdown is rendered
		? Markdown.contentToHtml(start.replace(/!\[[^\]]*]\([^)]*\)/g, ""), note.type)
		: start;

	return html
		// don't stick the words of two lines together
		.replace(/<br\b[^>]*>|<\/(p|div|li|h\d|tr|td|th|blockquote|pre)>/gi, "$& ")
		.stripTags()
		.replace(/\s+/g, " ")
		.trim()
		.slice(0, 200);
}

export class NoteGrid extends Table<DataSourceStore> {
	constructor() {
		super(
			datasourcestore({
				queryParams: {limit: 20},
				dataSource: noteDS,
				sort: [{
					property: "modifiedAt",
					isAscending: false
				}],
				relations: {
					modifier: {dataSource: principalDS, path: "modifiedBy"},
					creator: {dataSource: principalDS, path: 'createdBy'}
				}
			}),
			[
				column({
					header: t("ID"),
					id: "id",
					sortable: true,
					hidden: true,
					width: 80,
					resizable: true
				}),
				column({
					header: t("Name"),
					id: "name",
					sortable: true,
					resizable: true,
					minWidth: 160
				}),
				column({
					header: t("Categories"),
					id: "categoryIds",
					width: 200,
					resizable: true,
					hidden: true,
					renderer: (ids) => categoryLabels(ids)
				}),
				column({
					header: t("Preview"),
					id: "preview",
					width: 300,
					resizable: true,
					hidden: true,
					renderer: (v, record) => preview(record as Note)
				}),
				datetimecolumn({
					header: t("Created at"),
					id: "createdAt",
					sortable: true,
					resizable: true,
					hidden: true
				}),
				datetimecolumn({
					header: t("Modified at"),
					id: "modifiedAt",
					sortable: true,
					resizable: true,
				}),
				column({
					id: "creator/name",
					header: t("Created by"),
					width: 160,
					sortable: true,
					resizable: true,
					hidden: true
				}),
				column({
					id: "modifier/name",
					header: t("Modified by"),
					width: 160,
					sortable: true,
					resizable: true,
					hidden: true
				}),
			].concat(...customFields.getTableColumns("Note"))
		);

		this.scrollLoad = true;

		this.view = "compact";

		this.swipeActionsConfig = {
			end: (record) => record.permissionLevel < AclLevel.DELETE ? [] : [{
				icon: "delete",
				cls: "danger",
				text: t("Delete"),
				handler: (record) => {
					void noteDS.confirmDestroy([record.id]);
				}
			}]
		};

		this.on("rowdblclick", async ({target, storeIndex}) => {
			const dlg = new NoteDialog();
			dlg.show();
			await dlg.load(target.store.get(storeIndex)!.id);
		});

		this.on("delete", async () => {
			const ids = this.rowSelection!.getSelected()!.map(row => row.record.id);

			await noteDS.confirmDestroy(ids);
		});

	}

	/**
	 * Compact rows of two lines, like the list of messages, or a table with columns. A phone always gets compact rows.
	 */
	public set view(view: ListView) {
		this.compact = {
			lines: [["name", "modifiedAt"], ["preview", "categoryIds"]],
			media: view === "compact" ? "all" : undefined
		};
	}
}
