import {datasourceform, DataSourceForm, containerfield, fieldset, select, SelectField, t} from "@intermesh/goui";
import {AppSettingsPanel, modules, User, userDS} from "@intermesh/groupoffice-core";
import {templates} from "./templates.js";

/**
 * The e-mail settings of a user, in the property mailSettings: which program writes e-mail that other modules start,
 * and the template of new messages
 */
export class UserSettingsPanel extends AppSettingsPanel {
	private readonly form: DataSourceForm<User>;
	private readonly clientField: SelectField;
	private readonly templateField: SelectField;

	constructor() {
		super();

		this.title = t("Mail");
		this.icon = "mail";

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
		);
		this.items.add(this.form);
	}

	async save() {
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
		this.templateField.options = [{value: null, name: t("None")}]
			.concat((await templates()).map(tpl => ({value: tpl.id as any, name: tpl.name})));
		this.form.currentId = user.id;
		this.form.value = user;
	}
}
