import {column, datasourcestore, DataSourceStore, datetimecolumn, t, Table} from "@intermesh/goui";
import {Email, emailDS, formatNames, threadDS} from "./Index.js";

/**
 * The messages of a mailbox, one row per thread with its newest message
 */
export class EmailGrid extends Table<DataSourceStore> {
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
				}
			}),
			[
				column({
					id: "status",
					header: "",
					width: 64,
					htmlEncode: false,
					// only fixed markup: the values of the message are never put in HTML
					renderer: (v, record: Email) => {
						const icons: string[] = [];
						if (!record.keywords?.["$seen"]) {
							icons.push('<i class="icon accent" title="' + t("Unread") + '">circle</i>');
						}
						if (record.keywords?.["$flagged"]) {
							icons.push('<i class="icon danger" title="' + t("Flagged") + '">flag</i>');
						}
						if (record.keywords?.["$answered"]) {
							icons.push('<i class="icon" title="' + t("Answered") + '">reply</i>');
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
					id: "thread",
					header: t("Messages"),
					width: 90,
					align: "right",
					renderer: (thread) => thread && thread.emailIds.length > 1 ? thread.emailIds.length + "" : ""
				}),
				column({
					id: "hasAttachment",
					header: "",
					width: 40,
					htmlEncode: false,
					renderer: (v) => v ? '<i class="icon" title="' + t("Attachment") + '">attach_file</i>' : ""
				}),
				datetimecolumn({
					id: "receivedAt",
					header: t("Received"),
					width: 160,
					sortable: true,
					resizable: true
				})
			]
		);

		this.scrollLoad = true;
		this.compact = {
			lines: ["from", "receivedAt", "subject"]
		};
	}
}
