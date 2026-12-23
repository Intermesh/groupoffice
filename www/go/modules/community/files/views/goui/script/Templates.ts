import {
	btn,
	browser,
	Button,
	column,
	comp,
	Component,
	datasourcestore,
	EntityID,
	fieldset,
	h4,
	hiddenfield,
	HiddenField,
	hr,
	Menu,
	menu,
	table,
	Table,
	tbar,
	textfield,
	TextField,
	Window
} from "@intermesh/goui";
import {t} from "./Translate.js";
import {AclLevel, client, DocumentTemplate, fileExtension, FileHandlerItem, fileHandlers, FileHandlerTarget, FormWindow, JmapDataSource, modules, UploadResponse} from "@intermesh/groupoffice-core";

/**
 * A file that users copy to start a new document, see FileTemplate on the server
 */
export interface FileTemplate extends DocumentTemplate {
	/** Templates with the same group are together in the menu */
	groupName: string | null,
	/** The proposed name of a new document, without extension */
	fileName: string | null,
	blobId: string,
	permissionLevel: AclLevel
}

export const fileTemplateDS = new JmapDataSource<FileTemplate>("FileTemplate");

/**
 * The templates that the user may use: those without a group first, and by name in their group
 */
export async function loadTemplates(): Promise<FileTemplate[]> {
	const {ids} = await fileTemplateDS.query({
		sort: [{property: "groupName", isAscending: true}, {property: "name", isAscending: true}]
	});
	if (!ids.length) {
		return [];
	}
	const {list} = await fileTemplateDS.get(ids);
	return list.sort((a, b) => ids.indexOf(a.id) - ids.indexOf(b.id));
}

function mayAddTemplates(): boolean {
	return !!modules.get("community", "files")?.userRights.mayManageTemplates;
}

/**
 * The menu of "New document": the templates by group, and the window to manage them for who may do that
 *
 * @param onSelect Called with the template that the user picks
 */
export function templatesMenu(onSelect: (template: FileTemplate) => void): Menu {
	let opening = 0;
	const m = menu({
		listeners: {
			beforeshow: () => {
				const current = ++opening;
				m.items.replace(btn({text: t("Loading..."), disabled: true}));
				loadTemplates().then(templates => {
					if (current === opening) {
						m.items.replace(...items(templates));
					}
				}).catch(e => {
					m.hide();
					void Window.error(e);
				});
			}
		}
	});

	const items = (templates: FileTemplate[]): Component[] => {
		const components: Component[] = [];
		let group: string | null = null;
		for (const template of templates) {
			if (template.groupName !== group) {
				group = template.groupName;
				components.push(h4({cls: "files-templates-group", text: group ?? ""}));
			}
			components.push(btn({
				icon: "description",
				text: template.name,
				handler: () => onSelect(template)
			}));
		}
		if (!templates.length) {
			components.push(btn({text: t("There are no templates"), disabled: true}));
		}
		if (mayAddTemplates() || templates.some(template => template.permissionLevel >= AclLevel.WRITE)) {
			components.push(hr(), btn({
				icon: "settings",
				text: t("Manage templates") + "...",
				handler: () => new TemplatesWindow().show()
			}));
		}
		return components;
	};
	return m;
}

async function pickFile(): Promise<UploadResponse | undefined> {
	const [file] = await browser.pickLocalFiles(false, false);
	return file ? client.upload(file) : undefined;
}

/**
 * The properties, file and permissions of a template
 */
class TemplateDialog extends FormWindow<FileTemplate> {
	private readonly nameField: TextField;
	private readonly blobField: HiddenField;
	private readonly fileButton: Button;
	/** Of a new file. The server may know the file by the name of an earlier upload with the same content. */
	private newExtension?: string;

	constructor() {
		super("FileTemplate");
		this.title = t("Template");
		this.width = 560;
		this.height = 560;
		this.modal = true;

		this.generalTab.items.add(fieldset({cls: "vbox gap"},
			this.nameField = textfield({name: "name", label: t("Name"), required: true}),
			textfield({
				name: "groupName",
				label: t("Group"),
				hint: t("Templates with the same group are together in the menu.")
			}),
			textfield({
				name: "fileName",
				label: t("File name of new documents"),
				hint: t("The name of the template when it's empty")
			}),
			this.blobField = hiddenfield({name: "blobId"}) as HiddenField,
			comp({cls: "hbox files-row"},
				this.fileButton = btn({
					type: "button",
					icon: "download",
					title: t("Download"),
					handler: () => void this.download()
				}),
				comp({flex: 1}),
				btn({
					type: "button",
					icon: "upload",
					text: t("Replace file"),
					handler: () => void this.replaceFile()
				})
			)
		));
		this.addSharePanel();

		this.form.on("beforesave", ({data}) => {
			if (this.newExtension !== undefined) {
				data.extension = this.newExtension;
			}
		});
		this.form.on("load", ({data}) => {
			this.fileButton.text = data.name + "." + data.extension;
		});
	}

	/**
	 * Use an uploaded file for the template
	 */
	public setFile(blob: UploadResponse) {
		this.blobField.value = blob.id;
		this.newExtension = fileExtension(blob.name);
		this.fileButton.text = blob.name;
		if (!this.nameField.value) {
			this.nameField.value = blob.name.replace(/\.[^.]+$/, "");
		}
	}

	private async replaceFile() {
		this.mask();
		try {
			const blob = await pickFile();
			if (blob) {
				this.setFile(blob);
			}
		} catch (e) {
			void Window.error(e);
		} finally {
			this.unmask();
		}
	}

	private async download() {
		await client.downloadBlobId(this.blobField.value as string, this.fileButton.text);
	}
}

/**
 * The templates that the user may use. Who has the right can add templates, and who may write one can change it.
 */
export class TemplatesWindow extends Window {
	private readonly table: Table;
	private readonly openButton: Button;
	private readonly editButton: Button;
	private readonly deleteButton: Button;

	constructor() {
		super();
		this.title = t("Templates");
		this.stateId = "files-templates";
		this.width = 640;
		this.height = 520;
		this.resizable = true;
		this.maximizable = true;

		this.table = table({
			store: datasourcestore({
				dataSource: fileTemplateDS,
				sort: [{property: "name", isAscending: true}]
			}),
			rowSelectionConfig: {
				multiSelect: false,
				listeners: {
					selectionchange: ({selected}) => {
						this.openButton.disabled = !selected[0];
						this.editButton.disabled = !selected[0] || selected[0].record.permissionLevel < AclLevel.WRITE;
						this.deleteButton.disabled = !selected[0] || selected[0].record.permissionLevel < AclLevel.DELETE;
					}
				}
			},
			columns: [
				column({id: "name", header: t("Name"), sortable: true, resizable: true}),
				column({id: "groupName", header: t("Group"), sortable: true, resizable: true, width: 180}),
				column({id: "extension", header: t("Type"), width: 90})
			],
			listeners: {
				rowdblclick: ({target, storeIndex}) => {
					const template = target.store.get(storeIndex) as FileTemplate;
					if (template.permissionLevel >= AclLevel.WRITE) {
						void this.edit(template.id);
					}
				}
			}
		});

		this.items.add(
			tbar({cls: "border-bottom"},
				"->",
				this.openButton = btn({
					icon: "open_in_new",
					title: t("Open with"),
					disabled: true,
					handler: button => {
						const [selected] = this.table.rowSelection!.getSelected();
						if (selected) {
							void this.openWith(selected.record as FileTemplate, button);
						}
					}
				}),
				this.editButton = btn({
					icon: "edit",
					title: t("Edit"),
					disabled: true,
					handler: () => {
						const [selected] = this.table.rowSelection!.getSelected();
						if (selected) {
							void this.edit(selected.record.id);
						}
					}
				}),
				this.deleteButton = btn({
					icon: "delete",
					title: t("Delete"),
					disabled: true,
					handler: () => {
						const [selected] = this.table.rowSelection!.getSelected();
						if (selected) {
							void fileTemplateDS.confirmDestroy([selected.record.id]);
						}
					}
				}),
				btn({
					cls: "filled primary",
					icon: "add",
					text: t("Add"),
					hidden: !mayAddTemplates(),
					handler: () => void this.add()
				})
			),
			comp({cls: "scroll bg-lowest", flex: 1}, this.table)
		);
		this.on("render", () => void this.table.store.load());
	}

	private async add() {
		this.mask();
		try {
			const blob = await pickFile();
			if (blob) {
				const dialog = new TemplateDialog();
				dialog.show();
				dialog.setFile(blob);
			}
		} catch (e) {
			void Window.error(e);
		} finally {
			this.unmask();
		}
	}

	/**
	 * Show the programs that open the template. They save to a file, so the server gives the template as a file to who
	 * may change it. The file is there before the menu shows, because browsers block a window that isn't opened directly
	 * by a click. Others open it read-only.
	 */
	private async openWith(template: FileTemplate, button: Button) {
		const item: FileHandlerItem = {name: template.name + "." + template.extension, blobId: template.blobId};
		let target: FileHandlerTarget | undefined;
		if (template.permissionLevel >= AclLevel.WRITE) {
			this.mask();
			try {
				const file = await client.jmap("FileTemplate/editableFile", {id: template.id});
				target = {fileId: file.id, name: file.name, mayWrite: true};
			} catch (e) {
				void Window.error(e);
				return;
			} finally {
				this.unmask();
			}
		}
		const openWith = fileHandlers.openWithMenu(item, target);
		openWith.isDropdown = true;
		openWith.showFor(button.el);
	}

	private async edit(id: EntityID) {
		const dialog = new TemplateDialog();
		dialog.show();
		await dialog.load(id);
	}
}
