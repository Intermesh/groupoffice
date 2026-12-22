import {
	arrayfield,
	ArrayField,
	btn,
	checkbox,
	comp,
	containerfield,
	ContainerField,
	datefield,
	Field,
	fieldset,
	form,
	Form,
	select,
	SelectField,
	tbar,
	textfield,
	Window
} from "@intermesh/goui";
import {t} from "./translate.js";
import {Action, Condition, conditions, ruleFromEditor, StructuredRule, toAction} from "./rules.js";

/**
 * The fields of a condition
 */
function fieldOptions() {
	return [
		{value: "Subject", name: t("Subject")},
		{value: "From", name: t("From")},
		{value: "To", name: t("To")},
		{value: "Cc", name: t("CC")},
		{value: "X-Spam-Flag", name: t("Spam flag")},
		{value: "List-Unsubscribe", name: t("Mailing list")},
		{value: "header", name: t("Other header")},
		{value: "body", name: t("Body")},
		{value: "size", name: t("Size")},
		{value: "currentdate", name: t("Current date")},
		{value: "all", name: t("Every message")}
	];
}

/**
 * The operators that a field offers
 */
function operatorOptions(field: string) {
	switch (field) {
		case "size":
			return [{value: "over", name: t("is larger than")}, {value: "under", name: t("is smaller than")}];
		case "currentdate":
			return [{value: "value-le", name: t("is before")}, {value: "is", name: t("is")}, {value: "value-ge", name: t("is after")}];
		case "all":
			return [];
	}
	const contains = [
		{value: "contains", name: t("contains")},
		{value: "notcontains", name: t("doesn't contain")},
		{value: "matches", name: t("matches")},
		{value: "notmatches", name: t("doesn't match")}
	];
	if (field === "body") {
		return contains;
	}
	return [
		...contains,
		{value: "is", name: t("is")},
		{value: "notis", name: t("isn't")},
		{value: "exists", name: t("exists")},
		{value: "notexists", name: t("doesn't exist")}
	];
}

function actionOptions(extensions: string[]) {
	const options = [
		{value: "fileinto", name: t("Move to mailbox"), needs: "fileinto"},
		{value: "copyto", name: t("Copy to mailbox"), needs: "copy"},
		{value: "seen", name: t("Mark as read"), needs: "imap4flags"},
		{value: "flagged", name: t("Flag"), needs: "imap4flags"},
		{value: "redirect", name: t("Redirect to"), needs: ""},
		{value: "redirectcopy", name: t("Send a copy to"), needs: "copy"},
		{value: "reject", name: t("Reject with message"), needs: "reject"},
		{value: "discard", name: t("Delete"), needs: ""},
		{value: "keep", name: t("Keep in the inbox"), needs: ""},
		{value: "stop", name: t("Stop processing other rules"), needs: ""}
	];
	return options.filter(o => !o.needs || extensions.includes(o.needs));
}

function show(field: Field, visible: boolean) {
	field.hidden = !visible;
	// a disabled field isn't validated and has no value
	field.disabled = !visible;
}

/**
 * Edits a filter rule with the conditions and actions of {@link conditions} and {@link toAction}
 */
export class RuleWindow extends Window {
	private readonly form: Form;
	private readonly conditionsField: ArrayField<Condition>;
	private readonly actionsField: ArrayField<Action>;

	/**
	 * @param mailboxes The IMAP names of the mailboxes of the account
	 * @param extensions The Sieve extensions of the server
	 * @param onSave Gets the rule when the user saves it
	 */
	constructor(
		private readonly mailboxes: string[],
		private readonly extensions: string[],
		private readonly onSave: (rule: StructuredRule) => Promise<boolean>
	) {
		super();
		this.title = t("Rule");
		this.width = 800;
		this.height = 700;
		this.modal = true;
		this.resizable = true;
		this.maximizable = true;

		this.items.add(
			this.form = form({
					cls: "vbox fit",
					handler: () => this.save()
				},
				fieldset({flex: 1, cls: "flow scroll"},
					textfield({name: "name", label: t("Name"), required: true}),
					checkbox({name: "enabled", type: "switch", label: t("Enabled"), value: true}),
					select({
						name: "all",
						label: t("Apply when"),
						options: [{value: "1", name: t("all conditions match")}, {value: "0", name: t("one of the conditions matches")}],
						value: "1"
					}),
					this.conditionsField = arrayfield<Condition>({
						name: "conditions",
						label: t("Conditions"),
						buildField: (value) => this.conditionField(value)
					}),
					tbar({},
						"->",
						btn({
							icon: "add",
							text: t("Add condition"),
							handler: () => this.conditionsField.addValue({field: "Subject", header: "", op: "contains", value: ""})
						})
					),
					this.actionsField = arrayfield<Action>({
						name: "actions",
						label: t("Actions"),
						buildField: () => this.actionField()
					}),
					tbar({},
						"->",
						btn({
							icon: "add",
							text: t("Add action"),
							handler: () => this.actionsField.addValue({type: "fileinto", target: ""})
						})
					)
				),
				tbar({},
					"->",
					btn({type: "submit", cls: "filled primary", text: t("Save")})
				)
			)
		);
	}

	/**
	 * Edit a rule, or a new rule without one
	 */
	public load(rule?: StructuredRule) {
		this.form.value = rule ? {
			name: rule.name ?? "",
			enabled: !rule.disabled,
			all: rule.join ? "1" : "0",
			conditions: conditions(rule),
			actions: rule.actions.map(action => toAction(action)!)
		} : {
			name: "",
			enabled: true,
			all: "1",
			conditions: [{field: "Subject", header: "", op: "contains", value: ""}],
			actions: [{type: "fileinto", target: ""}]
		};
	}

	/**
	 * @param initial The condition that the array field sets next: the operators must be there already
	 */
	private conditionField(initial: Condition): ContainerField {
		const header = textfield({name: "header", label: t("Header"), required: true, flex: 1});
		const op = select({name: "op", label: t("Condition"), required: true, flex: 1, options: operatorOptions(initial.field)});
		const value = textfield({name: "value", label: t("Value"), required: true, flex: 2});
		const date = datefield({name: "value", label: t("Date"), required: true, flex: 2});
		const field = select({
			name: "field",
			label: t("Field"),
			options: fieldOptions(),
			flex: 1,
			listeners: {
				change: () => update()
			}
		});
		const update = () => {
			const name = field.value as string;
			const options = operatorOptions(name);
			const current = op.value;
			op.options = options;
			op.value = options.some(o => o.value === current) ? current : options[0]?.value;
			show(header, name === "header");
			show(op, options.length > 0);
			const needsValue = name !== "all" && name !== "currentdate" && !String(op.value).endsWith("exists");
			show(value, needsValue);
			value.placeholder = name === "size" ? "10M" : "";
			show(date, name === "currentdate");
		};
		op.on("change", () => update());

		const container = containerfield({cls: "group"},
			field, header, op, value, date,
			btn({icon: "delete", title: t("Delete"), handler: () => container.remove()})
		);
		// the value is set after this is built
		container.on("setvalue", () => update());
		return container;
	}

	private actionField(): ContainerField {
		const mailbox = select({
			name: "target",
			label: t("Mailbox"),
			required: true,
			flex: 2,
			options: this.mailboxes.map(name => ({value: name, name}))
		});
		const target = textfield({name: "target", label: t("E-mail"), required: true, flex: 2});
		const type = select({
			name: "type",
			label: t("Action"),
			options: actionOptions(this.extensions),
			flex: 1,
			listeners: {
				change: () => update()
			}
		});
		const update = () => {
			const value = type.value as string;
			show(mailbox, value === "fileinto" || value === "copyto");
			const text = value === "redirect" || value === "redirectcopy" || value === "reject";
			show(target, text);
			target.label = value === "reject" ? t("Message") : t("E-mail");
			target.type = value === "reject" ? "text" : "email";
		};

		const container = containerfield({cls: "group"},
			type, mailbox, target,
			btn({icon: "delete", title: t("Delete"), handler: () => container.remove()})
		);
		container.on("setvalue", () => update());
		return container;
	}

	private async save() {
		const value = this.form.value;
		if (!value.actions.length) {
			void Window.error(t("Add an action"));
			return;
		}
		// the form leaves out the fields that are switched off
		const conditionList = (value.conditions as Partial<Condition>[]).map(c => ({field: c.field!, header: c.header ?? "", op: c.op ?? "", value: c.value ?? ""}));
		const actionList = (value.actions as Partial<Action>[]).map(a => ({type: a.type!, target: a.target ?? ""}));
		const rule = ruleFromEditor(value.name.trim(), value.enabled, value.all === "1", conditionList, actionList);
		this.mask();
		try {
			if (await this.onSave(rule)) {
				this.close();
			}
		} finally {
			this.unmask();
		}
	}
}
