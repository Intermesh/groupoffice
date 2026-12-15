import {btn, combobox, comp, Component, datasourcestore, DataSourceStore, searchbtn, t, tbar} from "@intermesh/goui";
import {BookmarksGridView} from "./BookmarksGridView.js";
import {AclLevel, emptystate, principalDS} from "@intermesh/groupoffice-core";
import {BookmarksDialog} from "./BookmarksDialog.js";
import {ManageCategoriesWindow} from "./ManageCategoriesWindow.js";
import {BookmarksColumnView} from "./BookmarksColumnView.js";
import {bookmarkDS, bookmarksCategoryDS} from "./Index.js";

export class Main extends Component {
	private isGridView: boolean = true;
	private readonly store: DataSourceStore;
	private readonly gridView: BookmarksGridView;
	private readonly columnView: BookmarksColumnView;

	constructor() {
		super();

		this.stateId = "bookmarks-main";

		this.store = datasourcestore({
			dataSource: bookmarkDS,
			sort: [{property: "category", isAscending: true}, {property: "name"}],
			queryParams: {
				limit: 0
			},
			filters: {
				permissionLevel: {
					permissionLevel: AclLevel.READ
				}
			},
			relations: {
				category: {
					path: "categoryId",
					dataSource: bookmarksCategoryDS
				}
			}
		});


		const gridView = this.gridView = new BookmarksGridView(this.store);

		const columnView = this.columnView = new BookmarksColumnView(this.store);
		columnView.hidden = true;

		const emptyState = emptystate({
			store: this.store,
			hidden: true,
			icon: "bookmarks",
			heading: t("No bookmarks yet"),
			description: t("Keep links to the websites you use often in one place, grouped in categories. A bookmark can also open inside GroupOffice as a module."),
			addText: t("Add bookmark"),
			onAdd: () => this.addBookmark()
		});

		this.store.on("load", () => {
			emptyState.hidden = this.store.count() > 0;
		});

		void this.store.load();

		const toolbar = tbar({
				cls: "border-bottom"
			},
			btn({
				icon: "add",
				text: t("Add"),
				handler: () => this.addBookmark()
			}),
			btn({
				icon: "view_module",
				text: t("Toggle view"),
				handler: () => {
					this.setGridView(!this.isGridView);
					this.saveState();
				}
			}),
			btn({
				icon: "settings",
				text: t("Manage categories"),
				handler: () => {
					const manageCategoriesGrid = new ManageCategoriesWindow();

					manageCategoriesGrid.show();
				}
			}),
			comp({tagName: "h5", text: t("Category")}),
			combobox({
				dataSource: bookmarksCategoryDS,
				name: "category",
				placeholder: t("Show all"),
				listeners: {
					setvalue: ({newValue}) => {
						if (!newValue) {
							this.store.clearFilter("categoryId");
						} else {
							this.store.setFilter("categoryId", {categoryId: newValue});
						}

						void this.store.load();
					},
					change: ({newValue}) => {
						if (newValue === "") {
							this.store.clearFilter("categoryId");

							void this.store.load();
						}
					}
				},
				clearable: true
			}),
			'->',
			searchbtn({
				listeners: {
					input: ({text}) => {
						this.store.setFilter("search", {text: text});
						void this.store.load();
					}
				}
			})
		);
		this.items.add(toolbar);
		this.items.add(gridView);
		this.items.add(columnView);
		this.items.add(emptyState);
	}

	private addBookmark() {
		const dlg = new BookmarksDialog();
		dlg.show();
	}

	private setGridView(isGridView: boolean) {
		this.isGridView = isGridView;
		this.gridView.hidden = !isGridView;
		this.columnView.hidden = isGridView;
	}

	protected buildState() {
		return {isGridView: this.isGridView};
	}

	protected restoreState(state: Record<string, any>) {
		if (state && "isGridView" in state) {
			this.setGridView(!!state.isGridView);
		}
	}
}