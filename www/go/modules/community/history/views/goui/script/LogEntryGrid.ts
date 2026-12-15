import {
	avatar,
	btn,
	column,
	comp,
	datasourcestore,
	DataSourceStore,
	datetimecolumn,
	t,
	Table
} from "@intermesh/goui";
import {client, principalDS} from "@intermesh/groupoffice-core";
import {HistoryDetailWindow} from "./HistoryDetailWindow.js";
import {logEntryDS} from "./Index.js";

export class LogEntryGrid extends Table<DataSourceStore> {
	constructor(forDetail = false) {
		super(
			datasourcestore({
				dataSource: logEntryDS,
				sort: [{
					property: "id",
					isAscending: false
				}],
				relations: {
					creator: {
						dataSource: principalDS,
						path: "createdBy"
					}
				},
			}),
			[

				...(forDetail ? [] : [column({
					id: "entityId",
					header: t("ID"),
					hidden: true,
					align: "right",
					width: 80,
					resizable: true
				}),
				column({
					id: "description",
					header: t("Description"),
					resizable: true,
					minWidth: 160
				}),
				column({
					id: "entity",
					header: t("Entity"),
					resizable: true,
					width: 120
				})
				]),
				column({
					compactPosition: "start",
					// room for the avatar beside the lines on a small screen
					compactWidth: 64,
					width: forDetail ? undefined : 200,
					id: "creator",
					header: t("User"),
					resizable: true,
					minWidth: 60,
					renderer: (v, record, td, table) => {
						if (table.isCompact()) {
							// only the avatar in the cell at the start of a compact row
							return avatar({
								cls: "history-creator-avatar",
								displayName: v ? v.name : t("Unknown user"),
								backgroundImage: v?.avatarId ? client.downloadUrl(v.avatarId) : undefined
							});
						}
						return comp({
								cls: "hbox"
							},

							avatar({
								cls: "inline",
								displayName: v ? v.name : t("Unknown user"),
								backgroundImage: v?.avatarId ? client.downloadUrl(v.avatarId) : undefined
							}),

							comp({text: v ? v.name : t("Unknown user"), cls: "history-created-by"})
						)
					}
				}),
				column({
					id: "changes",
					compactPosition: "end",
					header: t("Changes"),
					resizable: true,
					width: 80,
					align: "center",
					renderer: (columnValue, record) => {
						if (columnValue) {
							return btn({
								cls: "history-changes-button",
								icon: "note",
								handler: async () => {
									const win = new HistoryDetailWindow();
									await win.load(record.id);

									win.show();
								}
							})
						}

						return "";
					}
				}),
				column({
					id: "action",
					header: t("Action"),
					resizable: true,
					width: 100,
					renderer: (v) => {
						return t(v.charAt(0).toUpperCase() + v.slice(1));
					}
				}),
				datetimecolumn({
					id: "createdAt",
					header: t("Date"),
					sortable: true,
					resizable: true
				}),
				column({
					id: "remoteIp",
					header: "IP",
					resizable: true,
					width: 120
				}),
				column({
					id: "requestId",
					header: t("Request ID"),
					resizable: true,
					width: 200
				})
			]
		);

		this.compact = {
			lines: [
				'description',
				'entity',
				'createdAt'
			]
		}



		this.scrollLoad = true;
	}
}