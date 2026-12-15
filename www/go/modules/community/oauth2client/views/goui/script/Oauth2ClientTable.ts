import {btn, column, comp, datasourcestore, menu, menucolumn, t, Table} from "@intermesh/goui";
import {Oauth2ClientDialog} from "./Oauth2ClientDialog";
import {Oauth2ClientDS} from "./Index";

export class Oauth2ClientTable extends Table {
	constructor() {
		const store = datasourcestore({
			dataSource: Oauth2ClientDS,
			sort: [{property: "name", isAscending: true}]
		});

		const columns = [
			column({
				id: "name",
				header: t("Name"),
				sortable: true
			}),
			column({
				id: "clientId",
				header: t("Client Id"),
				sortable: true
			}),
			column({
				header: t("Project ID"),
				id: "projectId",
			}),
			column({
				header: t("Provider"),
				id: "defaultClientId",
				width: 90,
				renderer: async (v) => {
					// const d = await DefaultClientDS.single(v);
					// return d ? d.name : "--";
					let cls = "ic-";
					switch (parseInt(v)) {
						case 1:
							cls += "google";
							break;
						case 2:
							cls += "microsoft";
							break;
						default:
							cls += "";

					}
					return comp({tagName: "i", cls: "icon "+cls});
				}
			}),
			column({
				width: 90,
				id: "openId",
				header: "Open ID",
				renderer: (v) =>
					v ? comp({tagName: "i", cls: "icon go-module-icon-openid"}) : ""
			}),
			menucolumn({
				id: "id",
				menu: menu({},
					btn({
						text: "Edit",
						icon: "edit",
						handler: (btn) => {
							const record = store.get(btn.parent!.dataSet.rowIndex)!;
							const dlg = new Oauth2ClientDialog();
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
							void Oauth2ClientDS.confirmDestroy([record.id]);
						}
					}))
			})
		];
		super(store, columns);

		this.on("rowdblclick", async ({storeIndex}) => {
			const dlg = new Oauth2ClientDialog();
			dlg.show();
			await dlg.load(this.store.get(storeIndex)!.id);
		});
	}
}