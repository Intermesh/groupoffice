import {column, datasourcestore, DataSourceStore, DateTime, Format, Table} from "@intermesh/goui";
import {t} from "./translate.js";
import {Email, EmailLabel, emailDS, formatNames, threadDS} from "./Index.js";
import {labelChips} from "./emailActions.js";

/**
 * How the list looks, see the user setting listView
 *
 * - compact: rows of three lines (sender and time, subject, preview) under a heading per day, like the old module
 * - table: a row with columns, also grouped by day. On a phone it's compact all the same.
 */
export type ListView = "compact" | "table";

/**
 * The day of a date in the time zone of the user, as Y-m-d: the group of a message in the list
 */
export function dayOf(date: string): string {
	return new DateTime(date).toTimezone(Format.timezone).format("Y-m-d");
}

/**
 * A message in the list, with the day it was received for the grouping
 */
export type EmailRow = Email & {receivedDay: string};

/**
 * The messages of a mailbox: one row per thread with its newest message, or per message, see the user setting
 * collapseThreads. The rows are grouped by the day they were received, like in the old module.
 */
export class EmailGrid extends Table<DataSourceStore> {
	private _view: ListView = "compact";

	/**
	 * The labels of the account of the list, to show them on the messages
	 */
	public labels: EmailLabel[] = [];

	constructor() {
		super(
			datasourcestore({
				queryParams: {
					limit: 50,
					// JMAP Mail (RFC 8621): only the newest message of a thread
					collapseThreads: true
				} as any,
				dataSource: emailDS,
				sort: [{property: "receivedAt", isAscending: false}],
				relations: {
					thread: {dataSource: threadDS, path: "threadId"}
				},
				buildRecord: async (email: Email): Promise<EmailRow> => ({...email, receivedDay: dayOf(email.receivedAt)})
			}),
			[
				column({
					id: "mark",
					header: "",
					width: 32,
					cls: "email-mark",
					htmlEncode: false,
					// at the left of a compact row, like Apple Mail
					compactPosition: "start",
					compactWidth: 20,
					// only fixed markup: the values of the message are never put in HTML
					renderer: (v, record: Email) => markIcon(record)
				}),
				column({
					id: "status",
					header: "",
					width: 48,
					cls: "email-status",
					htmlEncode: false,
					// only fixed markup: the values of the message are never put in HTML
					renderer: (v, record: Email) => {
						const icons: string[] = [];
						if (record.keywords?.["$flagged"]) {
							icons.push('<i class="icon danger" title="' + t("Flagged") + '">flag</i>');
						}
						if (record.hasAttachment) {
							icons.push('<i class="icon" title="' + t("Attachment") + '">attach_file</i>');
						}
						// a compact row has no column for the number of messages of the conversation
						const count = this.isCompact() ? this.threadCount(record) : 0;
						if (count) {
							icons.push('<span class="email-thread-count" title="' + t("Messages") + '">' + count + '</span>');
						}
						return icons.join("");
					}
				}),
				column({
					id: "from",
					header: t("From"),
					width: 200,
					resizable: true,
					renderer: (v, record: Email, td) => {
						td.classList.toggle("email-unread", !record.keywords?.["$seen"]);
						return formatNames(record.from);
					}
				}),
				column({
					id: "subject",
					header: t("Subject"),
					resizable: true,
					minWidth: 200,
					renderer: (v, record: Email, td) => {
						td.classList.toggle("email-unread", !record.keywords?.["$seen"]);
						return record.subject || t("No subject");
					}
				}),
				column({
					id: "labels",
					header: t("Labels"),
					width: 140,
					resizable: true,
					renderer: (v, record: Email) => labelChips(this.labels, record.keywords) ?? ""
				}),
				column({
					id: "preview",
					header: t("Preview"),
					hidden: true,
					resizable: true,
					renderer: (v) => v ?? ""
				}),
				column({
					id: "thread",
					header: t("Messages"),
					width: 90,
					align: "right",
					renderer: (v, record) => this.threadCount(record) ? this.threadCount(record) + "" : ""
				}),
				column({
					id: "receivedAt",
					header: t("Received"),
					width: 160,
					sortable: true,
					resizable: true,
					align: "right",
					// the day is in the heading of the group
					renderer: (v: string) => this.groupBy ? Format.time(v) : Format.smartDateTime(v)
				})
			]
		);

		this.cls = "email-grid";
		this.scrollLoad = true;
		this.groupByCollapsible = false;
		this.groupByRenderer = (day, record: EmailRow) => Format.smartDateTime(record.receivedAt, false);
		this.view = "compact";

		// grouped by day only when the list is sorted by date
		let regroup = false;
		this.store.on("beforeload", () => {
			const groupBy = this.store.sort[0]?.property === "receivedAt" ? "receivedDay" : undefined;
			regroup = groupBy !== this.groupBy;
			this.groupBy = groupBy;
		});
		// the rows of the same messages are updated, not rendered again with their groups
		this.store.on("load", () => {
			if (regroup && this.rendered) {
				regroup = false;
				this.rerender();
			}
		});
	}

	/**
	 * The number of messages of the conversation of a row, or 0 for one message or a list that isn't grouped by
	 * conversation, which hides the column
	 */
	private threadCount(record: any): number {
		const count = record.thread?.emailIds?.length ?? 0;
		return count > 1 && !this.findColumnById("thread")?.hidden ? count : 0;
	}

	/**
	 * Compact rows of three lines or a table with columns, see {@link ListView}
	 */
	public set view(view: ListView) {
		this._view = view;
		this.compact = {
			lines: [["from", "receivedAt"], ["subject", "labels", "status"], "preview"],
			// a table becomes compact on a phone only
			media: view === "compact" ? "all" : undefined
		};
	}

	/**
	 * Add the menu of the rows, on a button at the end of each row
	 */
	public get view(): ListView {
		return this._view;
	}
}

/**
 * The state of a message in the column at the start of a row: unread, else answered or forwarded
 */
export function markIcon(record: Pick<Email, "keywords">): string {
	const keywords = record.keywords ?? {};
	if (!keywords["$seen"]) {
		return '<span class="email-unread-dot" title="' + t("Unread") + '"></span>';
	}
	if (keywords["$answered"] && keywords["$forwarded"]) {
		return '<i class="icon" title="' + t("Answered and forwarded") + '">reply</i>';
	}
	if (keywords["$answered"]) {
		return '<i class="icon" title="' + t("Answered") + '">reply</i>';
	}
	if (keywords["$forwarded"]) {
		return '<i class="icon" title="' + t("Forwarded") + '">forward</i>';
	}
	return "";
}
