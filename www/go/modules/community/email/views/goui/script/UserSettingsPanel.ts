import {
	btn,
	column,
	comp,
	containerfield,
	datasourceform,
	DataSourceForm,
	datasourcestore,
	EntityID,
	fieldset,
	menu,
	menucolumn,
	select,
	SelectField,
	t,
	table,
	Table,
	tbar
} from "@intermesh/goui";
import {AclLevel, AppSettingsPanel, emailTemplateDS, modules, User, userDS} from "@intermesh/groupoffice-core";
import {accountTemplate, accountTemplateChoice, USER_DEFAULT_TEMPLATE} from "./compose.js";
import {EmailAccount, emailAccountDS} from "./Index.js";
import {TemplateDialog} from "./TemplateDialog.js";
import {templates} from "./templates.js";

/**
 * The permission level of the user on a template, which the type of core leaves out
 */
function permissionLevel(template: object): number {
	return (template as {permissionLevel?: number}).permissionLevel ?? 0;
}

/**
 * The e-mail settings of a user: which program writes e-mail that other modules start (in the property mailSettings),
 * the e-mail templates and the template of new messages, of the user and of each account they may change
 */
export class UserSettingsPanel extends AppSettingsPanel {
	private readonly form: DataSourceForm<User>;
	private readonly clientField: SelectField;
	private readonly templateField: SelectField;
	private readonly templateTable: Table;
	private readonly accountFields: ReturnType<typeof comp>;
	/** The template select of each account, by account ID */
	private accountSelects: Record<string, {field: SelectField, choice: EntityID | null}> = {};

	constructor() {
		super();

		this.title = t("Mail");
		this.icon = "mail";

		const store = datasourcestore({
			dataSource: emailTemplateDS,
			filters: {module: {module: {package: "community", name: "email"}}},
			sort: [{property: "name", isAscending: true}]
		});

		this.items.add(
			this.form = datasourceform({dataSource: userDS},
				containerfield({name: "mailSettings"},
					fieldset({cls: "vbox gap"},
						this.clientField = select({
							name: "mailClient",
							label: t("Write e-mail with"),
							hint: t("For an e-mail that you start elsewhere, like a click on an address or sending a file."),
							options: []
						}),
						this.templateField = select({
							name: "defaultTemplateId",
							label: t("Default template"),
							hint: t("For a new message, a reply and a forward, unless the account has a template of its own."),
							options: []
						})
					)
				)
			),
			fieldset({legend: t("Templates")},
				this.templateTable = table({
					store,
					headers: false,
					rowSelectionConfig: {multiSelect: false},
					listeners: {
						rowdblclick: ({storeIndex}) => this.editTemplate(store.get(storeIndex)!)
					},
					columns: [
						column({id: "name", header: t("Name")}),
						menucolumn({
							menu: menu({
									listeners: {
										show: ({target}) => {
											const level = permissionLevel(store.get(target.dataSet.rowIndex)!);
											target.findChild("edit")!.disabled = level < AclLevel.WRITE;
											target.findChild("delete")!.disabled = level < AclLevel.MANAGE;
										}
									}
								},
								btn({
									itemId: "edit",
									icon: "edit",
									text: t("Edit"),
									handler: (button) => this.editTemplate(store.get(button.parent!.dataSet.rowIndex)!)
								}),
								btn({
									itemId: "delete",
									icon: "delete",
									text: t("Delete"),
									handler: (button) => void emailTemplateDS.confirmDestroy([store.get(button.parent!.dataSet.rowIndex)!.id])
								})
							)
						})
					]
				}),
				tbar({},
					"->",
					btn({
						icon: "add",
						text: t("Add template"),
						handler: () => {
							const dialog = new TemplateDialog();
							dialog.create();
							dialog.show();
						}
					})
				)
			),
			this.accountFields = comp({})
		);

		// a template that's added, changed or deleted is a choice for the defaults too
		emailTemplateDS.on("change", () => void this.loadTemplateChoices());
	}

	private editTemplate(record: {id: EntityID}) {
		if (permissionLevel(record) < AclLevel.WRITE) {
			return;
		}
		const dialog = new TemplateDialog();
		void dialog.load(record.id);
		dialog.show();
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
			{value: "email", name: t("The Mail module")},
			{value: "desktop", name: t("The mail program of your computer")}
		];
		const legacy = modules.isAvailable("legacy", "email");
		if (legacy || user.mailSettings?.mailClient === "legacy") {
			options.unshift({value: "legacy", name: t("The E-mail module")});
		}
		this.clientField.options = options;
		this.form.currentId = user.id;

		await Promise.all([this.templateTable.store.load(), this.loadAccounts()]);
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
			legend: t("Templates of accounts"),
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
		this.templateField.options = [{value: null, name: t("None")}, ...list];
		this.templateField.value = userValue;

		for (const {field, choice} of Object.values(this.accountSelects)) {
			const value = field.rendered ? field.value as EntityID | null : choice;
			const accountOptions = [
				{value: USER_DEFAULT_TEMPLATE as EntityID | null, name: t("Your default template")},
				{value: null, name: t("No template")},
				...list
			];
			if (value !== null && !accountOptions.some(o => o.value === value)) {
				// set by another user, who can see the template
				accountOptions.push({value, name: t("A template that you can't see")});
			}
			field.options = accountOptions;
			field.value = value;
		}
	}
}
