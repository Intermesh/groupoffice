import {btn, column, datasourcestore, DataSourceStore, datetimecolumn, menu, menucolumn, t, Table} from "@intermesh/goui";
import {NoteDialog} from "./NoteDialog";
import {noteDS} from "./Index.js";
	import {AclLevel, customFields, principalDS} from "@intermesh/groupoffice-core";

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
			].concat(...customFields.getTableColumns("Note"), [
				// the row menu, also the "More" swipe action
				menucolumn({
					menu: menu({
							listeners: {
								show: ({target}) => {
									const record = this.store.get(target.dataSet.rowIndex)!;
									target.findChild("edit")!.disabled = record.permissionLevel < AclLevel.WRITE;
									target.findChild("delete")!.disabled = record.permissionLevel < AclLevel.DELETE;
								}
							}
						},
						btn({
							itemId: "edit",
							icon: "edit",
							text: t("Edit"),
							handler: (btn) => {
								const record = this.store.get(btn.parent!.dataSet.rowIndex)!;
								const dlg = new NoteDialog();
								dlg.show();
								void dlg.load(record.id);
							}
						}),
						btn({
							itemId: "delete",
							icon: "delete",
							text: t("Delete"),
							handler: (btn) => {
								const record = this.store.get(btn.parent!.dataSet.rowIndex)!;
								void noteDS.confirmDestroy([record.id]);
							}
						})
					)
				})
			])
		);

		this.scrollLoad = true;

		// one item of 3 lines per note on a phone
		this.compact = {
			lines: ["name", "modifiedAt", "modifier/name"]
		};

		this.swipeActionsConfig = {
			start: (record) => record.permissionLevel < AclLevel.WRITE ? [] : [{
				icon: "edit",
				text: t("Edit"),
				handler: (record) => {
					const dlg = new NoteDialog();
					dlg.show();
					void dlg.load(record.id);
				}
			}],
			end: (record) => [
				{icon: "more_vert", text: t("More"), menu: "row"},
				...(record.permissionLevel < AclLevel.DELETE ? [] : [{
					icon: "delete" as const,
					cls: "danger",
					text: t("Delete"),
					handler: (record: any) => {
						void noteDS.confirmDestroy([record.id]);
					}
				}])
			]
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
}