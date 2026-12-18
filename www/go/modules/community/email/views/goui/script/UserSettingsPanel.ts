import {datasourceform, DataSourceForm, containerfield, fieldset, select, SelectField, t} from "@intermesh/goui";
import {AppSettingsPanel, modules, User, userDS} from "@intermesh/groupoffice-core";

/**
 * The e-mail settings of a user, in the property mailSettings: which program writes e-mail that other modules start
 */
export class UserSettingsPanel extends AppSettingsPanel {
	private readonly form: DataSourceForm<User>;
	private readonly clientField: SelectField;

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
		this.form.currentId = user.id;
		this.form.value = user;
	}
}
