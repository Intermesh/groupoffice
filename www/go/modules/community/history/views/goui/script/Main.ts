import {
	checkbox,
	comp,
	Component,
	daterangefield,
	h3,
	hr,
	List,
	list,
	fieldset,
	searchbtn,
	splitter,
	store,
	t,
	tbar,
	DateRangeField, btn
} from "@intermesh/goui";
import {emptystate, principalcombo, SlideOutWest} from "@intermesh/groupoffice-core";
import {LogEntryGrid} from "./LogEntryGrid.js";
import {TypeGrid} from "./TypeGrid.js";

export class Main extends Component {
	private west: Component;
	private center: Component;

	/**
	 * On smaller screens the filters slide over the log, like the west panel of other modules
	 */
	private readonly slideOut: SlideOutWest;

	private logEntryGrid!: LogEntryGrid;
	private typeGrid!: TypeGrid;

	private selectedActions!: String[];
	private dateRangeField!: DateRangeField;

	constructor() {
		super();

		this.cls = "hbox fit";
		this.slideOut = new SlideOutWest(this, true);

		this.logEntryGrid = new LogEntryGrid();
		this.logEntryGrid.stateId = "history-logentry-grid";
		this.logEntryGrid.emptyState = emptystate({
			store: this.logEntryGrid.store,
			icon: "history",
			heading: t("Nothing logged in this period"),
			description: t("The history shows who created, changed or deleted items, when users logged in and out, failed login attempts, file downloads and sent e-mails. Choose another date range to see other entries."),
			filterNames: ["search", "user", "actions", "entities"]
		});

		this.items.add(
			this.slideOut.west = this.west = this.createWest(),
			splitter({
				resizeComponent: this.west
			}),
			this.center = this.createCenter()
		)

		this.on("render", () => {
			void this.typeGrid.load();
			this.dateRangeField.setThisWeek();
		})
	}

	private createWest() {
		this.typeGrid = new TypeGrid(this.logEntryGrid.store);

		this.selectedActions = [];

		return comp({
				itemId: "west",
				cls: "scroll ",
				width: 340
			},
			tbar({cls: this.slideOut.deviceCls + " border-bottom"},
				h3(t("Filters")),
				"->",
				this.slideOut.closeButton()
			),
			fieldset({},

				this.dateRangeField = daterangefield({
					label: t("Date"),
					listeners: {
						setvalue: ({newValue}) => {
							void this.logEntryGrid.store.setFilter("createdAt", {createdAt: newValue}).load();
						}
					}
				}),
				principalcombo({
					entity: "User",
					label: t("Users"),
					placeholder: t("All users"),
					required: false,
					clearable: true,
					listeners: {
						select: ({target, record}) => {
							this.logEntryGrid.store.setFilter("user", {createdBy: target.value});
							void this.logEntryGrid.store.load();
						},
						change: ({newValue}) => {
							if (!newValue) {
								this.logEntryGrid.store.clearFilter("user");

								void this.logEntryGrid.store.load();
							}
						}
					}
				})
			),

			tbar({},
				h3({
					text: t("Actions")
				})
			),
			list({
				cls: "checkbox-list",
				store: store({
					data: [
						{id: "create", label: t("Create")},
						{id: "update", label: t("Update")},
						{id: "delete", label: t("Delete")},
						{id: "login", label: t("Login")},
						{id: "logout", label: t("Logout")},
						{id: "badlogin", label: t("Bad login")},
						{id: "download", label: t("Download")},
						{id: "email", label: t("E-mail")},
					]
				}),
				renderer: (v, el, list: List) => {
					return [checkbox({
							label: v.label,
							listeners: {
								change: ({target, newValue}) => {
									const record = list.store.find((i) => i.label == target.label);

									if (newValue) {
										this.selectedActions.push(record!.id);
									} else {
										this.selectedActions = this.selectedActions.filter(action => action !== record!.id);
									}

									this.logEntryGrid.store.setFilter("actions", {actions: this.selectedActions});

									void this.logEntryGrid.store.load();
								}
							}
						})]
				},
				rowSelectionConfig: {
					multiSelect: true
				}
			}),

			tbar({} ,
				h3({
					text: t("Types")
				})
			),
			this.typeGrid
		)
	}

	private createCenter() {
		return comp({
				itemId: "center",
				cls: "vbox",
				flex: 1
			},
			tbar({
					cls: "border-bottom table-aligned"
				},
				this.slideOut.openButton({icon: "filter_list", title: t("Filters")}),
				"->",
				searchbtn({
					listeners: {
						input: ({text}) => {
							this.logEntryGrid.store.setFilter("search", {text});
							void this.logEntryGrid.store.load();
						}
					}
				}),
				// a sort button in compact rows
				this.logEntryGrid.initVisibleColumnButton(btn({
					icon: "view_column",
				}))
			),
			comp({
					cls: "scroll bg-lowest",
					flex: 1
				},
				this.logEntryGrid
			)
		)
	}
}