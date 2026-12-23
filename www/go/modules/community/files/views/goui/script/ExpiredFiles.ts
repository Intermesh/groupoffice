import {column, comp, datasourcestore, datecolumn, router, table} from "@intermesh/goui";
import {t} from "./Translate.js";
import {modules} from "@intermesh/groupoffice-core";
import {FileNode, fileNodeDS} from "./Index.js";
import {nodeIcon} from "./FileTable.js";

/**
 * The files whose content expired, that the user may read, the longest ago first. A click opens the file in its folder.
 */
function expiredFiles() {
	const files = table({
		headers: false,
		scrollLoad: true,
		emptyStateHtml: "",
		store: datasourcestore({
			dataSource: fileNodeDS,
			queryParams: {limit: 20},
			filters: {expired: {isExpired: true}},
			sort: [{property: "expiresAt", isAscending: true}]
		}),
		columns: [
			column({
				id: "icon",
				width: 48,
				htmlEncode: false,
				renderer: (_v, record: FileNode) => nodeIcon(record)
			}),
			column({id: "name"}),
			datecolumn({id: "expiresAt"})
		],
		listeners: {
			rowclick: ({target, storeIndex}) => {
				router.goto("filenode/" + target.store.get(storeIndex)!.id);
			}
		}
	});
	const none = comp({cls: "pad", text: t("No items to display"), hidden: true});
	files.store.on("load", () => none.hidden = files.store.count() > 0);
	files.on("render", () => void files.store.load());

	return comp({cls: "scroll files-expired-list"}, files, none);
}

/**
 * "Expired files" on the start page, which is still ExtJS. It has the ID that it had in the old files module, so it
 * stays for who had added it.
 */
export function registerExpiredFiles() {
	GO.mainLayout.onReady(() => {
		if (!modules.isAvailable("legacy", "summary") || !GO.summary?.portlets) {
			return;
		}
		GO.summary.portlets["portlet-expired-files"] = {
			multiple: true,
			portletType: "portlet-expired-files",
			title: t("Expired files", "community", "files"),
			tools: [{
				id: "close",
				handler: (_e: any, _target: any, panel: any) => panel.removePortlet()
			}],
			autoHeight: true,
			listeners: {
				// each has its own, as it can be on the page more than once
				beforerender: (panel: any) => {
					panel.add(new go.GOUIWrapper({comp: expiredFiles()}));
				}
			}
		};
	});
}
