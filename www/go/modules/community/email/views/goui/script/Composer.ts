import {
	AutocompleteChips,
	autocompletechips,
	browser,
	btn,
	Button,
	column,
	comp,
	Component,
	datasourcestore,
	EntityID,
	Format,
	HtmlField,
	htmlfield,
	Menu,
	menu,
	Notifier,
	select,
	SelectField,
	table,
	tbar,
	textfield,
	TextField,
	Window
} from "@intermesh/goui";
import {t} from "./translate.js";
import {LEVEL_USE} from "./emailActions.js";
import {client, CreateLinkButton, createlinkbutton, files, jmapds, modules, RecipientPicker, validateEmail} from "@intermesh/groupoffice-core";
import {EmailAccount, EmailAddress, emailAccountDS, emailDS, formatAddress, Identity, identityDS, Mailbox, mailboxDS} from "./Index.js";
import {
	AutoLink,
	Draft,
	DraftAttachment,
	draftProperties,
	previousRecipientRecords,
	Priority,
	sentCopyMailbox,
	sentCopyPatch,
	submissionArguments,
	templateAttachments,
	templateBlock,
	templateSubject
} from "./compose.js";
import {editableHtml} from "./MessageHtml.js";
import {offerUnknownRecipients} from "./UnknownRecipientsWindow.js";
import {FilledTemplate, fillTemplate, templates} from "./templates.js";

/**
 * The extension point of the composer: another module adds buttons and properties of the submission with
 * `modules.register({..., extensions: {[COMPOSER_EXTENSIONS]: [{create: () => plugin}]}})`. Each composer creates
 * its own plugin, see {@link ComposerPlugin}.
 */
export const COMPOSER_EXTENSIONS = "community/email/composerExtensions";

/** The draft is saved this long after the user stopped typing, in milliseconds */
export const AUTOSAVE_DELAY = 5000;
/** And at least this often while the user keeps typing */
export const AUTOSAVE_MAX_DELAY = 60000;

export interface ComposerExtension {
	create(): ComposerPlugin
}

/**
 * The part of another module in one composer
 */
export interface ComposerPlugin {
	/** Components behind the subject, like the icon buttons to sign and encrypt */
	items?: Component[],

	/**
	 * The message that this one answers or forwards, when the composer opens
	 */
	setOriginal?(emailId: EntityID): void,

	/**
	 * The identity to send with is chosen, also when the composer opens
	 *
	 * @param account The account of the identity
	 */
	setIdentity?(identity: Identity, account: EmailAccount): void,

	/**
	 * Properties to add to the EmailSubmission that sends the message, which the module handles on the server
	 */
	submissionProperties?(): Record<string, any>,

	/**
	 * Check the message before it's sent, like by asking the user to confirm something
	 *
	 * @return False to not send it
	 */
	beforeSend?(recipients: {to: EmailAddress[], cc: EmailAddress[], bcc: EmailAddress[]}, identity: Identity): Promise<boolean>,

	/**
	 * Resolve an error of the submission, like by asking the user for a password
	 *
	 * @return True to send the message again, false when the plugin handled the error (like when the user cancelled),
	 *   undefined when it isn't an error of the plugin
	 */
	onSendError?(error: {type: string, description?: string}, identity: Identity): Promise<boolean | undefined>
}

export interface ComposeOptions {
	/** The account whose default identity is chosen */
	accountId?: EntityID,
	/** The identity with this address is chosen, eg. the from address of a draft */
	fromEmail?: string,
	to?: EmailAddress[],
	cc?: EmailAddress[],
	bcc?: EmailAddress[],
	subject?: string,
	/** HTML for below the signature, or above it with signatureBelowReply, like a quote. Images as in the editor. */
	quote?: string,
	/** HTML for above the signature, like the text that another module starts a message with. Sanitised already. */
	html?: string,
	/** The HTML of a draft, with its signature already */
	body?: string,
	attachments?: DraftAttachment[],
	inReplyTo?: string[] | null,
	references?: string[] | null,
	/** The Message-ID of the message that a forward forwards, see {@see Draft} */
	forwardedMessageId?: string | null,
	/** The items that the message is linked to when it's sent, like the contact it's written from */
	autoLinks?: AutoLink[],
	/** Normal by default */
	priority?: Priority,
	/** Ask the recipients for a read notification */
	readNotification?: boolean,
	/** The draft that is edited: it's deleted when the message is saved or sent */
	draftId?: EntityID,
	/** The message that this one answers or forwards: it gets the keyword when the message is sent */
	original?: {emailId: EntityID, mailboxId?: EntityID, keyword: "$answered" | "$forwarded"},
	/**
	 * The e-mail template the message starts with, or true for the default one of the account or user. The text in
	 * html goes in its place of "{body}". Not for a draft.
	 */
	template?: EntityID | true
}

/**
 * A field for e-mail addresses, with the users and contacts as suggestions
 *
 * An address that is typed and not confirmed with Enter or a comma is added when the field loses focus.
 */
class AddressField extends AutocompleteChips {
	private typed = "";

	protected internalRender(): HTMLElement {
		const el = super.internalRender();
		this.editor.el.addEventListener("input", () => {
			this.typed = this.editor.el.innerText.trim();
		});
		this.editor.el.addEventListener("blur", () => {
			this.addTyped();
		});
		return el;
	}

	/**
	 * Add the address that was typed but not confirmed yet
	 */
	public addTyped() {
		const typed = this.typed;
		this.typed = "";
		if (!validateEmail(typed)) {
			return;
		}
		const key = typed.toLowerCase();
		if (!this.addresses().some(a => a.email.toLowerCase() === key)) {
			this.value = this.value.concat([{name: null, email: typed}]);
		}
	}

	public addresses(): EmailAddress[] {
		return this.value as EmailAddress[];
	}

	/**
	 * Add addresses that aren't in the field yet
	 */
	public addAddresses(addresses: EmailAddress[]) {
		const keys = new Set(this.addresses().map(a => a.email.toLowerCase()));
		const added = addresses.filter(a => {
			const key = a.email.toLowerCase();
			if (keys.has(key)) {
				return false;
			}
			keys.add(key);
			return true;
		});
		if (added.length) {
			this.value = this.value.concat(added);
		}
	}

	/**
	 * Pick users and contacts with the picker of GroupOffice, which other modules add to, like the address book
	 */
	public pickRecipients() {
		const picker = new RecipientPicker();
		picker.on("select", ({recipients}) => {
			// a contact without an e-mail address can't be a recipient
			this.addAddresses(recipients.filter(r => r.email).map(r => ({name: r.name || null, email: r.email!})));
		});
		picker.show();
	}
}

function addressField(label: string, hidden = false): AddressField {
	const store = datasourcestore({
		dataSource: jmapds("Principal"),
		queryParams: {limit: 20},
		sort: [{property: "name", isAscending: true}]
	});
	const field = new AddressField(table({
		headers: false,
		store,
		columns: [
			column({
				id: "name",
				// an address the user wrote to may have no name
				renderer: (name: string | null, record: any) => record.email ? (name ? name + " <" + record.email + ">" : record.email) : name ?? ""
			})
		]
	}));
	field.label = label;
	field.hidden = hidden;
	field.value = [];
	field.buttons = [btn({icon: "person_add", title: t("Select people"), handler: () => field.pickRecipients()})];
	field.chipRenderer = (chip: Component, value: EmailAddress) => {
		chip.text = formatAddress(value);
	};
	field.pickerRecordToValue = (_field: any, record: any) => ({name: record.name ?? null, email: record.email ?? ""});
	// it's also called for the records in the list, which may have no address, like a user without one
	field.valueToKey = (value: EmailAddress) => (value.email ?? "").toLowerCase();
	field.textInputToValue = async (text: string) => {
		text = text.trim();
		return validateEmail(text) ? {name: null, email: text} : false;
	};
	// a user or contact without an e-mail address can't be a recipient
	field.on("change", () => {
		if (field.addresses().some(a => !a.email)) {
			field.value = field.addresses().filter(a => a.email);
		}
	});
	// the users and contacts, then the addresses that the user wrote to, see Email/addresses
	let run = 0;
	field.on("autocomplete", async ({input}) => {
		const current = ++run;
		store.setFilter("text", input ? {text: input} : undefined);
		const [, previous] = await Promise.all([
			store.load(),
			input.trim().length >= 2
				? client.jmap("Email/addresses", {text: input, limit: 10}).then(r => r.list as EmailAddress[], () => [])
				: Promise.resolve([] as EmailAddress[])
		]);
		if (current === run && previous.length) {
			store.loadData(previousRecipientRecords(store.getArray() as any[], previous) as any[], true);
		}
	});
	return field;
}

/**
 * Writes a message: a new one, a reply, a forward or a draft
 *
 * Saving makes a draft in the drafts mailbox. Sending makes the draft and sends it in one request; the draft then
 * becomes the copy in the sent mailbox, or it's deleted when the account keeps no copy, see {@see sentCopyMailbox()}.
 * A draft can't be changed, so a new draft replaces the previous one: the previous one is deleted after the new one is
 * made, so nothing is lost when that fails.
 */
/**
 * Whether a sent message is linked to items, which the savemailas module does. It's an old module without a GOUI
 * part, so modules.isAvailable() doesn't know it.
 */
function mayLinkMessages(): boolean {
	const savemailas = modules.get("legacy", "savemailas");
	return !!savemailas?.enabled && !!savemailas.userRights?.mayRead;
}

export class Composer extends Window {
	private readonly identityField: SelectField;
	private readonly toField: AddressField;
	private readonly ccField: AddressField;
	private readonly bccField: AddressField;
	private readonly subjectField: TextField;
	private readonly bodyField: HtmlField;
	private readonly attachmentList: Component;
	private readonly ccButton: Button;
	private readonly bccButton: Button;
	private readonly linkButton: CreateLinkButton;
	private readonly templateButton: Button;
	private readonly templateMenu: Menu;
	private readonly priorityButton: Button;
	private readonly readNotificationButton: Button;
	private priority: Priority = "3";
	private readNotification = false;
	/** The plugins of other modules, see {@link COMPOSER_EXTENSIONS} */
	private readonly plugins: ComposerPlugin[];

	private identities: Identity[] = [];
	private accounts: Record<string, EmailAccount> = {};
	private attachments: DraftAttachment[] = [];
	private options: ComposeOptions = {};
	/** The saved draft that the next save or send replaces */
	private draftId?: EntityID;
	/** The message as it was last saved or opened, to ask before closing with changes */
	private savedState = "";
	private discard = false;
	/**
	 * The object URLs of the images that the user added, revoked when the window closes. The images of a quoted
	 * message come from client.getBlobURL(), which the reading pane shares, so those aren't revoked here.
	 */
	private imageUrls: string[] = [];
	private uploads = 0;
	/** The draft is saved after the user stopped typing for a while, see {@link scheduleAutosave} */
	private autosaveTimer?: ReturnType<typeof setTimeout>;
	/** When the first unsaved change was made, so that typing without a pause saves too */
	private changedSince?: number;
	/** The save in progress, which sending waits for */
	private saving?: Promise<boolean>;
	/** Sending started: nothing is saved anymore */
	private sending = false;
	private autosaveStatus!: Component;
	/** The template that was chosen last */
	private template?: FilledTemplate;
	/** The part that the template filled, as it was filled, to see whether the user changed it */
	private templateHtml = "";

	constructor() {
		super();
		this.title = t("New message");
		this.width = 900;
		this.height = 720;
		this.resizable = true;
		this.maximizable = true;
		this.collapsible = true;
		this.cls = "email-composer";
		this.plugins = modules.getExtensions<ComposerExtension>(COMPOSER_EXTENSIONS).map(e => e.create());

		this.items.add(
			comp({cls: "vbox fit"},
				comp({cls: "pad email-composer-headers"},
					comp({cls: "hbox email-composer-to"},
						this.identityField = select({
							label: t("From"),
							name: "identityId",
							listeners: {
								change: () => this.updateSignature()
							}
						}),
						this.templateButton = btn({icon: "description", title: t("Template"), hidden: true, menu: this.templateMenu = menu()})
					),
					comp({cls: "hbox email-composer-to"},
						this.toField = addressField(t("To")),
						this.ccButton = btn({cls: "small", text: t("CC"), handler: () => this.showField(this.ccField, this.ccButton)}),
						this.bccButton = btn({cls: "small", text: t("BCC"), handler: () => this.showField(this.bccField, this.bccButton)})
					),
					this.ccField = addressField(t("CC"), true),
					this.bccField = addressField(t("BCC"), true),
					comp({cls: "hbox email-composer-to"},
						this.subjectField = textfield({label: t("Subject"), name: "subject"}),
						this.priorityButton = btn({
							icon: "priority_high",
							menu: menu({},
								btn({icon: "priority_high", text: t("High priority"), handler: () => this.setPriority("1")}),
								btn({icon: "remove", text: t("Normal priority"), handler: () => this.setPriority("3")}),
								btn({icon: "low_priority", text: t("Low priority"), handler: () => this.setPriority("5")})
							)
						}),
						...this.plugins.flatMap(p => p.items ?? [])
					)
				),
				this.bodyField = htmlfield({
					name: "body",
					flex: 1,
					cls: "email-composer-body",
					listeners: {
						insertimage: ({file, img}) => void this.uploadImage(file, img),
						attachfile: ({file}) => void this.uploadAttachments([file])
					}
				}),
				this.attachmentList = comp({cls: "pad email-attachments"}),
				tbar({cls: "border-top"},
					this.attachButton(),
					// not in a form, so it doesn't make links itself: the savemailas module links the message when it's sent,
					// so only with that module
					this.linkButton = createlinkbutton({hidden: !mayLinkMessages()}),
					this.readNotificationButton = btn({
						icon: "mark_email_read",
						handler: () => this.setReadNotification(!this.readNotification)
					}),
					"->",
					this.autosaveStatus = comp({cls: "email-autosave-status"}),
					btn({icon: "save", title: t("Save draft"), handler: () => void this.save()}),
					btn({icon: "send", cls: "filled primary", text: t("Send"), handler: () => void this.send()})
				)
			)
		);

		this.on("beforeclose", ({byUser}) => {
			if (byUser && !this.discard && this.state() !== this.savedState) {
				void Window.confirm(t("Close the message without saving it?")).then(yes => {
					if (yes) {
						this.discard = true;
						this.close();
					}
				});
				return false;
			}
		});
		this.on("close", () => {
			clearTimeout(this.autosaveTimer);
			this.imageUrls.forEach(url => URL.revokeObjectURL(url));
		});
		// Ctrl+Enter, or Cmd+Enter on a Mac, sends. Captured, before the editor adds a line.
		this.on("render", () => {
			// typing in the fields and the editor, and choosing another identity
			this.el.addEventListener("input", () => this.scheduleAutosave());
			this.el.addEventListener("change", () => this.scheduleAutosave());
			this.el.addEventListener("keydown", (ev: KeyboardEvent) => {
				if (ev.key === "Enter" && (ev.ctrlKey || ev.metaKey)) {
					ev.preventDefault();
					ev.stopPropagation();
					void this.send();
				}
			}, {capture: true});
		});
		this.setPriority("3");
		this.setReadNotification(false);
	}

	private setPriority(priority: Priority) {
		this.priority = priority;
		this.priorityButton.icon = priority === "5" ? "low_priority" : "priority_high";
		this.priorityButton.title = priority === "1" ? t("High priority") : priority === "5" ? t("Low priority") : t("Normal priority");
		this.priorityButton.el.classList.toggle("accent", priority !== "3");
		this.scheduleAutosave();
	}

	private setReadNotification(on: boolean) {
		this.readNotification = on;
		this.readNotificationButton.title = on ? t("A read notification is requested") : t("Request a read notification");
		this.readNotificationButton.el.classList.toggle("accent", on);
		this.scheduleAutosave();
	}

	/**
	 * Load the identities and fill in the message, then show the window
	 */
	public async load(options: ComposeOptions = {}) {
		this.options = options;
		this.draftId = options.draftId;

		const accountIds = (await emailAccountDS.query({})).ids;
		const accounts = (await emailAccountDS.get(accountIds)).list.filter(a => a.permissionLevel >= LEVEL_USE);
		this.accounts = Object.fromEntries(accounts.map(a => [a.id, a]));
		const identityIds = (await identityDS.query({})).ids;
		this.identities = (await identityDS.get(identityIds)).list.filter(i => this.accounts[i.emailAccountId]);
		if (!this.identities.length) {
			void Window.error(t("You have no e-mail account to send with."));
			return;
		}

		this.identityField.options = this.identities.map(i => ({value: i.id, name: formatAddress(i)}));
		this.identityField.value = this.chooseIdentity(options).id;
		if (options.original) {
			for (const plugin of this.plugins) {
				plugin.setOriginal?.(options.original.emailId);
			}
		}
		this.updatePlugins();

		if (options.body === undefined && options.template !== undefined) {
			this.template = await this.fillTemplate(options.template === true ? undefined : options.template, options.to?.[0]?.email);
		}

		this.toField.value = options.to ?? [];
		this.ccField.value = options.cc ?? [];
		this.bccField.value = options.bcc ?? [];
		for (const [field, button] of [[this.ccField, this.ccButton], [this.bccField, this.bccButton]] as const) {
			if (field.value.length) {
				// without focus: the window isn't shown yet
				field.hidden = false;
				button.hidden = true;
			}
		}
		this.subjectField.value = templateSubject(options.subject ?? "", undefined, this.template?.subject ?? "");
		this.attachments = templateAttachments(options.attachments ?? [], [], this.template?.attachments ?? []);
		this.renderAttachments();
		this.linkButton.createLinkField.value = (options.autoLinks ?? []).map(l => ({entityName: l.entity, entityId: l.entityId}));
		this.setPriority(options.priority ?? "3");
		this.setReadNotification(!!options.readNotification);

		this.show();
		this.bodyField.value = options.body ?? this.initialBody(options.quote ?? "");
		this.templateHtml = this.templateElement()?.innerHTML ?? "";
		void this.loadTemplates();
		// it counts as changed only when the user changes something
		this.savedState = this.state();
		if (!this.toField.value.length) {
			this.toField.focus();
		} else if (!options.subject) {
			this.subjectField.focus();
		} else {
			this.bodyField.focus();
		}
	}

	/**
	 * Tell the plugins which identity is chosen
	 */
	private updatePlugins() {
		const identity = this.identity();
		const account = this.accounts[identity.emailAccountId];
		for (const plugin of this.plugins) {
			plugin.setIdentity?.(identity, account);
		}
	}

	private chooseIdentity(options: ComposeOptions): Identity {
		const byEmail = options.fromEmail ? this.identities.find(i => i.email.toLowerCase() === options.fromEmail!.toLowerCase()) : undefined;
		const ofAccount = this.identities.filter(i => i.emailAccountId == options.accountId);
		return byEmail ?? ofAccount.find(i => i.isDefault) ?? ofAccount[0] ?? this.identities.find(i => i.isDefault) ?? this.identities[0];
	}

	private identity(): Identity {
		return this.identities.find(i => i.id == this.identityField.value) ?? this.identities[0];
	}

	private showField(field: Component, button: Button) {
		field.hidden = false;
		button.hidden = true;
		field.focus();
	}

	/**
	 * An empty line to type on, the signature and the quote
	 */
	private initialBody(quote: string): string {
		const account = this.accounts[this.identity().emailAccountId];
		const signature = '<div data-signature="1">' + this.signatureHtml() + '</div>';
		const parts = account?.signatureBelowReply ? [quote, signature] : [signature, quote];
		return this.templateBlock() + parts.filter(p => p).join("");
	}

	/**
	 * The part of the message that the template fills, with the text that the message starts with
	 */
	private templateBlock(): string {
		return templateBlock(this.template?.html ?? null, this.options.html ?? "<p><br></p>");
	}

	private templateElement(): HTMLElement | null {
		return this.bodyField.getEditor().querySelector<HTMLElement>("[data-template]");
	}

	/**
	 * @param templateId Undefined for the default template
	 * @param to The address the message is written to, whose contact fills the template
	 */
	private async fillTemplate(templateId: EntityID | undefined, to: string | undefined): Promise<FilledTemplate | undefined> {
		try {
			return (await fillTemplate(this.identity().id, templateId, to)) ?? undefined;
		} catch (e: any) {
			void Window.error(e.message ?? e);
			return undefined;
		}
	}

	/**
	 * The templates in the menu of the template button, which shows when there are any
	 */
	private async loadTemplates() {
		const list = await templates();
		this.templateMenu.items.clear();
		this.templateMenu.items.add(btn({text: t("No template"), handler: () => void this.chooseTemplate(null)}));
		for (const tpl of list) {
			this.templateMenu.items.add(btn({text: tpl.name, handler: () => void this.chooseTemplate(tpl.id)}));
		}
		this.templateButton.hidden = !list.length;
	}

	/**
	 * Replace the part of the message that the template filled, its attachments and its subject
	 *
	 * @param templateId Null for no template
	 */
	private async chooseTemplate(templateId: EntityID | null) {
		const element = this.templateElement();
		if (element && element.innerHTML !== this.templateHtml && !await Window.confirm(t("Replace the text of the message with the template?"))) {
			return;
		}
		this.toField.addTyped();
		let template: FilledTemplate | undefined;
		if (templateId !== null) {
			template = await this.fillTemplate(templateId, this.toField.addresses()[0]?.email);
			if (!template) {
				return;
			}
		}
		const previous = this.template;
		this.template = template;
		this.subjectField.value = templateSubject(this.subjectField.value as string, previous?.subject, template?.subject ?? "");
		this.attachments = templateAttachments(this.attachments, previous?.attachments.map(a => a.blobId) ?? [], template?.attachments ?? []);
		this.renderAttachments();

		if (element) {
			element.outerHTML = this.templateBlock();
		} else {
			this.bodyField.getEditor().insertAdjacentHTML("afterbegin", this.templateBlock());
		}
		this.templateHtml = this.templateElement()?.innerHTML ?? "";
	}

	private signatureHtml(): string {
		const identity = this.identity();
		if (identity.htmlSignature) {
			// the signature is HTML that someone typed, so it's sanitized like a draft, with its logo from a URL
			return "<br>" + editableHtml(identity.htmlSignature, true);
		}
		return identity.textSignature ? "<br>" + identity.textSignature.htmlEncode().replace(/\n/g, "<br>") : "";
	}

	/**
	 * Replace the signature when another identity is chosen
	 */
	private updateSignature() {
		this.updatePlugins();
		const editor = this.bodyField.getEditor();
		const signature = editor.querySelector("[data-signature]");
		if (signature) {
			signature.innerHTML = this.signatureHtml();
		}
	}

	private async uploadImage(file: File, img: HTMLImageElement) {
		this.imageUrls.push(img.src);
		this.uploads++;
		try {
			const blob = await client.upload(file);
			img.dataset.blobId = blob.id;
			img.dataset.type = blob.type || file.type;
			img.dataset.name = blob.name;
		} catch (e: any) {
			img.remove();
			void Window.error(e.message ?? e);
		} finally {
			this.uploads--;
		}
	}

	private async pickFiles() {
		await this.uploadAttachments(await browser.pickLocalFiles(true));
	}

	/**
	 * Attach files from the device, or from the files of GroupOffice when the user has the files module
	 */
	private attachButton(): Button {
		if (!files.isAvailable()) {
			return btn({icon: "attach_file", title: t("Attach files"), handler: () => void this.pickFiles()});
		}
		return btn({
			icon: "attach_file",
			title: t("Attach files"),
			menu: menu({},
				btn({icon: "upload", text: t("From this device"), handler: () => void this.pickFiles()}),
				btn({icon: "folder", text: t("From GroupOffice"), handler: () => void this.pickGroupOfficeFiles()})
			)
		});
	}

	/**
	 * Attach files of the files module, as blobs. The files facade of GroupOffice picks them, so another files module
	 * can replace the dialog.
	 */
	private async pickGroupOfficeFiles() {
		try {
			for (const blob of await files.pickBlobs()) {
				this.attachments.push({blobId: blob.blobId, type: blob.type || "application/octet-stream", name: blob.name, size: blob.size, disposition: "attachment"});
			}
		} catch (e: any) {
			void Window.error(e.message ?? e);
		}
		this.renderAttachments();
	}

	private async uploadAttachments(files: File[]) {
		this.uploads++;
		this.attachmentList.mask();
		try {
			for (const blob of await client.uploadMultiple(files)) {
				this.attachments.push({blobId: blob.id, type: blob.type || "application/octet-stream", name: blob.name, size: blob.size, disposition: "attachment"});
			}
		} catch (e: any) {
			void Window.error(e.message ?? e);
		} finally {
			this.uploads--;
			this.attachmentList.unmask();
			this.renderAttachments();
		}
	}

	private renderAttachments() {
		this.scheduleAutosave();
		this.attachmentList.items.clear();
		this.attachmentList.hidden = !this.attachments.length;
		for (const attachment of this.attachments) {
			this.attachmentList.items.add(btn({
				icon: "close",
				title: t("Remove"),
				text: (attachment.name || t("Unnamed")) + (attachment.size ? " (" + Format.fileSize(attachment.size) + ")" : ""),
				handler: () => {
					this.attachments = this.attachments.filter(a => a !== attachment);
					this.renderAttachments();
				}
			}));
		}
	}

	/**
	 * @param addTyped Make an address of what is typed in the recipient fields. Not while the user may be typing.
	 */
	private draft(addTyped = true): Draft {
		if (addTyped) {
			for (const field of [this.toField, this.ccField, this.bccField]) {
				field.addTyped();
			}
		}
		const identity = this.identity();
		return {
			from: {name: identity.name || null, email: identity.email},
			to: this.toField.addresses(),
			cc: this.ccField.addresses(),
			bcc: this.bccField.addresses(),
			subject: this.subjectField.value as string,
			html: this.bodyField.value,
			attachments: this.attachments,
			inReplyTo: this.options.inReplyTo ?? null,
			references: this.options.references ?? null,
			forwardedMessageId: this.options.forwardedMessageId ?? null,
			autoLinks: this.autoLinks(),
			priority: this.priority,
			readNotification: this.readNotification
		};
	}

	private autoLinks(): AutoLink[] {
		const value = (this.linkButton.createLinkField.value ?? []) as {entityName: string, entityId: EntityID}[];
		return value.map(v => ({entity: v.entityName, entityId: String(v.entityId)}));
	}

	/**
	 * What the user can change, to see whether there is something to save
	 */
	private state(): string {
		return JSON.stringify([this.identityField.value, this.toField.value, this.ccField.value, this.bccField.value,
			this.subjectField.value, this.bodyField.value, this.attachments.map(a => a.blobId), this.autoLinks(),
			this.priority, this.readNotification]);
	}

	/**
	 * The drafts and sent mailboxes of the account of the identity
	 */
	private async mailboxes(): Promise<{drafts?: Mailbox, sent?: Mailbox}> {
		const ids = (await mailboxDS.query({filter: {emailAccountId: this.identity().emailAccountId}} as any)).ids;
		const list = (await mailboxDS.get(ids)).list;
		return {drafts: list.find(m => m.role === "drafts"), sent: list.find(m => m.role === "sent")};
	}

	private async checkUploads(): Promise<boolean> {
		if (this.uploads > 0) {
			void Window.alert(t("Wait until the files are uploaded."));
			return false;
		}
		return true;
	}

	/**
	 * Save the message as a draft
	 */
	private async save() {
		if (!await this.checkUploads()) {
			return;
		}
		clearTimeout(this.autosaveTimer);
		await this.saving;
		this.mask();
		try {
			if (await this.saveDraft(true)) {
				Notifier.notify({text: t("The draft is saved."), category: "status", variant: "success"});
			}
		} finally {
			this.unmask();
		}
	}

	/**
	 * Save the draft a while after the user changed something: {@link AUTOSAVE_DELAY} after the last change, and at
	 * least every {@link AUTOSAVE_MAX_DELAY} while the user keeps typing
	 */
	private scheduleAutosave() {
		if (this.sending || this.discard || !this.rendered) {
			return;
		}
		clearTimeout(this.autosaveTimer);
		if (this.state() === this.savedState) {
			this.changedSince = undefined;
			return;
		}
		this.changedSince ??= Date.now();
		const delay = Math.max(0, Math.min(AUTOSAVE_DELAY, this.changedSince + AUTOSAVE_MAX_DELAY - Date.now()));
		this.autosaveTimer = setTimeout(() => void this.autosave(), delay);
	}

	private async autosave() {
		if (this.sending || this.discard || this.saving) {
			return;
		}
		// later, when the uploads are done
		if (this.uploads > 0) {
			this.scheduleAutosave();
			return;
		}
		if (this.state() === this.savedState) {
			return;
		}
		if (await this.saveDraft(false)) {
			this.autosaveStatus.text = t("Saved") + " " + Format.time(new Date());
		}
		// changes made while saving
		this.scheduleAutosave();
	}

	/**
	 * Save the draft, replacing the previous one
	 *
	 * @param byUser The user clicked save: errors are shown. An automatic save only logs them and tries again later.
	 * @return Whether it was saved
	 */
	private saveDraft(byUser: boolean): Promise<boolean> {
		const saving = (async () => {
			try {
				const {drafts} = await this.mailboxes();
				if (!drafts) {
					if (byUser) {
						void Window.error(t("The account has no mailbox for drafts."));
					}
					return false;
				}
				const state = this.state();
				const response = await client.jmap("Email/set", {create: {draft: draftProperties(this.draft(byUser), drafts.id)}});
				const error = response.notCreated?.draft;
				if (error) {
					throw error;
				}
				if (this.sending) {
					// sending replaces the draft itself: this one goes
					await client.jmap("Email/set", {destroy: [response.created.draft.id]});
					return false;
				}
				await this.replaceDraft(response.created.draft.id);
				this.savedState = state;
				this.changedSince = undefined;
				return true;
			} catch (e: any) {
				if (byUser) {
					void Window.error(e.description ?? e.message ?? e);
				} else {
					console.error(e);
				}
				return false;
			}
		})();
		this.saving = saving;
		void saving.then(() => {
			if (this.saving === saving) {
				this.saving = undefined;
			}
		});
		return saving;
	}

	/**
	 * Delete the previous draft, now that a new one is made
	 */
	private async replaceDraft(newId?: EntityID) {
		const previous = this.draftId;
		this.draftId = newId;
		if (previous && previous != newId) {
			try {
				await client.jmap("Email/set", {destroy: [previous]});
			} catch (e) {
				// the previous draft stays, which loses nothing
				console.error(e);
			}
		}
		void emailDS.updateFromServer();
	}

	/**
	 * Make the draft and send it, in one request
	 */
	private async send() {
		if (!await this.checkUploads()) {
			return;
		}
		const draft = this.draft();
		if (!draft.to.length && !draft.cc.length && !draft.bcc.length) {
			void Window.error(t("Add a recipient."));
			return;
		}
		if (!draft.subject.trim() && !await Window.confirm(t("Send the message without a subject?"))) {
			return;
		}
		for (const plugin of this.plugins) {
			if (plugin.beforeSend && !await plugin.beforeSend({to: draft.to, cc: draft.cc, bcc: draft.bcc}, this.identity())) {
				return;
			}
		}

		// an automatic save that runs now finishes first, so that its draft is replaced by the one that is sent
		clearTimeout(this.autosaveTimer);
		this.sending = true;
		await this.saving;

		const identity = this.identity();
		const account = this.accounts[identity.emailAccountId];
		const {drafts, sent} = await this.mailboxes();
		const draftMailbox = drafts ?? sent;
		if (!draftMailbox) {
			this.sending = false;
			void Window.error(t("The account has no mailbox for drafts or sent messages."));
			return;
		}
		// like the old e-mail module, ignoreSentFolder keeps a reply with the message it answers, not a forward
		const original = this.options.original;
		const copy = sentCopyMailbox(account, sent?.id, original?.keyword === "$answered" ? original.mailboxId : undefined);

		const submission = submissionArguments(identity.id, draftMailbox.id, copy);
		for (const plugin of this.plugins) {
			Object.assign(submission.create.send, plugin.submissionProperties?.() ?? {});
		}

		this.mask();
		let sendAgain = false;
		try {
			// no await in between: both calls go in one request, so the submission can refer to the new draft
			const [created, submitted] = await Promise.all([
				client.jmap("Email/set", {create: {draft: draftProperties(draft, draftMailbox.id)}}),
				client.jmap("EmailSubmission/set", submission)
			]);
			const createError = created.notCreated?.draft;
			if (createError) {
				void Window.error(createError.description ?? createError.type);
				return;
			}
			// the new draft replaces the previous one, also when sending failed: it has the latest changes
			await this.replaceDraft(created.created.draft.id);
			const sendError = submitted.notCreated?.send;
			if (sendError) {
				this.savedState = this.state();
				this.unmask();
				for (const plugin of this.plugins) {
					const handled = await plugin.onSendError?.(sendError, identity);
					if (handled !== undefined) {
						sendAgain = handled;
						return;
					}
				}
				void Window.error(sendError.description ?? sendError.type);
				return;
			}
			this.draftId = undefined;
			await this.checkSentCopy(created.created.draft.id, draftMailbox.id, copy);
			await this.markOriginal();
			this.discard = true;
			this.close();
			Notifier.notify({text: t("The message is sent."), category: "status", variant: "success"});
			void offerUnknownRecipients([...draft.to, ...draft.cc, ...draft.bcc], this.identities.map(i => i.email));
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
			// not sent: the user goes on writing
			if (!this.discard) {
				this.sending = false;
			}
		}
		if (sendAgain) {
			await this.send();
		}
	}

	/**
	 * Make sure the sent draft became the sent copy
	 *
	 * The server does that after sending, in an Email/set response with the call ID of the submission, which the client
	 * drops as it already has a response for that ID. So when it failed, the sent message would stay in the drafts
	 * mailbox as a draft, and the user could send it again. This does it once more and tells the user when that fails.
	 */
	private async checkSentCopy(emailId: EntityID, draftMailboxId: EntityID, copyMailboxId: EntityID | null) {
		try {
			const email = (await client.jmap("Email/get", {ids: [emailId], properties: ["keywords"]})).list[0];
			if (!email || !email.keywords?.["$draft"]) {
				return;
			}
			const response = await client.jmap("Email/set", copyMailboxId === null ?
				{destroy: [emailId]} :
				{update: {[emailId]: sentCopyPatch(draftMailboxId, copyMailboxId)}});
			const error = response.notDestroyed?.[emailId] ?? response.notUpdated?.[emailId];
			if (error) {
				throw new Error(error.description ?? error.type);
			}
		} catch (e: any) {
			console.error(e);
			void Window.error(t("The message is sent, but it is still in the drafts mailbox as a draft. Delete it there, so that it isn't sent again."));
		}
	}

	/**
	 * Mark the message that this one answers or forwards
	 */
	private async markOriginal() {
		const original = this.options.original;
		if (!original) {
			return;
		}
		try {
			await client.jmap("Email/set", {update: {[original.emailId]: {["keywords/" + original.keyword]: true}}});
		} catch (e) {
			// only a keyword, the message is sent
			console.error(e);
		}
	}
}
