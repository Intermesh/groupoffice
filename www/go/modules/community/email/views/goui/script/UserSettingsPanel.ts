import {
	btn,
	checkbox,
	comp,
	containerfield,
	datasourceform,
	DataSourceForm,
	EntityID,
	fieldset,
	select,
	Notifier,
	SelectField
} from "@intermesh/goui";
import {t} from "./translate.js";
import {AclLevel, AppSettingsPanel, EmailTemplatePanel, emailTemplateDS, main, modules, User, userDS} from "@intermesh/groupoffice-core";
import {accountTemplate, accountTemplateChoice, USER_DEFAULT_TEMPLATE} from "./compose.js";
import {EmailAccount, emailAccountDS} from "./Index.js";
import {templates} from "./templates.js";

/**
 * The e-mail settings of a user: which program writes e-mail that other modules start (in the property mailSettings),
 * the e-mail templates and the template of new messages, of the user and of each account they may change
 */
export class UserSettingsPanel extends AppSettingsPanel {
	private readonly form: DataSourceForm<User>;
	private readonly clientField: SelectField;
	private readonly templateField: SelectField;
	private readonly accountFields: ReturnType<typeof comp>;
	/** The template select of each account, by account ID */
	private accountSelects: Record<string, {field: SelectField, choice: EntityID | null}> = {};

	constructor() {
		super();

		this.title = t("Mail");
		this.icon = "mail";

		this.items.add(
			this.form = datasourceform({dataSource: userDS},
				containerfield({name: "mailSettings"},
					fieldset({cls: "vbox gap"},
						this.clientField = select({
							name: "mailClient",
							label: t("Write e-mail with"),
							hint: t("For an e-mail that you start elsewhere, like a click on an address or sending a file. Your mail is only synced to the Mail module when you choose it."),
							options: []
						}),
						comp({cls: "hbox gap"},
							btn({
								icon: "link",
								text: t("Open mailto links with GroupOffice"),
								handler: () => {
									if (!main.registerMailtoHandler()) {
										Notifier.error(t("Your browser doesn't allow this."));
									}
								}
							})
						),
						this.templateField = select({
							name: "defaultTemplateId",
							label: t("Default template"),
							hint: t("For a new message, a reply and a forward, unless the account has a template of its own."),
							options: []
						}),
						checkbox({
							type: "switch",
							name: "notifyNewMail",
							label: t("Show a notification of new mail"),
							hint: t("Also on the desktop. The sound of new mail plays without it, unless you muted it in your settings.")
						}),
						checkbox({
							type: "switch",
							name: "askUnknownRecipients",
							label: t("Offer to add unknown recipients to the address book"),
							hint: t("After sending a message to addresses that aren't in your address book.")
						})
					)
				)
			),
			fieldset({legend: t("Templates")},
				new EmailTemplatePanel(undefined, {package: "community", name: "email"}, {
					language: false,
					subjectRequired: false,
					permissions: true,
					bodyHint: t("Use {body} for the place of the text of the message, and tags like {contact:firstName} for the contact it's written to.")
				})
			),
			this.accountFields = comp({})
		);

		// a template that's added, changed or deleted is a choice for the defaults too
		emailTemplateDS.on("change", () => void this.loadTemplateChoices());
	}

	async save() {
		for (const [accountId, {field, choice}] of Object.entries(this.accountSelects)) {
			const value = field.value as EntityID | null;
			if (value !== choice) {
				await emailAccountDS.update(accountId, {template: accountTemplate(value)} as Partial<EmailAccount>);
			}
		}
		return this.form.submit();
	}

	async load(user: User) {
		const options = [
			{value: "email", name: t("The Mail module", "community", "email")},
			{value: "desktop", name: t("The mail program of your computer", "community", "email")}
		];
		const legacy = modules.isAvailable("legacy", "email");
		if (legacy || user.mailSettings?.mailClient === "legacy") {
			options.unshift({value: "legacy", name: t("The E-mail module", "community", "email")});
		}
		this.clientField.options = options;
		this.form.currentId = user.id;

		await this.loadAccounts();
		await this.loadTemplateChoices();
		this.form.value = user;
	}

	/**
	 * A template select for each account that the user may change
	 */
	private async loadAccounts() {
		const ids = (await emailAccountDS.query({})).ids;
		const accounts = (await emailAccountDS.get(ids)).list.filter(a => a.permissionLevel >= AclLevel.WRITE);
		this.accountFields.items.clear();
		this.accountSelects = {};
		if (!accounts.length) {
			return;
		}
		const set = fieldset({
			legend: t("Templates of accounts", "community", "email"),
			cls: "vbox gap"
		});
		for (const account of accounts) {
			const field = select({label: account.username, options: []});
			const choice = accountTemplateChoice(account.template);
			this.accountSelects[account.id] = {field, choice};
			set.items.add(field);
		}
		this.accountFields.items.add(set);
	}

	/**
	 * The templates in the selects of the default templates
	 */
	private async loadTemplateChoices() {
		const list = (await templates()).map(tpl => ({value: tpl.id as EntityID | null, name: tpl.name}));
		const userValue = this.templateField.value;
		this.templateField.options = [{value: null, name: t("None", "community", "email")}, ...list];
		this.templateField.value = userValue;

		for (const {field, choice} of Object.values(this.accountSelects)) {
			const value = field.rendered ? field.value as EntityID | null : choice;
			const accountOptions = [
				{value: USER_DEFAULT_TEMPLATE as EntityID | null, name: t("Your default template", "community", "email")},
				{value: null, name: t("No template", "community", "email")},
				...list
			];
			if (value !== null && !accountOptions.some(o => o.value === value)) {
				// set by another user, who can see the template
				accountOptions.push({value, name: t("A template that you can't see", "community", "email")});
			}
			field.options = accountOptions;
			field.value = value;
		}
	}
}
