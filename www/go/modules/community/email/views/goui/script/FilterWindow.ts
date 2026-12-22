import {
	btn,
	checkboxcolumn,
	column,
	comp,
	menu,
	menucolumn,
	store,
	Store,
	table,
	Table,
	tbar,
	textarea,
	textfield,
	Window,
	win,
	form,
	fieldset
} from "@intermesh/goui";
import {t} from "./translate.js";
import {client} from "@intermesh/groupoffice-core";
import {EmailAccount, mailboxDS} from "./Index.js";
import {isEditable, isEnabled, isRaw, RawRule, SieveRule, StructuredRule, VACATION_RULE, withEnabled} from "./rules.js";
import {RuleWindow} from "./RuleWindow.js";
import {showVacation} from "./VacationWindow.js";

interface RuleRow {
	index: number,
	name: string,
	enabled: boolean,
	description: string
}

interface RulesResponse {
	error?: {type: string, description?: string} | null,
	blobId: string | null,
	rules: SieveRule[],
	extensions?: string[]
}

/**
 * The filters of an account: the rules of its active Sieve script, see SieveScript/getRules
 *
 * Every change is stored on the server at once, like in the old sieve module. When the filters were changed
 * elsewhere in the meantime, nothing is stored and the window reads them again.
 */
export class FilterWindow extends Window {
	private rules: SieveRule[] = [];
	private blobId: string | null = null;
	private extensions: string[] = [];
	private mailboxes: string[] = [];
	private readonly table: Table<Store<RuleRow>>;

	constructor(private readonly account: EmailAccount) {
		super();
		this.title = t("Filters") + ": " + account.username;
		this.width = 700;
		this.height = 600;
		this.modal = true;
		this.resizable = true;
		this.maximizable = true;

		const rowMenu = menu({},
			btn({icon: "edit", text: t("Edit"), handler: b => this.edit(b.parent!.dataSet.rowIndex)}),
			btn({icon: "arrow_upward", text: t("Move up"), handler: b => this.move(b.parent!.dataSet.rowIndex, -1)}),
			btn({icon: "arrow_downward", text: t("Move down"), handler: b => this.move(b.parent!.dataSet.rowIndex, 1)}),
			"-",
			btn({icon: "delete", text: t("Delete"), handler: b => this.delete(b.parent!.dataSet.rowIndex)})
		);

		this.table = table({
			store: store<RuleRow>(),
			headers: false,
			columns: [
				checkboxcolumn({
					id: "enabled",
					width: 56,
					listeners: {
						change: ({storeIndex, checked}) => this.toggle(storeIndex, checked)
					}
				}),
				column({
					id: "name",
					htmlEncode: false,
					renderer: (name: string, record: RuleRow) =>
						name.htmlEncode() + (record.description ? "<br><small class=\"secondary\">" + record.description.htmlEncode() + "</small>" : "")
				}),
				menucolumn({menu: rowMenu})
			],
			listeners: {
				rowdblclick: ({storeIndex}) => this.edit(storeIndex)
			}
		});

		this.items.add(
			tbar({},
				comp({tagName: "p", flex: 1, text: t("The rules run from top to bottom on every new message.")}),
				btn({icon: "beach_access", text: t("Automatic reply"), handler: () => showVacation(this.account).on("close", () => this.load())}),
				btn({icon: "add", cls: "filled primary", text: t("Add rule"), handler: () => this.edit()})
			),
			comp({flex: 1, cls: "scroll"}, this.table)
		);
	}

	/**
	 * Read the rules from the server
	 */
	public async load() {
		this.mask();
		try {
			const [rules, mailboxes] = await Promise.all([
				client.jmap("SieveScript/getRules", {emailAccountId: this.account.id}) as Promise<RulesResponse>,
				mailboxDS.query({filter: {emailAccountId: this.account.id}} as any).then(r => mailboxDS.get(r.ids))
			]);
			this.mailboxes = mailboxes.list.map(m => m.imapName).sort((a, b) => a.localeCompare(b));
			this.extensions = rules.extensions ?? [];
			this.show_(rules);
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
			this.close();
		} finally {
			this.unmask();
		}
	}

	private show_(response: RulesResponse) {
		this.rules = response.rules;
		this.blobId = response.blobId;
		this.table.store.loadData(this.rules.map((rule, index) => ({
			index,
			name: rule.name || t("Unnamed rule"),
			enabled: isEnabled(rule),
			description: this.describe(rule)
		})), false);
	}

	private describe(rule: SieveRule): string {
		if (this.isVacation(rule)) {
			return t("The automatic reply");
		}
		if (isRaw(rule)) {
			return t("Sieve");
		}
		return isEditable(rule) ? "" : t("Made elsewhere: it can be switched on and off, moved and deleted here");
	}

	private isVacation(rule: SieveRule): boolean {
		return rule.name === VACATION_RULE && !isRaw(rule) && rule.actions.some(a => a.type === "vacation");
	}

	/**
	 * Store the rules; false when the server refused them
	 */
	private async store(rules: SieveRule[]): Promise<boolean> {
		this.mask();
		try {
			const response = await client.jmap("SieveScript/setRules", {
				emailAccountId: this.account.id,
				ifInBlobId: this.blobId,
				rules
			}) as RulesResponse;
			if (response.error) {
				void Window.error(response.error.description ?? response.error.type);
				return false;
			}
			this.show_(response);
			return true;
		} catch (e: any) {
			if (e.type === "stateMismatch") {
				void Window.error(t("The filters were changed elsewhere. They are read again, so make your change once more."));
				void this.load();
			} else {
				void Window.error(e.description ?? e.message ?? e);
			}
			return false;
		} finally {
			this.unmask();
		}
	}

	private async toggle(index: number, enabled: boolean) {
		const rule = this.rules[index];
		if (isRaw(rule)) {
			void Window.error(t("Edit the Sieve of this rule to switch it on or off."));
			this.show_({blobId: this.blobId, rules: this.rules});
			return;
		}
		if (!await this.store(this.rules.map((r, i) => i === index ? withEnabled(r, enabled) : r))) {
			this.show_({blobId: this.blobId, rules: this.rules});
		}
	}

	private async move(index: number, by: number) {
		const to = index + by;
		if (to < 0 || to >= this.rules.length) {
			return;
		}
		const rules = [...this.rules];
		[rules[index], rules[to]] = [rules[to], rules[index]];
		await this.store(rules);
	}

	private async delete(index: number) {
		const rule = this.rules[index];
		if (!await Window.confirm(t("Delete the rule \"{name}\"?").replace("{name}", rule.name || t("Unnamed rule")))) {
			return;
		}
		await this.store(this.rules.filter((r, i) => i !== index));
	}

	/**
	 * Edit a rule, or add one without an index
	 */
	private edit(index?: number) {
		const rule = index === undefined ? undefined : this.rules[index];
		const replace = (changed: SieveRule) => this.store(index === undefined
			? [...this.rules, changed]
			: this.rules.map((r, i) => i === index ? changed : r));

		if (rule && this.isVacation(rule)) {
			showVacation(this.account).on("close", () => this.load());
			return;
		}
		if (rule && isRaw(rule)) {
			this.editRaw(rule, replace);
			return;
		}
		if (rule && !isEditable(rule)) {
			void Window.alert(t("This rule was made in another program. It can be switched on and off, moved and deleted here."));
			return;
		}
		const ruleWindow = new RuleWindow(this.mailboxes, this.extensions, replace);
		ruleWindow.show();
		ruleWindow.load(rule as StructuredRule | undefined);
	}

	/**
	 * Edit the Sieve of a rule that the editor can't show
	 */
	private editRaw(rule: RawRule, onSave: (rule: SieveRule) => Promise<boolean>) {
		const name = textfield({name: "name", label: t("Name"), value: rule.name ?? ""});
		const sieve = textarea({name: "raw", label: t("Sieve"), value: rule.raw, required: true, flex: 1, cls: "email-sieve-raw"});
		const w = win({
				title: t("Rule"),
				width: 800,
				height: 600,
				modal: true,
				resizable: true,
				maximizable: true
			},
			form({
					cls: "vbox fit",
					handler: async () => {
						if (await onSave({name: name.value!.trim() || null, raw: String(sieve.value)})) {
							w.close();
						}
					}
				},
				fieldset({flex: 1, cls: "vbox"},
					comp({tagName: "p", text: t("This rule uses Sieve that the rule editor can't show. The server checks it when you save.")}),
					name,
					sieve
				),
				tbar({},
					"->",
					btn({type: "submit", cls: "filled primary", text: t("Save")})
				)
			)
		);
		w.show();
	}
}

/**
 * Open the filters of an account
 */
export function showFilters(account: EmailAccount): FilterWindow {
	const w = new FilterWindow(account);
	w.show();
	void w.load();
	return w;
}
