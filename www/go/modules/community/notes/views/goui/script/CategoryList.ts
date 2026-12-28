import {
	btn,
	CheckboxField,
	checkboxselectcolumn,
	checkboxSelectColumnRenderer,
	column,
	Component,
	ComponentEventMap,
	DataSourceStore,
	datasourcestore,
	EntityID,
	menu,
	menucolumn,
	t,
	table,
	Table
} from "@intermesh/goui";
import {AclLevel} from "@intermesh/groupoffice-core";
import {noteCategoryDS} from "./Index";
import {CategoryDialog} from "./CategoryDialog";

export interface CategoryListEventMap extends ComponentEventMap {
	/**
	 * Fires when the selected categories change
	 */
	change: {ids: string[]}
}

/**
 * Category selection used to filter the notes
 */
export class CategoryList extends Component<CategoryListEventMap> {

	private selected: Record<string, boolean> = {};
	private loading: Promise<unknown> = Promise.resolve();

	readonly list: Table<DataSourceStore>;

	constructor() {
		super();

		const store = datasourcestore({
			dataSource: noteCategoryDS,
			sort: [{property: "name"}]
		});

		this.list = table({
			store,
			headers: false,
			cls: "no-row-lines",
			rowSelectionConfig: {
				multiSelect: true,
				listeners: {
					selectionchange: ({selected}) => this.onSelectionChange(selected.map(r => String(r.record.id)))
				}
			},
			columns: [
				checkboxselectcolumn({
					renderer: (val, record, td, tbl, storeIndex, col) => {
						const cb = checkboxSelectColumnRenderer(val, record, td, tbl, storeIndex, col) as CheckboxField;
						if (record.color) {
							cb.color = "#" + record.color;
						}
						return cb;
					}
				}),
				column({
					id: "name",
					resizable: false
				}),
				menucolumn({
					menu: menu({
							listeners: {
								show: ({target}) => {
									const disabled = store.get(target.dataSet.rowIndex)!.permissionLevel < AclLevel.MANAGE;
									target.findChild("edit")!.disabled = disabled;
									target.findChild("delete")!.disabled = disabled;
								}
							}
						},
						btn({
							itemId: "edit",
							icon: "edit",
							text: t("Edit"),
							handler: async (me) => {
								const record = store.get(me.parent!.dataSet.rowIndex)!;
								const dlg = new CategoryDialog();
								await dlg.load(record.id);
								dlg.show();
							}
						}),
						btn({
							itemId: "delete",
							icon: "delete",
							text: t("Delete"),
							handler: (me) => {
								const record = store.get(me.parent!.dataSet.rowIndex)!;
								void noteCategoryDS.confirmDestroy([record.id]);
							}
						})
					)
				})
			]
		});

		store.on("load", () => {
			// The categories depend on the selected note books. Restore the selection of the remaining categories.
			const records = store.data.filter(r => this.selected[r.id]);
			Object.keys(this.selected).forEach(id => {
				if (!records.some(r => r.id == id)) {
					delete this.selected[id];
				}
			});
			this.list.rowSelection!.replace(...records);
		});

		this.items.add(this.list);
	}

	/**
	 * The selected category IDs
	 */
	get value() {
		return Object.keys(this.selected);
	}

	/**
	 * Show the personal and global categories and those of the given note books
	 */
	public showNoteBooks(noteBookIds: EntityID[]) {
		this.list.store.setFilter("noteBooks", {
			operator: "OR",
			conditions: [{mine: true}, {inNoteBooks: noteBookIds}]
		});
		// Never run two loads at once. A slow, older response could otherwise replace the newer filtered one.
		this.loading = this.loading.catch(() => {}).then(async () => {
			const before = this.value.join();
			await this.list.store.load();
			// a selected category that isn't available anymore may not filter the notes
			if (this.value.join() !== before) {
				this.fire("change", {ids: this.value});
			}
		});
		return this.loading;
	}

	private onSelectionChange(ids: string[]) {
		const before = this.value;

		// only categories that are loaded can be (de)selected, keep the others
		this.list.store.data.forEach(rec => delete this.selected[rec.id]);
		ids.forEach(id => this.selected[id] = true);

		const after = this.value;
		if (before.length !== after.length || before.some(id => !this.selected[id])) {
			this.fire("change", {ids: after});
		}
	}
}
