import {btn, checkbox, CheckboxField, comp, Component, daterangefield, fieldset, form, Form, select, tbar, textfield, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {EmailLabel} from "./Index.js";
import {AdvancedSearch} from "./listFilters.js";
import {dayToUtc, utcToDay} from "./rules.js";

/**
 * What the advanced search starts with, and where it goes
 */
export interface AdvancedSearchConfig {
	/** The advanced search of the list, if it has one */
	search?: AdvancedSearch,
	/** Search all folders of the account instead of the opened one */
	allMailboxes: boolean,
	/** The mail server has a full-text index, which it needs to search the bodies in all folders */
	fullTextSearch: boolean,
	/** The labels of the account */
	labels: EmailLabel[],
	/**
	 * Search, or stop searching when the search is undefined, like after "Reset"
	 */
	onSearch: (search: AdvancedSearch | undefined, allMailboxes: boolean) => void
}

/** The value of the yes/no/any fields in the form */
type Choice = "" | "yes" | "no";

/**
 * The advanced search of the message list: several fields at once, which all have to match, like the search dialog of
 * the old module
 */
export class AdvancedSearchWindow extends Window {
	private readonly form: Form;
	private readonly allMailboxes: CheckboxField;
	private readonly bodyHint: Component;

	constructor(private readonly config: AdvancedSearchConfig) {
		super();
		this.title = t("Advanced search");
		this.width = 640;
		this.modal = true;
		this.resizable = true;

		const choice = (name: string, label: string) => select({
			name,
			label,
			flex: 1,
			options: [
				{value: "", name: t("Any")},
				{value: "yes", name: t("Yes")},
				{value: "no", name: t("No")}
			]
		});

		this.items.add(
			this.form = form({
					cls: "vbox fit",
					handler: () => this.search()
				},
				fieldset({flex: 1, cls: "flow scroll"},
					textfield({name: "subject", label: t("Subject")}),
					comp({cls: "hbox gap"},
						textfield({name: "from", label: t("From"), flex: 1}),
						textfield({name: "to", label: t("To"), flex: 1}),
						textfield({name: "cc", label: t("CC"), flex: 1})
					),
					textfield({
						name: "body",
						label: t("Message text"),
						listeners: {
							change: () => this.updateBodyHint()
						}
					}),
					this.bodyHint = comp({
						cls: "email-menu-hint",
						hidden: true,
						text: t("Without a full-text index on the mail server, the message text is only searched in the current folder")
					}),
					daterangefield({name: "received", label: t("Received")}),
					comp({cls: "hbox gap"},
						choice("seen", t("Read")),
						choice("flagged", t("Flagged")),
						choice("answered", t("Answered"))
					),
					config.labels.length ? select({
						name: "label",
						label: t("Label"),
						options: [{value: "", name: t("Any")}, ...config.labels.map(label => ({value: label.keyword, name: label.name}))]
					}) : comp(),
					checkbox({name: "hasAttachment", label: t("Has attachments")}),
					this.allMailboxes = checkbox({
						type: "switch",
						label: t("Search all folders"),
						value: config.allMailboxes,
						listeners: {
							change: () => this.updateBodyHint()
						}
					})
				),
				tbar({},
					btn({text: t("Reset"), handler: () => this.reset()}),
					"->",
					btn({type: "submit", cls: "filled primary", text: t("Search")})
				)
			)
		);

		this.form.value = toForm(config.search ?? {});
		this.updateBodyHint();
	}

	private updateBodyHint() {
		this.bodyHint.hidden = this.config.fullTextSearch || !this.allMailboxes.value || !this.form.value.body?.trim();
	}

	private search() {
		const search = fromForm(this.form.value);
		this.config.onSearch(Object.keys(search).length ? search : undefined, !!this.allMailboxes.value);
		this.close();
	}

	private reset() {
		this.config.onSearch(undefined, !!this.allMailboxes.value);
		this.close();
	}
}

function toChoice(value: boolean | undefined): Choice {
	return value === undefined ? "" : value ? "yes" : "no";
}

function fromChoice(value: Choice | undefined): boolean | undefined {
	return value ? value === "yes" : undefined;
}

/**
 * The day before or after a day (Y-m-d)
 */
function addDay(day: string, days: number): string {
	const [y, m, d] = day.split("-").map(Number);
	return utcToDay(new Date(y, m - 1, d + days).toISOString())!;
}

/**
 * The value of the date range field for the dates of the search: "Y-m-d..Y-m-d" with the last day included,
 * ">=Y-m-d" or "<Y-m-d"
 */
export function toRange(after?: string, before?: string): string | undefined {
	const from = utcToDay(after);
	// before excludes the day it starts
	const until = before ? addDay(utcToDay(before)!, -1) : undefined;
	if (from && until) {
		return from + ".." + until;
	}
	if (from) {
		return ">=" + from;
	}
	return before ? "<" + utcToDay(before) : undefined;
}

/**
 * The dates of the search for the value of the date range field: after from the start of the first day, and before
 * the start of the day after the last one, in the time zone of the user
 */
export function fromRange(range: string | undefined): Pick<AdvancedSearch, "after" | "before"> {
	const dates: Pick<AdvancedSearch, "after" | "before"> = {};
	if (!range) {
		return dates;
	}
	let from: string | undefined, beforeDay: string | undefined;
	if (range.includes("..")) {
		const [start, end] = range.split("..");
		from = start;
		beforeDay = end ? addDay(end, 1) : undefined;
	} else if (range.startsWith(">=")) {
		from = range.substring(2);
	} else if (range.startsWith("<")) {
		beforeDay = range.substring(1);
	}
	const after = dayToUtc(from, false), before = dayToUtc(beforeDay, false);
	if (after) {
		dates.after = after;
	}
	if (before) {
		dates.before = before;
	}
	return dates;
}

/**
 * The values of the form for an advanced search
 */
export function toForm(search: AdvancedSearch): Record<string, any> {
	return {
		subject: search.subject ?? "",
		from: search.from ?? "",
		to: search.to ?? "",
		cc: search.cc ?? "",
		body: search.body ?? "",
		received: toRange(search.after, search.before),
		seen: toChoice(search.seen),
		flagged: toChoice(search.flagged),
		answered: toChoice(search.answered),
		label: search.label ?? "",
		hasAttachment: !!search.hasAttachment
	};
}

/**
 * The advanced search of the values of the form, with only the fields that were filled in, see {@link fromRange} for
 * the dates
 */
export function fromForm(value: Record<string, any>): AdvancedSearch {
	const search: AdvancedSearch = {};
	for (const key of ["subject", "from", "to", "cc", "body"] as const) {
		const text = (value[key] ?? "").trim();
		if (text) {
			search[key] = text;
		}
	}
	Object.assign(search, fromRange(value.received));
	for (const key of ["seen", "flagged", "answered"] as const) {
		const choice = fromChoice(value[key]);
		if (choice !== undefined) {
			search[key] = choice;
		}
	}
	if (value.label) {
		search.label = value.label;
	}
	if (value.hasAttachment) {
		search.hasAttachment = true;
	}
	return search;
}

/**
 * Open the advanced search
 */
export function showAdvancedSearch(config: AdvancedSearchConfig): AdvancedSearchWindow {
	const win = new AdvancedSearchWindow(config);
	win.show();
	return win;
}
