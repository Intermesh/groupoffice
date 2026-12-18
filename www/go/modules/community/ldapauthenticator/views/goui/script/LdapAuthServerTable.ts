import {btn, column, datasourcestore, DataSourceStore, menu, menucolumn, t, Table} from "@intermesh/goui";
import {jmapds} from "@intermesh/groupoffice-core";
import {LdapAuthServerDialog} from "./LdapAuthServerDialog";

export class LdapAuthServerTable extends Table<DataSourceStore> {
	constructor() {

		const store = datasourcestore({
			dataSource: jmapds("LdapAuthServer"),
			sort: [{property: "hostname", isAscending: true}],
		});

		const columns = [

			column({
				id: "hostname",
				header: t("Hostname", "community", "ldapauthenticator"),
				sortable: true
			}),
			column({
				id: "id",
				header: "ID",
				hidable: true,
				width: 120,
			}),
			menucolumn({
				id: "protocolVersion",
				menu: menu({},
					btn({
						text: "Edit",
						icon: "edit",
						handler: (btn) => {
							const record = store.get(btn.parent!.dataSet.rowIndex)!;
							const dlg = new LdapAuthServerDialog();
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
							void jmapds("LdapAuthServer").confirmDestroy([record.id]);
						}
					}))
			})
		];
		super(store, columns);

		this.on("rowdblclick", async ({storeIndex}) => {
			const dlg = new LdapAuthServerDialog();
			dlg.show();
			await dlg.load(this.store.get(storeIndex)!.id);
		});
	}

}
