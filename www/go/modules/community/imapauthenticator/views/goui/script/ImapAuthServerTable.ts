import {btn, column, comp, datasourcestore, DataSourceStore, menu, menucolumn, t, Table, Window} from "@intermesh/goui";
import {jmapds} from "@intermesh/groupoffice-core";
import {ImapAuthServerDialog} from "./ImapAuthServerDialog";

export class ImapAuthServerTable extends Table<DataSourceStore> {
	constructor() {

		const store = datasourcestore({
			dataSource: jmapds("ImapAuthServer"),
			sort: [{property: "imapHostname", isAscending: true}],
		});

		const columns = [

			column({
				id: "imapHostname",
				header: t("Hostname", "community", "imapauthenticator"),
				sortable: true
			}),
			column({
				id: "id",
				sortable: true,
				hidable: true,
				header: "ID",
				width: 120,
			}),
			menucolumn({
				id: "smtpHostname",
				menu: menu({},
					btn({
						text: "Edit",
						icon: "edit",
						handler: (btn) => {
							const record = store.get(btn.parent!.dataSet.rowIndex)!;
							const dlg = new ImapAuthServerDialog();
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
							void jmapds("ImapAuthServer").confirmDestroy([record.id]);
						}
					}))
			})
		];
		super(store, columns);

		this.on("rowdblclick", async ({storeIndex}) => {
			const dlg = new ImapAuthServerDialog();
			dlg.show();
			await dlg.load(this.store.get(storeIndex)!.id);
		});
	}

}
