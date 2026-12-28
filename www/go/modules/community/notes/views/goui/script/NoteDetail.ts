import {br, btn, Button, comp, Component, datasourceform, DataSourceForm, h3, hr, menu, t, tbar} from "@intermesh/goui";
import {
	AclLevel,
	addbutton,
	customFields,
	CustomFieldDetailFieldset,
	DetailPanel,
	filesbutton,
	Image,
	linkbrowsebutton,
	Markdown,
	modules
} from "@intermesh/groupoffice-core";
import {NoteDialog} from "./NoteDialog";
import {CommentsPanel} from "@intermesh/community-comments";
import {Note, noteDS} from "./Index";
import {Encrypt} from "./Encrypt";
import {categoryLabels} from "./CategoryChips";

export class NoteDetail extends DetailPanel<Note> {
	private content: Component;
	private editBtn: Button;
	private deleteBtn: Button;
	private form: DataSourceForm;

	constructor() {
		super("Note");

		this.scroller.items.add(
			this.content = comp({
				cls: "normalize code-blocks card"
			})
		);

		this.scroller.items.add(
			//todo hide when empty
			this.form = datasourceform({dataSource: noteDS}, ...customFields.getFieldSets("Note").map(fs => new CustomFieldDetailFieldset(fs))))
		// Enlarge images when clicked in window
		Image.enableZoom(this.content.el);

		if(modules.isAvailable("community", "comments")) {
			this.scroller.items.add(new CommentsPanel(this.entityName));
		}

		this.addFiles();
		this.addLinks();

		this.addHistory();

		this.toolbar.items.add(
			this.editBtn = btn({
				icon: "edit",
				title: t("Edit"),
				handler: () => {
					const dlg = new NoteDialog();
					void dlg.load(this.entity!.id);
					dlg.show();
				}
			}),
			addbutton(),
			linkbrowsebutton(),
			btn({
				icon: "more_vert",
				menu: menu({},
					btn({
						icon: "print",
						text: t("Print"),
						handler: () => {
							this.print();
						}
					}),
					hr(),
					this.deleteBtn = btn({
						icon: "delete",
						text: t("Delete"),
						handler: () => {
							void noteDS.confirmDestroy([this.entity!.id]);
						}
					})
				)
			})
		)

		if (modules.isAvailable("legacy", "files")) {
			this.toolbar.items.insert(-1, filesbutton());
		}

		this.on("load", ({entity}) => {
			this.title = entity.name;

			this.deleteBtn.disabled = entity.permissionLevel < AclLevel.DELETE;
			this.editBtn.disabled = entity.permissionLevel < AclLevel.WRITE;

			this.content.items.clear();
			this.content.items.add(tbar({},h3({
				text: entity.name
			})));
			const categories = comp({cls: "note-detail-categories", hidden: true});
			this.content.items.add(categories);
			void categoryLabels(entity.categoryIds).then(labels => {
				if(labels) {
					categories.items.add(labels);
					categories.hidden = false;
				}
			});

			if(Encrypt.isEncrypted(entity.content)) {
				Encrypt.prompt(entity.content).then(decryptedText => {
					// An encrypted note can't be sanitized by the server on save
					this.content.items.add(comp({cls: "pad"}, Image.replace(Markdown.sanitize(Markdown.contentToHtml(decryptedText, entity.type)))));
				})
			} else{
				this.content.items.add(comp({cls: "pad"}, Image.replace(Markdown.contentToHtml(entity.content, entity.type))));
			}

			void this.form.load(entity.id);

		});
	}
}