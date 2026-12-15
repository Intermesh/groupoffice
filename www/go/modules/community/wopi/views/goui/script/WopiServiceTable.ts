import {btn, column, comp, datasourcestore, DataSourceStore, menu, menucolumn, t, Table, Window} from "@intermesh/goui";
import {jmapds} from "@intermesh/groupoffice-core";
import {WopiServiceDialog} from "./WopiServiceDialog";

export class WopiServiceTable extends Table<DataSourceStore> {
	constructor() {

		const store = datasourcestore({
			dataSource: jmapds("WopiService"),
			sort: [{property: "name", isAscending: true}],
		});

		const columns = [
			column({
				id: "type",
				header: "",
				sortable: false,
				width: 50,
				renderer: (v) => {
					const iconCls = v === "collabora" ? "ic-collabora" : "ic-office-online";
					return comp({tagName: "i", cls: "icon " + iconCls});
				}
			}),
			column({
				id: "name",
				header: t("name"),
				sortable: true
			}),
			menucolumn({
				id: "id",
				menu: menu({},
					btn({
						text: "Edit",
						icon: "edit",
						handler: (btn) => {
							const record = store.get(btn.parent!.dataSet.rowIndex)!;
							const dlg = new WopiServiceDialog();
							dlg.on("close", () => {
								void store.reload();
							})
							dlg.load(record.id).then(() => {
								dlg.show();
							})
						}
					}),
					btn({
						text: "Delete",
						icon: "delete",
						handler: (btn) => {
							const record = store.get(btn.parent!.dataSet.rowIndex)!;
							void jmapds("WopiService").confirmDestroy([record.id]);
						}
					}))
			})
		];
		super(store, columns);

		this.on("rowdblclick", async ({storeIndex}) => {
			const dlg = new WopiServiceDialog();
			dlg.show();
			await dlg.load(this.store.get(storeIndex)!.id);
		});
	}

}
