import {
	btn,
	CardMenu,
	checkbox,
	CheckboxField,
	comp,
	Component,
	containerfield,
	ContainerField,
	EntityID,
	fieldset,
	Fieldset,
	NumberField,
	numberfield,
	select,
	SelectField,
	t,
	textarea,
	textfield,
	TextField,
	Window
} from "@intermesh/goui";
import {AclLevel, client, FormWindow, modules, principalcombo} from "@intermesh/groupoffice-core";
import {EmailAccount, emailAccountDS, Identity, identityDS, Mailbox, MailEncryption} from "./Index.js";
import {templates} from "./templates.js";

/**
 * The result of EmailAccount/detect: the settings of an address, in the properties of EmailAccount
 */
interface Detected {
	found: boolean,
	source?: "autoconfig" | "dns" | "guess",
	host?: string,
	port?: number,
	imapEncryption?: MailEncryption,
	username?: string,
	smtpHost?: string | null,
	smtpPort?: number | null,
	smtpEncryption?: MailEncryption,
	smtpUsername?: string | null,
	/** "ok", "refused", "failed" when the server couldn't be reached, or null when no login was tried */
	imapLogin?: string | null,
	imapError?: string | null,
	smtpLogin?: string | null,
	smtpError?: string | null
}

/** The default port of each encryption */
const IMAP_PORTS: Record<string, number> = {ssl: 993, tls: 143, "": 143};
const SMTP_PORTS: Record<string, number> = {ssl: 465, tls: 587, "": 25};

/** The fields of the server settings, which the login depends on */
const SERVER_FIELDS = ["host", "port", "imapEncryption", "imapAllowSelfSigned", "username", "password", "smtpHost",
	"smtpPort", "smtpEncryption", "smtpAllowSelfSigned", "smtpUsername", "smtpPassword", "forceSmtpLogin"];

/** The value of the template select for the default template of the user, and for no template */
const DEFAULT_TEMPLATE = "default", NO_TEMPLATE = "none";

/**
 * The settings of an e-mail account, or a new account
 *
 * A new account starts with the name, address and password. The server looks up the settings of the address and logs
 * in with them, see EmailAccount/detect. When that works the account is created right away, otherwise the user checks
 * the server settings first. The default identity of the account, its name, address and signature, is edited here too,
 * like in the old module.
 *
 * Only users with the "Change accounts" right create accounts and change the server settings; the other fields need
 * write permission and the permissions need manage permission on the account.
 */
export class AccountWindow extends FormWindow<EmailAccount> {
	private readonly mayChangeServer: boolean;
	/** A new account first asks for the address and password only */
	private step: "address" | "settings";
	private readonly notice: Component;
	private readonly identityField: ContainerField;
	private readonly optionsFieldset: Fieldset;
	private readonly templateField: SelectField;
	private readonly passwordField: TextField;
	private readonly smtpAuthField: CheckboxField;
	private readonly sameLoginField: CheckboxField;
	private readonly smtpUsernameField: TextField;
	private readonly smtpPasswordField: TextField;
	private readonly serverCards: Component[];
	private manualButton?: Component;
	private extrasLoaded = false;
	/** The default identity of the account */
	private identity?: Identity;
	private loadedTemplate = DEFAULT_TEMPLATE;

	/**
	 * @param account The account to edit, or undefined for a new one
	 * @param mailboxes The mailboxes of the account, for the mailboxes of the roles
	 */
	constructor(private readonly account?: EmailAccount, private readonly mailboxes: Mailbox[] = []) {
		super("EmailAccount");
		this.title = account ? t("Account settings") + ": " + account.username : t("Add account");
		// the five tabs fit, also with longer translations like "Toegangsrechten"
		this.width = 700;
		this.height = 680;
		this.step = account ? "settings" : "address";
		this.mayChangeServer = modules.isAvailable("community", "email", undefined, "mayChangeAccounts");
		const readOnly = !this.mayChangeServer;
		const isNew = !account;

		// the password of a new account is asked first, the one of an account with the other IMAP settings
		this.passwordField = textfield({
			name: "password",
			type: "password",
			label: t("Password"),
			autocomplete: "new-password",
			required: isNew,
			readOnly,
			// GOUI shows undefined as text
			placeholder: isNew ? "" : t("Unchanged")
		});

		this.generalTab.items.add(
			this.notice = comp({cls: "pad", hidden: true}),
			fieldset({},
				// not an account property: the default identity, saved by this window
				this.identityField = containerfield({name: "identity", cls: "flow"},
					textfield({name: "name", label: t("Name"), required: true}),
					textfield({name: "email", type: "email", label: t("E-mail"), required: true}),
					textarea({name: "textSignature", label: t("Signature"), autoHeight: true, hidden: isNew})
				),
				isNew ? this.passwordField : comp(),
				principalcombo({entity: "User", name: "userId", label: t("User"), hidden: isNew || !this.mayChangeServer})
			),
			this.optionsFieldset = fieldset({legend: t("Options"), hidden: isNew},
				this.templateField = select({
					label: t("E-mail template"),
					options: [{value: DEFAULT_TEMPLATE, name: t("Default of the user")}, {value: NO_TEMPLATE, name: t("None")}],
					value: DEFAULT_TEMPLATE
				}),
				checkbox({name: "saveSent", type: "switch", label: t("Save sent messages in the sent mailbox"), value: true}),
				checkbox({name: "ignoreSentFolder", type: "switch", label: t("Save a sent reply in the mailbox of the message it replies to")}),
				checkbox({name: "doNotMarkAsRead", type: "switch", label: t("Don't mark messages as read when they're opened")}),
				checkbox({name: "signatureBelowReply", type: "switch", label: t("Put the signature below the quoted message")}),
				checkbox({name: "fullReplyHeaders", type: "switch", label: t("Quote all headers in replies")})
			)
		);

		const incoming = comp({cls: "scroll fit", title: t("Incoming mail")},
			fieldset({},
				textfield({name: "host", label: t("IMAP server"), required: true, readOnly}),
				comp({cls: "hbox gap"},
					this.encryptionField("imapEncryption", "port", IMAP_PORTS, readOnly),
					numberfield({name: "port", label: t("Port"), decimals: 0, min: 1, max: 65535, required: true, readOnly, value: 993, width: 120})
				),
				checkbox({name: "imapAllowSelfSigned", label: t("Accept an invalid certificate"), readOnly}),
				textfield({name: "username", label: t("Username"), required: true, readOnly, autocomplete: "off"}),
				isNew ? comp() : this.passwordField
			)
		);

		const outgoing = comp({cls: "scroll fit", title: t("Outgoing mail")},
			fieldset({},
				textfield({name: "smtpHost", label: t("SMTP server"), required: true, readOnly}),
				comp({cls: "hbox gap"},
					this.encryptionField("smtpEncryption", "smtpPort", SMTP_PORTS, readOnly),
					numberfield({name: "smtpPort", label: t("Port"), decimals: 0, min: 1, max: 65535, required: true, readOnly, value: 587, width: 120})
				),
				checkbox({name: "smtpAllowSelfSigned", label: t("Accept an invalid certificate"), readOnly}),
				// not an account property: without a login the user name is null
				this.smtpAuthField = checkbox({
					type: "switch",
					label: t("The server needs a login"),
					value: true,
					readOnly,
					listeners: {change: () => this.updateSmtpAuth()}
				}),
				// "Use IMAP credentials" in the old module
				this.sameLoginField = checkbox({
					name: "forceSmtpLogin",
					type: "switch",
					label: t("Use the login of the incoming mail"),
					value: isNew,
					readOnly,
					listeners: {change: () => this.updateSmtpAuth()}
				}),
				this.smtpUsernameField = textfield({name: "smtpUsername", label: t("Username"), readOnly, autocomplete: "off"}),
				this.smtpPasswordField = textfield({
					name: "smtpPassword",
					type: "password",
					label: t("Password"),
					autocomplete: "new-password",
					readOnly,
					placeholder: isNew ? t("The password of the account") : t("Unchanged")
				})
			)
		);

		this.serverCards = [incoming, outgoing];
		this.updateSmtpAuth();

		if (!isNew) {
			// the mailboxes with a role are found on the server; the account remembers them for the old module too
			const mailboxOptions = this.mailboxes
				.slice()
				.sort((a, b) => a.imapName.localeCompare(b.imapName))
				.map(m => ({value: m.imapName, name: m.imapName}));
			const roleSelect = (name: string, label: string, nullable: boolean) => select({
				name,
				label,
				options: (nullable ? [{value: null, name: t("None")}] : []).concat(mailboxOptions as any)
			});

			this.serverCards.push(comp({cls: "scroll fit", title: t("Mailboxes")},
				fieldset({},
					roleSelect("sentMailbox", t("Sent messages"), true),
					roleSelect("draftsMailbox", t("Drafts"), true),
					roleSelect("trashMailbox", t("Trash"), false),
					roleSelect("spamMailbox", t("Spam"), false)
				),
				fieldset({legend: t("Advanced")},
					textfield({name: "mailboxRoot", label: t("Root mailbox"), hint: t("The IMAP namespace of the mailboxes, eg. \"INBOX.\""), readOnly}),
					numberfield({name: "sievePort", label: t("Port of the filters (ManageSieve)"), decimals: 0, min: 1, max: 65535, readOnly}),
					checkbox({name: "sieveUseTls", label: t("Use STARTTLS for the filters"), readOnly})
				)
			));
			this.cards.items.add(...this.serverCards);

			if (account.permissionLevel >= AclLevel.MANAGE) {
				this.addSharePanel();
				this.bbar.items.insert(0, btn({icon: "delete", text: t("Delete"), handler: () => void this.deleteAccount()}));
			}
		} else {
			this.submitBtn.text = t("Continue");
			this.bbar.items.insert(0, this.manualButton = btn({
				text: t("Set up manually"),
				handler: () => this.showSettings(undefined)
			}));
		}

		// the API's null means no encryption, which the selects have as ""
		this.form.on("beforeload", ({data}) => {
			const d = data as any;
			d.imapEncryption ??= "";
			d.smtpEncryption ??= "";
		});
		this.form.on("load", ({data}) => {
			this.smtpAuthField.value = !!data.smtpUsername || !!data.forceSmtpLogin;
			this.smtpAuthField.trackReset();
			this.updateSmtpAuth();
		});
		this.on("ready", () => void this.loadExtras());

		const save = this.form.handler!;
		this.form.handler = async (form) => {
			if (isNew) {
				return this.step === "address" ? this.detect() : this.create(true);
			}
			if (this.serverSettingsModified() && !await this.verifyLogin()) {
				return;
			}
			await this.saveIdentity();
			return save(form);
		};
		// an update sends the changed fields only, without the ones this window saves itself
		this.form.on("beforesave", ({data}) => {
			this.cleanValues(data as Record<string, any>);
		});
	}

	/**
	 * A select of the encryption that changes a default port to the default of the new encryption
	 */
	private encryptionField(name: string, portName: string, ports: Record<string, number>, readOnly: boolean): SelectField {
		return select({
			name,
			label: t("Encryption"),
			flex: 1,
			readOnly,
			value: "ssl",
			options: [
				{value: "ssl", name: "SSL/TLS"},
				{value: "tls", name: "STARTTLS"},
				{value: "", name: t("None")}
			],
			listeners: {
				change: ({newValue, oldValue}) => {
					const port = this.form.findField<NumberField>(portName)!;
					if (port.value === ports[oldValue as string]) {
						port.value = ports[newValue as string];
					}
				}
			}
		});
	}

	/**
	 * The SMTP login fields: hidden without a login and when the login of the incoming mail is used. Disabled fields
	 * aren't saved.
	 */
	private updateSmtpAuth() {
		const auth = !!this.smtpAuthField.value;
		const own = auth && !this.sameLoginField.value;
		this.sameLoginField.hidden = !auth;
		this.smtpUsernameField.hidden = this.smtpPasswordField.hidden = !own;
		this.smtpUsernameField.disabled = this.smtpPasswordField.disabled = !own;
		this.smtpUsernameField.required = own;
	}

	/**
	 * Whether the user changed a setting that the login depends on
	 */
	private serverSettingsModified(): boolean {
		return this.mayChangeServer && (this.smtpAuthField.isModified() || this.form.findFields().some(f => f.name && SERVER_FIELDS.includes(f.name) && f.isModified()));
	}

	/**
	 * Log in to the servers with the settings of the form before saving, see EmailAccount/verify
	 *
	 * @return Whether to save: the logins worked, or the user wants to save anyway
	 */
	private async verifyLogin(): Promise<boolean> {
		const v = this.form.value as Record<string, any>;
		const auth = !!this.smtpAuthField.value, same = auth && !!this.sameLoginField.value;
		const password = (this.passwordField.value as string) || undefined;
		const params = {
			id: this.account?.id,
			host: v.host,
			port: v.port,
			imapEncryption: v.imapEncryption,
			imapAllowSelfSigned: v.imapAllowSelfSigned,
			username: v.username,
			password,
			smtpHost: v.smtpHost,
			smtpPort: v.smtpPort,
			smtpEncryption: v.smtpEncryption,
			smtpAllowSelfSigned: v.smtpAllowSelfSigned,
			smtpUsername: auth && !same ? this.smtpUsernameField.value : null,
			// a new account sends with its password when no other is given, see create()
			smtpPassword: auth && !same ? ((this.smtpPasswordField.value as string) || (this.account ? undefined : password)) : undefined,
			forceSmtpLogin: same
		};

		let result: {imapLogin: string | null, imapError: string | null, smtpLogin: string | null, smtpError: string | null};
		try {
			this.mask();
			result = await client.jmap("EmailAccount/verify", params);
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
			return false;
		} finally {
			this.unmask();
		}

		const problems: string[] = [];
		if (result.imapLogin === "refused") {
			problems.push(t("The incoming mail server refused the login.") + this.reason(result.imapError));
		} else if (result.imapLogin === "failed") {
			problems.push(t("The incoming mail server could not be reached.") + this.reason(result.imapError));
		}
		if (result.smtpLogin === "refused") {
			problems.push(t("The SMTP server refused the login.") + this.reason(result.smtpError));
		} else if (result.smtpLogin === "failed") {
			problems.push(t("The SMTP server could not be reached.") + this.reason(result.smtpError));
		}
		if (!problems.length) {
			return true;
		}
		return Window.confirm(problems.map(p => p.htmlEncode()).join("<br><br>") + "<br><br>" + t("Do you want to save the settings anyway?"), t("Login failed"));
	}

	/**
	 * The templates for the select, and the default identity of an account
	 */
	private async loadExtras() {
		// ready fires again when the form loads
		if (this.extrasLoaded) {
			return;
		}
		this.extrasLoaded = true;
		try {
			const list = await templates();
			this.templateField.options = this.templateField.options.concat(list.map(tpl => ({value: tpl.id, name: tpl.name})));
			if (this.account) {
				const account = await emailAccountDS.single(this.account.id);
				this.loadedTemplate = account.template === null ? DEFAULT_TEMPLATE : (account.template.templateId ?? NO_TEMPLATE);
				this.templateField.value = this.loadedTemplate;
				this.templateField.trackReset();

				const ids = (await identityDS.query({filter: {emailAccountId: this.account.id}} as any)).ids;
				this.identity = (await identityDS.get(ids)).list.find(i => i.isDefault);
				if (this.identity) {
					this.identityField.value = {
						name: this.identity.name,
						email: this.identity.email,
						textSignature: this.identity.textSignature
					};
				}
				this.identityField.trackReset();
			}
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		}
	}

	/**
	 * Leave out what isn't a property of the account or isn't changed: the identity, the SMTP login switch and empty
	 * passwords, and add the template
	 */
	private cleanValues(data: Record<string, any>) {
		delete data.identity;
		for (const name of ["password", "smtpPassword"]) {
			if (data[name] === "") {
				delete data[name];
			}
		}
		// a server setting: only when the switch changed, as users without the right may not send it
		if (!this.smtpAuthField.value && (!this.account || this.smtpAuthField.isModified())) {
			data.smtpUsername = null;
			data.smtpPassword = "";
			data.forceSmtpLogin = false;
		}
		for (const name of ["imapEncryption", "smtpEncryption"]) {
			if (data[name] === "") {
				data[name] = null;
			}
		}
		if (this.templateField.value !== this.loadedTemplate) {
			const tpl = this.templateField.value as string;
			data.template = tpl === DEFAULT_TEMPLATE ? null : {templateId: tpl === NO_TEMPLATE ? null : tpl};
		}
	}

	/**
	 * Look up the settings of the address. When the server logs in with them, the account is created right away.
	 */
	private async detect() {
		const identity = this.identityField.value as {email: string};
		const password = this.passwordField.value as string;
		let detected: Detected;
		try {
			this.mask();
			detected = await client.jmap("EmailAccount/detect", {email: identity.email.trim(), password});
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
			return;
		} finally {
			this.unmask();
		}

		const loggedIn = detected.found && detected.imapLogin === "ok" && !!detected.smtpHost
			&& (detected.smtpLogin === "ok" || (detected.smtpUsername === null && detected.smtpLogin !== "failed"));

		this.showSettings(detected);
		if (loggedIn) {
			// the logins were checked already
			await this.create(false);
		}
	}

	/**
	 * Show the server settings of a new account, filled with what was detected
	 */
	private showSettings(detected: Detected | undefined) {
		if (this.step === "address") {
			this.step = "settings";
			this.cards.items.add(...this.serverCards);
			this.form.findChildByType(CardMenu)!.hidden = false;
			this.optionsFieldset.hidden = false;
			this.submitBtn.text = t("Save");
			this.manualButton!.hidden = true;
		}

		const email = (this.identityField.value as {email: string}).email.trim();
		if (!detected?.found) {
			if (detected) {
				this.showNotice(t("The settings of this address weren't found. Enter the settings of the mail server."), true);
			}
			const username = this.form.findField("username")!;
			if (email && !username.value) {
				username.value = email;
				this.smtpUsernameField.value = email;
			}
			this.cards.items.get(1)!.show();
			return;
		}

		this.form.patch({
			host: detected.host,
			port: detected.port,
			imapEncryption: detected.imapEncryption ?? "",
			username: detected.username,
			smtpHost: detected.smtpHost ?? "",
			smtpPort: detected.smtpPort ?? 587,
			smtpEncryption: detected.smtpEncryption ?? "",
			smtpUsername: detected.smtpUsername ?? "",
			// usually the SMTP server takes the login of the IMAP server
			forceSmtpLogin: detected.smtpUsername === detected.username
		} as any);
		this.smtpAuthField.value = detected.smtpUsername !== null || !detected.smtpHost;
		this.updateSmtpAuth();

		if (detected.imapLogin === "refused") {
			this.showNotice(t("The mail server refused the password. Check the password and the username.") + this.reason(detected.imapError), true);
			this.cards.items.get(1)!.show();
		} else if (detected.imapLogin === "failed") {
			this.showNotice(t("The mail server could not be reached.") + this.reason(detected.imapError), true);
			this.cards.items.get(1)!.show();
		} else if (!detected.smtpHost) {
			this.showNotice(t("The incoming mail server was found, but the outgoing one wasn't. Enter the SMTP server."), true);
			this.cards.items.get(2)!.show();
		} else if (detected.smtpLogin === "refused" || detected.smtpLogin === "failed") {
			this.showNotice(t("The SMTP server refused the login. Check the outgoing mail settings.") + this.reason(detected.smtpError), true);
			this.cards.items.get(2)!.show();
		} else {
			this.showNotice(t("The settings of the mail server were found."), false);
		}
	}

	private reason(error: string | null | undefined): string {
		return error ? " (" + error + ")" : "";
	}

	private showNotice(text: string, warning: boolean) {
		this.notice.text = text;
		this.notice.el.classList.toggle("email-account-warning", warning);
		this.notice.hidden = false;
		// on the first card
		this.cards.items.get(0)!.show();
	}

	/**
	 * Create the account and its default identity in one request: the identity refers to the account with its creation
	 * id
	 */
	private async create(verify: boolean) {
		if (!this.form.isValid()) {
			// the invalid field is shown when the user saves
			return;
		}
		if (verify && !await this.verifyLogin()) {
			return;
		}
		const values = this.form.value as Record<string, any>;
		const identity = values.identity as {name: string, email: string};
		this.cleanValues(values);
		if (this.smtpAuthField.value && !values.forceSmtpLogin && !values.smtpPassword) {
			values.smtpPassword = values.password;
		}

		try {
			this.mask();
			const [accounts, identities] = await Promise.all([
				client.jmap("EmailAccount/set", {create: {account: values}}),
				client.jmap("Identity/set", {create: {identity: {emailAccountId: "#account", name: identity.name.trim(), email: identity.email.trim()}}})
			]);
			if (!accounts.created?.account) {
				const error = accounts.notCreated?.account;
				throw error?.validationErrors ? Object.values(error.validationErrors).map((v: any) => v.description).join("\n") : (error?.description ?? error?.type);
			}
			if (!identities.created?.identity) {
				const error = identities.notCreated?.identity;
				void Window.error(t("The account was created, but its identity wasn't") + ": " + (error?.description ?? error?.type ?? ""));
			}
			// the tree shows the account; its mailboxes come with the first sync
			void emailAccountDS.updateFromServer();
			this.internalClose();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
		}
	}

	/**
	 * Save the default identity when its name, address or signature changed
	 */
	private async saveIdentity() {
		if (!this.identity || !this.identityField.isModified()) {
			return;
		}
		const value = this.identityField.value as {name: string, email: string, textSignature: string};
		const changes: Partial<Identity> = {};
		if (value.name !== this.identity.name) changes.name = value.name.trim();
		if (value.email !== this.identity.email) changes.email = value.email.trim();
		if (value.textSignature !== this.identity.textSignature) changes.textSignature = value.textSignature;
		await identityDS.update(this.identity.id, changes);
	}

	private async deleteAccount() {
		if (!await Window.confirm(t("Delete the account {account}? The messages stay on the mail server.").replace("{account}", this.account!.username))) {
			return;
		}
		try {
			this.mask();
			await emailAccountDS.destroy(this.account!.id);
			this.internalClose();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
		}
	}
}

/**
 * Open the settings of an account
 *
 * @param mailboxes The mailboxes of the account, for the mailboxes of the roles
 */
export function showAccount(account: EmailAccount, mailboxes: Mailbox[]): AccountWindow {
	const win = new AccountWindow(account, mailboxes);
	win.show();
	void win.load(account.id as EntityID);
	return win;
}

/**
 * Add an account, for users with the "Change accounts" right
 */
export function addAccount(): AccountWindow {
	const win = new AccountWindow();
	win.show();
	return win;
}
