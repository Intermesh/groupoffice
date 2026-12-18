import {
	btn,
	column,
	comp,
	datasourcestore, EntityID,
	Fieldset, Format,
	h3, hr, menu, menucolumn,
	t,
	table,
	tbar, win, Window
} from "@intermesh/goui";
import {client, jmapds} from "@intermesh/groupoffice-core";
import {AccountWindow} from "./AccountWindow";

export class Settings extends Fieldset {
	constructor() {
		super();
		this.legend = t("DAV Accounts");
		const store = datasourcestore({
			dataSource: jmapds('DavAccount'),
		});

		this.items.add(comp({cls: 'fit'},
			tbar({},
				'->',
				btn({
					icon: 'add', cls: "primary filled", handler: () => {
						(new AccountWindow()).show()
					}
				})
			),
			table({
				cls: 'bg-lowest',
				store,
				columns: [
					column({
						id: 'active',
						width: 40,
						header: ' ',
						htmlEncode: false,
						renderer: (v, record) => '<i class="icon">' + (record.lastError ? 'warning' : (v ? 'check' : 'close')) + '</i>'
					}),
					column({id: 'name', header: t("Name")}),
					column({
						id: 'lastSync',
						header: t('Last Sync'),
						renderer: (date: string) => Format.smartDateTime(date, true)
					}),
					column({
						id: 'collections',
						header: t('Collections'),
						renderer: v => v ? Object.keys(v).length + '' : '0'
					}),
					menucolumn({
						id: "btn",
						menu: menu({},
							btn({
								icon: 'sync', text: 'Sync', handler: (me) => {
									const acc = me.parent!.dataSet.table.store.get(me.parent!.dataSet.rowIndex)!;

									me.disabled = true;
									this.mask();
									client.jmap('DavAccount/sync', {accountId: acc.id}).then((response) => {
										store.reload();
									}).catch((err) => {
										Window.error(err);
									}).finally(() => {
										// the menu is shared by all rows, so enable it again after a successful sync too
										me.disabled = false;
										this.unmask();
									})
								}
							}),

							btn({
								icon: "edit",
								text: t("Edit"),
								handler: async (btn) => {
									const acc = btn.parent!.dataSet.table.store.get(btn.parent!.dataSet.rowIndex)!;
									const d = new AccountWindow();
									await d.load(acc.id);
									d.show();
								}
							}),
							hr(),
							btn({
								icon: "delete",
								text: t("Delete"),
								handler: async (btn) => {
									const acc = btn.parent!.dataSet.table.store.get(btn.parent!.dataSet.rowIndex)!;
									this.deleteAccounts([acc.id]);
								}
							})
						)
					}),
				],
				rowSelectionConfig: {
					multiSelect: false,
				},
				listeners: {
					rowdblclick: ({target, storeIndex}) => {
						const d = new AccountWindow();
						d.show();
						void d.load(target.store.get(storeIndex)!.id!);
					},

					delete: async ({target}) => {
						const ids: string[] = target.rowSelection!.getSelected().map(row => row.id);
						this.deleteAccounts(ids);
					},
					render: ({target}) => {
						void target.store.load();
					}
				}
			})
		));
	}

	private deleteAccounts(ids: EntityID[]) {
		// ask to keep data
		const w = win({
				modal: true,
				title: t('Keep calendar data?'),
				closable: false,
				width: 600,
				listeners: {
					focus: ({target}) => {
						target.findChild("yes")!.focus();
					}
				}
			},

			comp({
				cls: "pad", html: t('Do you want to keep the synchronised calendars or delete those as well?')
					+ '<br>' + t('If only the account is deleted the calendars can still be deleted manually')
			}),

			tbar({},
				btn({
					text: t('Cancel'), handler: () => {
						w.close();
					}
				}),
				'->',
				btn({
					itemId: "no", text: t("Keep calendar data"), handler: () => {
						jmapds("DavAccount").setParams = {keepData: true};
						ids.map(id => jmapds("DavAccount").destroy(id));
						w.close();
					}
				}),
				btn({
					itemId: "yes", text: t("Delete all"), cls: "filled primary", handler: () => {
						jmapds("DavAccount").setParams = {keepData: false};
						ids.map(id => jmapds("DavAccount").destroy(id));
						w.close();
					}
				})
			)
		);

		w.show();
	}
}