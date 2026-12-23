import {btn, Button, comp, Component, fieldset, form, select, SelectField, tbar, textfield, TextField, Window} from "@intermesh/goui";
import {t} from "./Translate.js";
import {client, DocumentSource, fileTemplates, TemplateFillerPanel} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS} from "./Index.js";
import {openNode} from "./FileHandlers.js";
import {FileTemplate, loadTemplates} from "./Templates.js";
import {folderName} from "./FolderTree.js";
import {PickDialog} from "./PickDialog.js";

export interface NewDocumentConfig {
	/** The folder for the document, which the user may add files to */
	folder: FileNode,
	/** The template that's selected. The first one by default. */
	template?: FileTemplate,
	/** The item to fill in the template with, whose folder is given. The user can pick a folder in it. */
	source?: DocumentSource,
	/** Called when the document is saved, before it's opened */
	onCreated?: (node: FileNode) => void
}

/**
 * Makes a document from a template and opens it. When a module fills in templates, it adds its choices to the dialog.
 */
export class NewDocumentDialog extends Window {
	private readonly templateField: SelectField;
	private readonly nameField: TextField;
	private readonly folderText: Component;
	private readonly tagsText: Component;
	private readonly saveButton: Button;
	private readonly filler?: TemplateFillerPanel;
	private templates: FileTemplate[] = [];
	private folder: FileNode;
	/** The name that was proposed last, which isn't replaced when the user changed it */
	private proposedName = "";
	private loading = 0;

	constructor(private readonly config: NewDocumentConfig) {
		super();
		this.folder = config.folder;
		this.title = t("New document");
		this.width = 560;
		this.modal = true;
		this.resizable = true;
		this.filler = fileTemplates.filler?.createPanel(name => this.proposeName(name));

		this.items.add(form({
				cls: "vbox",
				flex: 1,
				handler: () => void this.create()
			},
			fieldset({cls: "scroll vbox gap", flex: 1},
				this.templateField = select({
					name: "template",
					label: t("Template"),
					required: true,
					valueField: "id",
					textRenderer: (template: any) => template.groupName ? template.groupName + " / " + template.name : template.name,
					options: [],
					listeners: {
						change: () => void this.update()
					}
				}),
				this.nameField = textfield({name: "name", label: t("Name"), required: true}),
				comp({cls: "hbox files-row", hidden: !config.source},
					this.folderText = comp({flex: 1, cls: "files-pick-label"}),
					btn({
						type: "button",
						icon: "folder_open",
						text: t("Select folder"),
						handler: () => this.pickFolder()
					})
				),
				this.tagsText = comp({
					hidden: true,
					text: t("This template has tags like {{contact.name}}. They're only filled in with the business module \"Document templates\".")
				}),
				...(this.filler ? [this.filler] : [])
			),
			tbar({cls: "border-top"},
				"->",
				this.saveButton = btn({type: "submit", cls: "filled primary", text: t("Create"), disabled: true})
			)
		));

		this.showFolder();
		this.on("render", () => void this.start());
	}

	private get template(): FileTemplate | undefined {
		return this.templates.find(template => template.id === this.templateField.value);
	}

	private async start() {
		this.mask();
		try {
			this.templates = await loadTemplates();
			if (!this.templates.length) {
				void Window.error(t("There are no templates"));
				this.close();
				return;
			}
			this.templateField.options = this.templates;
			this.templateField.value = this.templates.some(template => template.id === this.config.template?.id)
				? this.config.template!.id
				: this.templates[0].id;
			await this.update();
			this.nameField.focus();
			this.nameField.select();
		} catch (e) {
			void Window.error(e);
		} finally {
			this.unmask();
		}
	}

	private showFolder() {
		this.folderText.text = t("Folder") + ": " + folderName(this.folder);
	}

	private pickFolder() {
		new PickDialog({
			pickFolder: true,
			writable: true,
			rootFolderId: this.config.folder.id,
			folderId: this.folder.id
		}, ([folder]) => {
			this.folder = folder;
			this.showFolder();
		}).show();
	}

	/**
	 * Show what belongs to the selected template
	 */
	private async update() {
		const template = this.template, current = ++this.loading;
		if (!template) {
			return;
		}
		this.tagsText.hidden = !template.hasTags || !!this.filler;
		this.saveButton.disabled = true;
		let name: string | undefined;
		try {
			name = await this.filler?.setContext({template, folderId: this.folder.id, source: this.config.source});
		} catch (e) {
			void Window.error(e);
			return;
		}
		// the user has picked another template in the meantime
		if (current === this.loading) {
			this.proposeName(name || template.fileName || template.name);
			// the filler can add fields, which would put the button below the screen
			this.center();
			this.saveButton.disabled = false;
		}
	}

	private proposeName(name: string) {
		if (!this.nameField.value || this.nameField.value === this.proposedName) {
			this.nameField.value = name;
		}
		this.proposedName = name;
	}

	private async create() {
		const template = this.template;
		const name = (this.nameField.value as string ?? "").trim();
		if (!template || !name || this.saveButton.disabled) {
			return;
		}
		this.mask();
		try {
			const {id} = await client.jmap("FileTemplate/createDocument", {
				id: template.id,
				parentId: this.folder.id,
				name,
				sources: this.filler?.getSources() ?? []
			});
			// the method isn't a FileNode/set, so the data source doesn't know what changed
			await fileNodeDS.updateFromServer();
			const node = await fileNodeDS.single(id);
			this.close();
			this.config.onCreated?.(node);
			openNode(node);
		} catch (e) {
			void Window.error(e);
		} finally {
			this.unmask();
		}
	}
}
