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
	menucolumn,
	table,
	Table,
	tbar,
	textfield,
	TextField,
	Window
} from "@intermesh/goui";
import {t} from "./Translate.js";
import {AclLevel, client, DocumentTemplate, fileExtension, fileHandlers, FileHandlerTarget, FormWindow, JmapDataSource, modules, UploadResponse} from "@intermesh/groupoffice-core";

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
 * The file of a template, for the programs that open files
 *
 * They save to a file, so the server gives the template as a file to who may change it. Others open it read-only.
 */
async function editableFile(template: FileTemplate): Promise<FileHandlerTarget | undefined> {
	if (template.permissionLevel < AclLevel.WRITE) {
		return undefined;
	}
	const file = await client.jmap("FileTemplate/editableFile", {id: template.id});
	return {fileId: file.id, name: file.name, mayWrite: true};
}

/**
 * The properties, file and permissions of a template
 */
class TemplateDialog extends FormWindow<FileTemplate> {
	private readonly nameField: TextField;
	private readonly blobField: HiddenField;
	private readonly fileName: Component;
	/** As it's stored, to open its file */
	private template?: FileTemplate;
	/** Of a new file. The server may know the file by the name of an earlier upload with the same content. */
	private newExtension?: string;
	private saving?: Promise<void>;
	private readonly openWithMenu: Menu;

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
				this.fileName = comp({flex: 1, cls: "files-pick-label"}),
				btn({
					type: "button",
					icon: "open_in_new",
					text: t("Open with"),
					menu: this.openWithMenu = fileHandlers.openWithMenu(
						() => this.blobField.value ? {name: this.fileName.text, blobId: this.blobField.value as string} : undefined,
						() => this.openTarget()
					)
				}),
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
			this.template = data as FileTemplate;
			this.fileName.text = data.name + "." + data.extension;
		});
	}

	/**
	 * Use an uploaded file for the template
	 */
	public setFile(blob: UploadResponse) {
		this.blobField.value = blob.id;
		this.newExtension = fileExtension(blob.name);
		this.fileName.text = blob.name;
		if (!this.nameField.value) {
			this.nameField.value = blob.name.replace(/\.[^.]+$/, "");
		}
	}

	/**
	 * The file for "Open with". Programs save to a file of the template, so a new template is saved first.
	 *
	 * @return Undefined to open the file read-only: when the file of an existing template was replaced and that isn't saved
	 * yet
	 */
	private async openTarget(): Promise<FileHandlerTarget | undefined> {
		if (this.form.isNew) {
			// the menu can show again while it's being saved
			this.saving ??= this.saveNew().finally(() => this.saving = undefined);
			await this.saving;
			if (this.form.isNew) {
				// it covers the fields that must be corrected
				this.openWithMenu.hide();
			}
		}
		return this.template && this.newExtension === undefined ? editableFile(this.template) : undefined;
	}

	/**
	 * Save a new template and keep the dialog open. The form shows what's wrong when it can't be saved.
	 */
	private async saveNew() {
		this.closeOnSave = false;
		try {
			await this.form.submit();
		} finally {
			this.closeOnSave = true;
		}
		if (this.form.isNew) {
			return;
		}
		// what's saved isn't a change anymore: the next save would put the first file back over what a program changed
		this.form.trackReset();
		this.template = await fileTemplateDS.single(this.form.currentId!);
		this.newExtension = undefined;
		this.fileName.text = this.template!.name + "." + this.template!.extension;
		this.sharePanel!.setEntity(this.entityName, this.form.currentId);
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
}

/**
 * The templates that the user may use. Who has the right can add templates, and who may write one can change it.
 */
export class TemplatesWindow extends Window {
	private readonly table: Table;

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
				multiSelect: false
			},
			columns: [
				column({id: "name", header: t("Name"), sortable: true, resizable: true}),
				column({id: "groupName", header: t("Group"), sortable: true, resizable: true, width: 180}),
				column({id: "extension", header: t("Type"), width: 90}),
				menucolumn({menu: this.rowMenu()})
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
			tbar({cls: "border-bottom", hidden: !mayAddTemplates()},
				"->",
				btn({
					cls: "filled primary",
					icon: "add",
					text: t("Add"),
					handler: () => void this.add()
				})
			),
			comp({cls: "scroll bg-lowest", flex: 1}, this.table)
		);
		this.on("render", () => void this.table.store.load());
	}

	private rowMenu(): Menu {
		let m: Menu | undefined;
		// there's no row before the menu shows
		const template = () => m ? this.table.store.get(parseInt(m.dataSet.rowIndex)) as FileTemplate | undefined : undefined;
		m = menu({
				listeners: {
					beforeshow: ({target}) => {
						const level = template()?.permissionLevel ?? 0;
						target.findChild("edit")!.disabled = level < AclLevel.WRITE;
						target.findChild("delete")!.disabled = level < AclLevel.DELETE;
					}
				}
			},
			btn({
				text: t("Open with"),
				icon: "open_in_new",
				menu: fileHandlers.openWithMenu(
					() => {
						const record = template();
						return record && {name: record.name + "." + record.extension, blobId: record.blobId};
					},
					() => {
						const record = template()!;
						return record.permissionLevel >= AclLevel.WRITE ? editableFile(record) : undefined;
					}
				)
			}),
			btn({
				itemId: "edit",
				text: t("Edit"),
				icon: "edit",
				handler: () => void this.edit(template()!.id)
			}),
			"-",
			btn({
				itemId: "delete",
				text: t("Delete"),
				icon: "delete",
				handler: () => void fileTemplateDS.confirmDestroy([template()!.id])
			})
		);
		return m;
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

	private async edit(id: EntityID) {
		const dialog = new TemplateDialog();
		dialog.show();
		await dialog.load(id);
	}
}
