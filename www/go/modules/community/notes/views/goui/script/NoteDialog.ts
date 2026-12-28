import {
	btn,
	Button,
	comp,
	EntityID,
	Fieldset,
	fieldset, hiddenfield,
	HiddenField,
	HtmlField,
	htmlfield,
	Notifier,
	root,
	t,
	tbar,
	TextField,
	textfield,
	Toolbar,
	Window
} from "@intermesh/goui";
import {
	client,
	customFields,
	FormFieldset,
	FormWindow,
	Image,
	Markdown,
	MarkdownField,
	markdownfield,
	TextType
} from "@intermesh/groupoffice-core";
import {notebookcombo} from "./NoteBookCombo";
import {Note} from "./Index";
import {Encrypt} from "./Encrypt";
import {categorychips} from "./CategoryChips";

export class NoteDialog extends FormWindow<Note> {
	private contentFld!: HtmlField | MarkdownField;
	private contentFieldset: Fieldset;
	private typeFld: HiddenField;
	private typeBtn: Button;

	private encryptTb: Toolbar
	private pw?: string // if set, will be used to decrypt content

	/**
	 * Resolves when the images of the loaded content are replaced, which resets the modified state of the content
	 */
	private imagesReplaced: Promise<void> = Promise.resolve();
	constructor() {
		super("Note");

		this.title = t("Note");

		this.stateId = "note-dialog";
		this.maximizable = true;
		this.resizable = true;
		this.hasLinks = true;
		this.draftRecovery = true;

		this.width = 800;
		this.height = 800;

		const encryptBtn = btn({icon:'lock', title: t('Encrypt'), hidden: !crypto.subtle}).on('click',e => {
			this.toggleEncrypt(e.target);
		});

		this.typeBtn = btn({
			title: t("Switch between HTML and Markdown editor"),
			handler: () => {
				void this.switchType();
			}
		});

		const categoriesFld = categorychips();

		this.generalTab.cls = "fit";
		this.generalTab.items.add(
			hiddenfield({name: "tmpFiles"}), //savemailas module uses this.
			this.typeFld = hiddenfield({name: "type"}),
			this.contentFieldset = fieldset({cls: "fit vbox gap"},
				comp({cls: "hbox gap wrap"},
					textfield({
						flex: 1,
						name: "name",
						label: t("Name"),
						required: true,
						minWidth: 200
					}),

					notebookcombo({
						width: 240,
						value: client.user.notesSettings.defaultNoteBookId,
						listeners: {
							setvalue: ({newValue}) => {
								categoriesFld.noteBookId = newValue as EntityID;
							}
						}
					}),
					this.typeBtn,
					encryptBtn
				),
				categoriesFld,
				this.encryptTb = tbar({hidden:true},
					textfield({itemId:'pw',type:'password',label:t('Password'), autocomplete: 'new-password', ignorePasswordManagers: true}),
					textfield({itemId:'pwc',type:'password',label:t('Confirm'), autocomplete: 'new-password', ignorePasswordManagers: true}).on('validate', ({target}) => {
						if(target.value !== (target.previousSibling() as TextField).value) {
							target.setInvalid(t("Passwords do not match"));
						}
					}),
				)
			)
		)

		this.setType(this.defaultType());

		this.form.on("beforeload", ({data}) => {
			// Existing notes keep their own type. Prefilled new notes (eg. from an e-mail) are HTML.
			this.setType(data?.type ?? (data?.content ? "html" : this.defaultType()));
			this.typeBtn.hidden = !this.form.isNew;
		});

		this.form.on("load", ({data}) => {

			if(Encrypt.isEncrypted(data.content)) {
				this.toggleEncrypt(encryptBtn);
				this.setPassword(Encrypt.lastPass);
				if(this.pw) {
					Encrypt.aesGcmDecrypt(data.content, this.pw).then(decryptedText => {
						this.setDecrypted(decryptedText);
					}).catch(e => {
						Encrypt.prompt(data.content).then(decryptedText => {
							this.setPassword(Encrypt.lastPass);
							this.setDecrypted(decryptedText);
						}).catch(e => {
							this.close();
						});
					})
				} else {
					Encrypt.prompt(data.content).then(decryptedText => {
						this.setPassword(Encrypt.lastPass);
						this.setDecrypted(decryptedText);
					})
				}

			}

			if(this.contentFld instanceof HtmlField) {
				const contentFld = this.contentFld;
				this.imagesReplaced = Image.replaceImages(contentFld.el).then(() => {
					contentFld.trackReset();
				});
			}
		})

		this.form.on("beforesave", ({data}) => {
			const pw =  this.encryptTb.hidden ? null : (this.encryptTb.findChild("pw") as TextField)!.value;
			if(pw && data.content) {
				if (!Encrypt.isEncrypted(data.content)) {
					Encrypt.aesGcmEncrypt(data.content, pw).then(encryptedText => {
						this.contentFld.value = encryptedText;

						this.form.handler!(this.form);
					});
					return false;
				}
			}
		});

		this.addCustomFields();
	}

	/**
	 * Encrypted notes are never stored as a draft, because the draft would hold the decrypted text
	 */
	protected getDraftValues() {
		if(!this.encryptTb.hidden) {
			return undefined;
		}
		const values = super.getDraftValues();
		if(values && typeof values.content === "string" && this.contentFld instanceof HtmlField) {
			values.content = this.stripImageData(values.content);
		}
		return values;
	}

	/**
	 * Remove the data URLs of uploaded images, which can be large. Image.replaceImages() loads them again by blob ID.
	 */
	private stripImageData(html: string) {
		const tpl = document.createElement("template");
		tpl.innerHTML = html;
		tpl.content.querySelectorAll("img[data-blob-id]").forEach(img => img.removeAttribute("src"));
		return tpl.innerHTML;
	}

	protected async restoreDraft(values: Record<string, any>) {
		// replacing the images resets the modified state, so it must not happen after the restore
		await this.imagesReplaced.catch(() => {});

		// a new note can be switched to the other editor
		if(values.type) {
			this.setType(values.type);
		}
		await super.restoreDraft(values);

		if(values.content && this.contentFld instanceof HtmlField) {
			void Image.replaceImages(this.contentFld.el);
		}
	}

	private defaultType(): TextType {
		return client.user.notesSettings?.defaultType ?? "html";
	}

	private createContentField(type: TextType) {
		if(type === "markdown") {
			return markdownfield({
				name: "content",
				flex: 1
			});
		}

		return htmlfield({
			name: "content",
			flex: 1,
			listeners: {

				insertimage: ({file, img}) => {
					root.mask();

					client.upload(file).then(r => {
						if (img) {
							img.dataset.blobId = r.id;
							img.removeAttribute("id");
						}
						Notifier.success(t("Uploaded {name} successfully").replace("{name}", file.name));
					}).catch((err) => {
						console.error(err);
						Notifier.error(t("Failed to upload {name}").replace("{name}", file.name));
					}).finally(() => {
						root.unmask();
					});
				}

			}
		});
	}

	/**
	 * Set the content type and swap the editor if needed.
	 */
	/**
	 * Show the decrypted text of a note in the editor
	 *
	 * The server can't sanitize an encrypted note on save, and the HTML editor shows it as HTML in the page.
	 */
	private setDecrypted(text: string) {
		this.contentFld.value = this.contentFld instanceof HtmlField ? Markdown.sanitize(text) : text;
	}

	private setType(type: TextType) {
		this.typeFld.value = type;
		this.typeBtn.icon = type === "markdown" ? "markdown" : "html";

		const isMarkdown = this.contentFld instanceof MarkdownField;
		if(this.contentFld && isMarkdown === (type === "markdown")) {
			return;
		}

		const fld = this.createContentField(type);
		if(this.contentFld) {
			this.contentFieldset.items.replaceAt(this.contentFieldset.items.indexOf(this.contentFld), fld);
		} else {
			this.contentFieldset.items.add(fld);
		}
		this.contentFld = fld;
	}

	/**
	 * Switch the editor of a new note between HTML and Markdown. Content is cleared because it can't be converted.
	 */
	private async switchType() {
		if(!this.contentFld.isEmpty() && !(await Window.confirm(t("Switching the editor will clear the content. Are you sure?")))) {
			return;
		}
		this.setType(this.typeFld.value === "markdown" ? "html" : "markdown");
		this.contentFld.focus();
	}

	toggleEncrypt(btn: Button) {
		if(this.encryptTb.hidden) {
			btn.icon = 'lock_open';
			this.encryptTb.show();
		} else {
			btn.icon = 'lock';
			this.encryptTb.hide();
		}
	}

	setPassword(pw: string) {
		this.pw = pw;
		(this.encryptTb.findChild("pw") as TextField)!.value = pw;
		(this.encryptTb.findChild("pwc") as TextField)!.value = pw;
	}

	protected addCustomFields() {
		//for notes all are tabs
		const fieldsets = customFields.getFieldSets(this.entityName).map(fs => new FormFieldset(fs))

		fieldsets.forEach((fs) => {
			//if (fs.fieldSet.isTab) {
				fs.title = fs.fieldSet.name;
				fs.legend = "";
				this.cards.items.add(fs);
		}, this);
	}
}