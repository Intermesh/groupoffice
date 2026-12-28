import {
	browser,
	btn,
	Button,
	checkbox,
	checkboxselectcolumn,
	collapsebtn,
	column,
	comp,
	Component,
	EntityID,
	h4,
	hr,
	menu,
	menucolumn,
	mstbar,
	router,
	searchbtn,
	selectallcheckboxfield,
	selectmodebtn,
	t,
	tbar,
	Toolbar,
	Window
} from "@intermesh/goui";
import {
	AclLevel,
	client,
	emptystate,
	entities,
	Export,
	filterpanel, Import,
	jmapds,
	MainThreeColumnPanel,
	TableTitle,
	tabletitle
} from "@intermesh/groupoffice-core";
import {notebookgrid, NoteBookGrid} from "./NoteBookGrid";
import {NoteBookDialog} from "./NoteBookDialog";
import {ListView, NoteGrid} from "./NoteGrid";
import {NoteDetail} from "./NoteDetail";
import {NoteDialog} from "./NoteDialog";
import {noteBookDS} from "./Index.js";
import {CategoryList} from "./CategoryList";
import {CategoryDialog} from "./CategoryDialog";

export class Main extends MainThreeColumnPanel<Component, Component, NoteDetail> {
	private noteBookGrid!: NoteBookGrid;
	private categoryList!: CategoryList;
	private noteGrid!: NoteGrid;
	private noteGridToolbar!: Toolbar;
	private addButton!: Button;
	private tblTitle!: TableTitle;

	constructor() {
		super("notes");

		this.setup(this.createCenter(), this.createWest(), this.createEast());

		this.on("render", async () => {
			void this.noteBookGrid.store.load();
		});
	}

	private addNote() {
		const dlg = new NoteDialog();
		const noteBookId = this.noteBookGrid.rowSelection!.getSelected()[0].record.id;
		dlg.form.value = {
			noteBookId: noteBookId
		};
		dlg.show();
		dlg.form.on("save", ({data, isNew}) => {
			if (isNew) {
				entities.get("Note")!.goto(data.id);
			}
		})
	}

	protected createWest() {
		this.categoryList = new CategoryList();
		// remembers if the user collapsed the categories
		this.categoryList.stateId = "notes-categories";
		this.categoryList.on("change", ({ids}) => {
			this.noteGrid.store.setFilter("categories", ids.length ? {inCategories: ids} : undefined);
			void this.noteGrid.store.load();
		});

		this.noteBookGrid = notebookgrid({
			headers: false,
			stateId: "notes-noteBookGrid",
			cls: "no-row-lines",
			rowSelectionConfig: {
				multiSelect: true,
				listeners: {
					selectionchange: ({selected}) => {

						const noteBookIds = selected.map((row) => row.record.id),
							title = selected.map(r => r.record.name);

						this.tblTitle.title = title.join(", ");

						this.noteGrid.store.setFilter("notebook", {
							noteBookId: noteBookIds
						});

						void this.noteGrid.store.load();
						void this.categoryList.showNoteBooks(noteBookIds);

						this.addButton.disabled = !noteBookIds[0];

						if (client.user.notesSettings.rememberLastItems) {
							void jmapds("User").update(client.user.id, {
								notesSettings: {
									lastNoteBookIds: noteBookIds
								}
							})
						}
					}
				}
			},
			columns: [
				checkboxselectcolumn(),
				column({
					header: t("Name"),
					id: "name",
					sortable: true,
					resizable: false
				}),

				menucolumn({
						menu: menu({
								listeners: {
									show: ({target}) => {
										const record = this.noteBookGrid.store.get(target.dataSet.rowIndex)!;

										target.findChild("edit")!.disabled = record.permissionLevel < AclLevel.MANAGE;
										target.findChild("delete")!.disabled = !go.Modules.get("community", 'notes').userRights.mayChangeNoteBooks || record.permissionLevel < AclLevel.MANAGE;

									}
								}
							},
							btn({
								itemId: "edit",
								icon: "edit",
								text: t("Edit"),
								handler: (btn) => {
									const record = this.noteBookGrid.store.get(btn.parent!.dataSet.rowIndex)!

									const dlg = new NoteBookDialog();
									void dlg.load(record.id);
									dlg.show();

								}
							}),

							btn({
								itemId: "delete",
								icon: "delete",
								text: t("Delete"),
								handler: (btn) => {
									const record = this.noteBookGrid.store.get(btn.parent!.dataSet.rowIndex)!
									void noteBookDS.confirmDestroy([record.id]);
								}
							})
						)
					}
				),


			]
		});

		return comp({
				cls: "scroll",
				width: 300,
			},
			tbar({cls: "table-aligned compact"},
				selectallcheckboxfield({list: this.noteBookGrid}),

				h4(t("Notebooks")),
				"->",
				searchbtn({
					cls: "small",
					listeners: {
						input: ({text}) => {
							this.noteBookGrid.store.setFilter("search", {text});
							void this.noteBookGrid.store.load();
						}
					}
				}),
				btn({
					cls: "small",
					icon: "add",
					handler: () => {
						const dlg = new NoteBookDialog();
						dlg.show();
					}
				}),
				this.hideWestButton(),
				this.closeWestButton()
			),
			comp({
					flex: 1
				}, this.noteBookGrid
			),
			tbar({cls: "table-aligned compact"},
				selectallcheckboxfield({list: this.categoryList.list}),
				h4(t("Categories")),
				"->",
				btn({
					cls: "small",
					icon: "add",
					title: t("Create category"),
					handler: () => {
						const dlg = new CategoryDialog();
						dlg.show();
					}
				}),
				collapsebtn({
					cls: "small",
					target: this.categoryList
				})
			),
			this.categoryList,
			filterpanel({
				flex: 1,
				store: this.noteGrid.store,
				entityName: "Note"
			})
		);
	}

	protected createCenter() {
		this.noteGrid = new NoteGrid();
		this.noteGrid.stateId = "notes-noteGrid";
		this.noteGrid.view = this.listView();
		this.noteGrid.rowSelectionConfig = {
			multiSelect: true,
			listeners: {
				selectionchange: ({target, selected}) => {
					// in select mode a tap selects the note instead of opening it
					if (target.selectMode) {
						return;
					}

					const noteIds = selected.map((row) => row.record.id);

					if (noteIds[0]) {
						router.goto("note/" + noteIds[0]);
					}
				}
			}
		};

		this.addButton = btn({
			cls: "filled primary",
			title: t("Add"),
			icon: "add",
			disabled: true,
			handler: () => this.addNote()
		});

		this.noteGrid.emptyState = emptystate({
			store: this.noteGrid.store,
			icon: "sticky_note_2",
			heading: t("No notes yet"),
			description: t("Keep information you want to find again, like meeting minutes, instructions or ideas. Share notebooks with your colleagues and link notes to contacts and projects."),
			addText: t("Add note"),
			mayAdd: () => !this.addButton.disabled,
			onAdd: () => this.addNote()
		});

		return comp({
				cls: "vbox bg-lowest"
			},
			this.noteGridToolbar = tbar({
					cls: "bg-mid border-bottom table-aligned"
				},
				this.showWestButton(),
				this.openWestButton(),

				this.tblTitle = tabletitle({
					store: this.noteGrid.store,
					countEntityText: t("notes")
				}),

				"->",
				searchbtn({
					listeners: {
						input: ({text}) => {
							this.noteGrid.store.setFilter("search", {text});
							void this.noteGrid.store.load();
						}
					}
				}),
				this.addButton,
				btn({
					icon: "more_vert",
					menu: menu({},
						selectmodebtn({table: this.noteGrid, icon: "checklist"}),
						this.noteGrid.getVisibleColumnButton(),
						checkbox({
							type: "switch",
							label: t("Compact list"),
							// a phone always has a compact list
							hidden: window.matchMedia(browser.smallDeviceMedia()).matches,
							value: this.listView() === "compact",
							listeners: {
								change: ({newValue}) => void this.setListView(newValue ? "compact" : "table")
							}
						}),
						'-',
						btn({
							icon: "cloud_upload",
							text: t("Import"),
							handler: () => {
								Import.fromFile(
									'Note',
									'.csv, .xlsx, .json',
									{},
									{}
								);
							}
						}),
						hr(),
						btn({
							icon: "cloud_download",
							text: t("Export"),
							menu: menu({},
								btn({
									icon: "unknown_document",
									text: t("Microsoft Excel"),
									handler: () => {
										Export.toFile(
											'Note',
											this.noteGrid.store.queryParams,
											"xlsx");
									}
								}),
								btn({
									icon: "csv",
									text: t("Comma Separated Values"),
									handler: () => {
										Export.toFile(
											'Note',
											this.noteGrid.store.queryParams,
											"csv");
									}
								}),
								btn({
									icon: "html",
									text: t("Web page") + " (HTML)",
									handler: () => {
										Export.toFile(
											'Note',
											this.noteGrid.store.queryParams,
											"html");
									}
								}),
								btn({
									icon: "text_snippet",
									text: "JSON",
									handler: () => {
										Export.toFile(
											'Note',
											this.noteGrid.store.queryParams,
											"json");
									}
								})
							)
						})
					)
				}),
				mstbar({
						table: this.noteGrid
					},
					"->",
					btn({
						icon: "delete",
						title: t("Delete"),
						handler: (btn) => {
							this.noteGrid!.delete();
							btn.parent!.hide();
						}
					})
				)
			),

			comp({
					cls: "scroll bg-lowest",
					flex: 1
				},
				this.noteGrid
			)
		)
	}

	/**
	 * Compact rows or a table, see the user setting listView
	 */
	private listView(): ListView {
		return client.user.notesSettings?.listView === "table" ? "table" : "compact";
	}

	/**
	 * Show the list as compact rows or a table, and save it as a setting of the user
	 */
	private async setListView(view: ListView) {
		this.noteGrid.view = view;
		try {
			await jmapds("User").update(client.user.id, {notesSettings: {listView: view}});
		} catch (e: any) {
			void Window.error(e);
		}
	}

	protected createEast() {
		const detail = new NoteDetail();
		detail.toolbar.items.insert(0, this.hideEastButton(), this.closeEastButton());
		return detail;
	}

	public showNote(noteId: EntityID) {
		this.activatePanel(this.east);
		void this.east.load(noteId)
	}
}
