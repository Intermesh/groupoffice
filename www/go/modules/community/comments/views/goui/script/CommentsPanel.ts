import {
	browser,
	btn,
	checkbox,
	CheckboxField,
	collapsebtn,
	comp,
	ComponentEventMap,
	section,
	Component,
	DefaultEntity,
	EntityID,
	fieldset,
	form,
	t,
	tbar,
	Window
} from "@intermesh/goui";
import CommentList from "./CommentList.js";
import {CommentEditor} from "./CommentEditor.js";
import {AclLevel, client, DetailPanel} from "@intermesh/groupoffice-core";
import {LabelDialog} from "./LabelDialog.js";
import {commentDS} from "./Index.js";

export class CommentsPanel extends Component {
	public focusEditorOnload = false;

	/**
	 * Hide the panel when there are no comments, like the drafts of a ticket
	 */
	public hideWhenEmpty = false;

	/**
	 * Show the private notes and drafts between the other comments and let the user add a private note, like on a
	 * support ticket. Only users who may change the item get these; others only see the comments without a section.
	 */
	public privateNotes = false;

	private readonly commentList!: CommentList;
	private readonly commentEditor!: CommentEditor;
	private readonly countBadge!: Component;
	private readonly privateField!: CheckboxField;

	private _section: string | undefined;

	/**
	 * Whether the private notes and drafts are shown for the loaded item
	 */
	private privateNotesEnabled = false;

	private entityId: EntityID | undefined;

	private _title!: string
	private readonly titleCmp: Component;

	set title(title: string) {
		if (this.titleCmp) {
			this.titleCmp.html = title;
		}

		this._title = title;
	}

	get title() {
		return this._title;
	}

	set section(section: string | undefined) {
		this._section = section;
		this.commentList.store.setFilter("section", {section: section})
	}

	get section() {
		return this._section;
	}

	constructor(public entityName: string) {
		super();

		this.cls = "card";

		this.title = t("Comments");

		this.disabled = true;

		this.commentList = new CommentList();
		this.commentEditor = new CommentEditor();

		this.countBadge = comp({
			minHeight: 25,
			minWidth: 25,
			hidden: true,
			text: "",
			cls: "count-badge"
		});

		this.commentList.store.on("load", () => {
			const count = this.commentList.store.count();
			this.countBadge.text = count.toString();
			if (this.hideWhenEmpty) {
				this.hidden = count === 0;
			}
		});

		// The store only reloads on changes when its list is visible. A panel that is hidden because it's empty would
		// never show new comments, like a draft that an AI assistant adds, so it reloads itself.
		const onCommentsChange = () => {
			if (this.hideWhenEmpty && this.hidden && this.entityId !== undefined && this.commentList.store.loaded && !this.commentList.store.loading) {
				void this.commentList.store.reload();
			}
		};
		commentDS.on("change", onCommentsChange);
		this.on("remove", () => {
			commentDS.un("change", onCommentsChange);
		});

		this.commentList.on("listready", () => {
			if (this.focusEditorOnload) {
				this.commentEditor.editor.focus();
				this.commentEditor.editor.el.scrollIntoView(false);
			}
		});

		this.items.add(comp({
				cls: "vbox"
			},
			tbar({},
				comp({
						cls: "hbox"
					}, this.titleCmp = comp({
						tagName: "h3",
						text: this.title,
						flex: 1
					}),
					this.countBadge,
				),
				"->",

				btn({
					hidden: !client.user.isAdmin,
					icon: "settings",
					handler: () => {
						if (client.user.isAdmin) {
							const lblDialog = new LabelDialog();

							lblDialog.store.load();

							lblDialog.show();
						}
					}
				}),
				collapsebtn({
					stateId: "comments-collapser",
					target: b => b.parent!.nextSibling()!
				}),
			),
			comp({},
				this.commentList,
				form({
						flex: 1,
						handler: (form) => {
							if (form.value.text.length > 0) {
								return commentDS.create(
									Object.assign({
										entity: this.entityName,
										entityId: this.entityId!,
										labels: form.value.labels,
										text: form.value.text,
										attachments: form.value.attachments,
										section: this.privateNotesEnabled && form.value.private ? "private" : this.section
									})
								).then((r) => {
									form.reset();
								}).catch((err) => {
									void Window.error(err);
								});
							}
						}
					},
					fieldset({},
						this.commentEditor
					),
					tbar({},
						// btn({
						// 	icon: "attach_file",
						// 	text: t("Attach file"),
						// 	handler: async () => {
						// 		const files = await browser.pickLocalFiles(true);
						// 		this.mask();
						// 		const blobs = await client.uploadMultiple((files));
						// 		this.unmask();
						//
						// 		const attachments = this.commentEditor.attachments.value;
						// 		blobs.forEach((blob: any) => {
						// 			attachments.push({
						// 				name: blob.name,
						// 				blobId: blob.id
						// 			})
						// 		})
						// 		this.commentEditor.attachments.value = attachments;
						// 	}
						// }),
						"->",
						this.privateField = checkbox({
							type: "switch",
							name: "private",
							label: t("Private"),
							hidden: true
						}),
						btn({
							type: "submit",
							text: t("Add comment"),
							icon: "send"
						})
					)
				)
			)
		));
	}

	public static addToDetail(detailPanel: DetailPanel) {
		const comments = new CommentsPanel(detailPanel.entityName);

		detailPanel.on("load", ({entity}) => {
			comments.load(entity.id, entity.permissionLevel);
		});

		detailPanel.scroller.items.add(comments);
	}

	public onLoad(entity: DefaultEntity) {
		void this.load(entity.id, entity.permissionLevel);
	}

	/**
	 * Load the comments of an item
	 *
	 * @param id
	 * @param permissionLevel The permission level of the user on the item. With {@see privateNotes} the private notes and
	 *   drafts are only loaded when the user may change it.
	 */
	public async load(id: EntityID, permissionLevel?: number) {
		this.entityId = id;

		this.privateNotesEnabled = this.privateNotes && this._section === undefined && (permissionLevel ?? 0) >= AclLevel.WRITE;
		this.privateField.hidden = !this.privateNotesEnabled;
		this.commentList.store.setFilter("section", {
			section: this.privateNotesEnabled ? [null, "private", "draft"] : this._section
		});

		this.commentList.store.setFilter("entity", {
			entity: this.entityName,
			entityId: id
		});

		this.commentEditor.editor.clearInvalid();

		await this.commentList.store.load();
		this.disabled = false;
	}
}