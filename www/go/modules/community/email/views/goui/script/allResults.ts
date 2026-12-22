import {btn, Button, comp, Component, t} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {emailDS} from "./Index.js";
import {EmailGrid} from "./EmailGrid.js";

/**
 * All messages that the filter of the list finds, also those the list didn't load
 */
export interface AllResultsSelection {
	/** The filter of Email/query */
	filter: Record<string, any>,
	/** The number of messages it found, not threads */
	total: number
}

/**
 * The bar above the list for all messages that the filter of the list finds, like all results of a search
 *
 * When every loaded row is selected and the server has more, the bar offers to select all of them. The actions of the
 * menu of the list then apply to all those messages on the server, see {@link setAll}.
 */
export class AllResults {
	public readonly bar: Component;
	private readonly text: Component;
	private readonly button: Button;
	private selection?: AllResultsSelection;
	/** The number of messages of the filter of the list, when it was counted */
	private counted?: {filter: string, total: number};
	private updates = 0;

	constructor(private readonly grid: EmailGrid) {
		this.bar = comp({cls: "hbox gap bg-mid border-bottom email-all-results", hidden: true},
			this.text = comp({flex: 1}),
			this.button = btn({cls: "small primary", handler: () => this.toggle()})
		);
		grid.store.on("beforeload", ({append}) => {
			// loading the next part of the list keeps the selection
			if (!append) {
				this.counted = undefined;
				this.hide();
			}
		});
	}

	/**
	 * All messages of the filter, when the user selected them
	 */
	public get(): AllResultsSelection | undefined {
		return this.selection;
	}

	private hide() {
		this.selection = undefined;
		this.bar.hidden = true;
	}

	/**
	 * Show or hide the bar for the number of selected rows
	 */
	public async selectionChanged(selected: number) {
		const run = ++this.updates;
		const store = this.grid.store;
		if (selected < 2 || selected < store.count() || !store.hasMore) {
			this.hide();
			return;
		}
		const total = await this.count();
		if (run != this.updates || total <= selected) {
			if (run == this.updates) {
				this.hide();
			}
			return;
		}
		this.selection = undefined;
		this.text.text = t("All {count} messages in the list are selected.").replace("{count}", String(selected));
		this.button.text = t("Select all {count} messages").replace("{count}", String(total));
		this.bar.hidden = false;
	}

	private toggle() {
		if (this.selection) {
			this.grid.rowSelection?.clear();
			return;
		}
		const total = this.counted!.total;
		this.selection = {filter: this.filter(), total};
		this.text.text = t("All {count} messages are selected.").replace("{count}", String(total));
		this.button.text = t("Clear selection");
	}

	private filter(): Record<string, any> {
		return this.grid.store.queryParams.filter ?? {};
	}

	/**
	 * The number of messages of the filter of the list, not threads: those an action changes
	 */
	private async count(): Promise<number> {
		const filter = JSON.stringify(this.filter());
		if (this.counted?.filter !== filter) {
			const result = await emailDS.query({filter: this.filter(), limit: 1, calculateTotal: true});
			this.counted = {filter, total: result.total ?? 0};
		}
		return this.counted.total;
	}
}

/**
 * Change or delete all messages of a filter on the server, see Email/setAll
 *
 * @param selection The messages
 * @param change A patch of Email/set for every message, or "destroy" to delete them for good
 * @return The number of messages that could not be changed
 */
export async function setAll(selection: AllResultsSelection, change: Record<string, any> | "destroy"): Promise<number> {
	const result = await client.jmap("Email/setAll", change === "destroy"
		? {filter: selection.filter, destroy: true}
		: {filter: selection.filter, update: change});
	return change === "destroy" ? result.notDestroyed : result.notUpdated;
}
