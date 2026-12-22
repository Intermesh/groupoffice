import {AclOwnerEntity, client, fileExtension, fileHandlers, JmapDataSource, modules,} from "@intermesh/groupoffice-core";
import {Settings} from "./Settings";
import {t} from "@intermesh/goui";


modules.register({
	package: "community",
	name: "wopi",
	entities: [
		{
			name: "WopiService",
			permissions: [
				{value: 10, name: t("Read")},
				{value: 30, name: t("Write")}
			]
		},
	],
	systemSettingsPanels: [Settings],
	async init() {
		client.on("authenticated", ({session}) => {
			if (session.capabilities["go:community:wopi"]) {
				registerFileHandlers().catch(e => console.error(e));
			}
		});
	}
});

/**
 * "Open with" for every WOPI service the user may use, like Collabora Online and Office Online: a file of the files
 * module opens by its ID and saves to it, a blob opens read-only. The server decides whether the file is editable.
 */
async function registerFileHandlers() {
	const services = await WopiServiceDS.get();

	for (const service of services.list) {
		fileHandlers.register({
			id: "community/wopi/" + service.type,
			name: service.name,
			icon: "edit_document",
			supports: item => service.extensions.includes(fileExtension(item.name)),
			isDefault: () => true,
			open: (item, target) => {
				go.util.viewFile(target
					? "/wopi/edit/" + service.id + "/" + target.fileId
					: "/wopi/edit/" + service.id + "/blob/" + item.blobId + "?name=" + encodeURIComponent(item.name));
			}
		});
	}
}

export interface WopiService extends AclOwnerEntity {
	name: string,
	type: string,
	url: string,
	wopiClientUri: string|undefined,
	/**
	 * The file extensions that the service opens, in lower case
	 */
	readonly extensions: string[]
}
export const WopiServiceDS = new JmapDataSource<WopiService>("WopiService");