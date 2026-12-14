import {btn, column, DataSourceStore, datasourcestore, datecolumn, hr, menu, menucolumn, t, Table} from "@intermesh/goui";
import {jmapds, principalDS} from "@intermesh/groupoffice-core";
import {AliasDialog} from "./AliasDialog";

export class AliasTable extends Table<DataSourceStore> {

	constructor() {
		const store = datasourcestore({
			dataSource: jmapds("MailAlias"),
			sort: [{property: "address", isAscending: true}],
			relations: {
				creator: {path: "createdBy", dataSource: principalDS},
				modifier: {path: "createdBy", dataSource: principalDS}
			}
		});

		const columns = [
			column({
				header: "ID",
				id:"id",
				resizable: true,
				width: 80,
				sortable: true,
				align: "right",
				hidden: true
			}),
			column({
				id: "address",
				resizable: true,
				header: t("Address"),
				sortable: true,
				renderer: (v, _record) => {
					if(v.charAt(0) === "@") {
						v = "*"+v;
					}
					return v;
				}
			}),
			column({
				id: "recipients",
				resizable: true,
				header: t("Goto"),
				sortable: true,
				renderer: columnValue => {
					return columnValue.join(", ");
				}
			}),

			datecolumn({
				header: t("Created at"),
				id: "createdAt",
				hidden: true,
				sortable: true
			}),

			column({
				header: t("Created by"),
				id: "creator/name",
				hidden: true,
				sortable: true,
				resizable: true
			}),
			datecolumn({
				header: t("Modified at"),
				id: "modifiedAt",
				hidden: true,
				sortable: true
			}),
			column({
				header: t("Modified by"),
				id: "modifier/name",
				hidden: true,
				resizable: true
			}),

			column({
				header: t("Active"),
				id: "active",
				resizable: false,
				width: 100,
				sortable: false,
				renderer: (v, _record) => {
					return v ? t("Yes"): t("No");
				}

			}),
			menucolumn({
				id: "btn",
				menu: menu({},
					btn({
						icon: "edit",
						text: t("Edit"),
						handler: async (btn) => {
							const book = btn.parent!.dataSet.table.store.get(btn.parent!.dataSet.rowIndex)!;
							const d = new AliasDialog();
							await d.load(book.id);
							d.show();
						}
					}),
					hr(),
					btn({
						icon: "delete",
						text: t("Delete"),
						handler: async (btn) => {
							const book = btn.parent!.dataSet.table.store.get(btn.parent!.dataSet.rowIndex)!;
							jmapds("MailAlias").confirmDestroy([book.id]);
						}
					})

				)
			}),
		];

		super(store, columns );
		this.rowSelectionConfig =  {
			multiSelect: true
		};
		this.scrollLoad = true;

		this.stateId = "maildomains-alias-table";
	}
}