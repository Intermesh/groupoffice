import {btn, Button, colorfield, comp, Component, form, Form, tbar, textfield, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {AclLevel} from "@intermesh/groupoffice-core";
import {EmailAccount, emailAccountDS, EmailLabel} from "./Index.js";
import {labelColor} from "./emailActions.js";

/**
 * The labels of an account: keywords of messages with a name and a colour. Who may change the account adds, changes
 * and deletes them. They're saved in EmailAccount.labels at once, like the identities.
 */
export class LabelsPanel extends Component {
	private readonly list: Component;
	private readonly addButton: Button;
	private labels: EmailLabel[] = [];
	private mayChange = false;

	constructor(private readonly account: EmailAccount) {
		super();
		this.title = t("Labels");
		this.cls = "vbox fit";

		this.items.add(
			tbar({},
				comp({tagName: "p", flex: 1, text: t("Labels mark messages with a name and a colour.")}),
				this.addButton = btn({icon: "add", text: t("Add label"), hidden: true, handler: () => this.edit(undefined)})
			),
			this.list = comp({flex: 1, cls: "scroll email-account-labels"})
		);

		// changed here or in another tab
		const onChange = ({changes}: {changes: {updated?: unknown[]}}) => {
			if (changes.updated?.some(id => id == this.account.id)) {
				void this.load();
			}
		};
		emailAccountDS.on("change", onChange);
		this.on("remove", () => emailAccountDS.un("change", onChange));
	}

	/**
	 * Read the labels of the account
	 */
	public async load() {
		try {
			const account = await emailAccountDS.single(this.account.id);
			this.mayChange = account.permissionLevel >= AclLevel.WRITE;
			this.addButton.hidden = !this.mayChange;
			this.labels = account.labels;
			this.list.items.replace(...(this.labels.length
				? this.labels.map(label => this.row(label))
				: [comp({cls: "pad", text: t("This account has no labels.")})]));
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		}
	}

	private row(label: EmailLabel): Component {
		const dot = comp({tagName: "span", cls: "email-account-label-color"});
		const color = labelColor(label.color);
		if (color) {
			// the colour comes from the data, it can't be a class
			dot.el.style.setProperty("--email-label-color", color);
		}
		return comp({
				cls: "hbox gap email-account-label",
				listeners: {render: ({target}) => target.el.addEventListener("click", () => this.edit(label))}
			},
			dot,
			comp({tagName: "h3", flex: 1, text: label.name}),
			btn({
				icon: "delete",
				title: t("Delete"),
				hidden: !this.mayChange,
				handler: (_btn, ev) => {
					// not the click of the row
					ev?.stopPropagation();
					void this.delete(label);
				}
			})
		);
	}

	private edit(label: EmailLabel | undefined) {
		if (!this.mayChange) {
			return;
		}
		const win = new LabelWindow(label, async (name, color) => {
			const labels: Partial<EmailLabel>[] = this.labels.map(l => l.keyword == label?.keyword ? {...l, name, color} : l);
			if (!label) {
				// the server gives a new label its keyword
				labels.push({name, color});
			}
			return this.save(labels);
		});
		win.show();
	}

	private async delete(label: EmailLabel) {
		if (await Window.confirm(t("Delete the label {name}? Messages keep it, but it isn't shown anymore.").replace("{name}", label.name))) {
			await this.save(this.labels.filter(l => l.keyword != label.keyword));
		}
	}

	/**
	 * Replace the labels of the account
	 *
	 * @return Whether they were saved
	 */
	private async save(labels: Partial<EmailLabel>[]): Promise<boolean> {
		try {
			this.mask();
			await emailAccountDS.update(this.account.id, {labels: labels as EmailLabel[]});
			return true;
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
			return false;
		} finally {
			this.unmask();
		}
	}
}

/**
 * The name and colour of a label, or a new label
 */
export class LabelWindow extends Window {
	public readonly form: Form;

	/**
	 * @param save Saves the label and resolves to whether that worked, which closes the window
	 */
	constructor(label: EmailLabel | undefined, private readonly save: (name: string, color: string) => Promise<boolean>) {
		super();
		this.title = label ? t("Label") + ": " + label.name : t("Add label");
		this.width = 400;
		this.modal = true;

		this.items.add(
			this.form = form({
					cls: "vbox",
					handler: () => this.submit()
				},
				comp({cls: "flow pad"},
					textfield({name: "name", label: t("Name"), required: true, maxLength: 100}),
					colorfield({name: "color", label: t("Color"), required: true})
				),
				tbar({},
					"->",
					btn({type: "submit", cls: "filled primary", text: t("Save")})
				)
			)
		);

		// the default colour of the first label of the old module
		this.form.value = {name: label?.name ?? "", color: label?.color ?? "7A7AFF"};
	}

	private async submit() {
		const value = this.form.value as {name: string, color: string};
		if (await this.save(value.name.trim(), value.color.replace("#", "").toUpperCase())) {
			this.close();
		}
	}
}
