import {BaseEntity, t} from "@intermesh/goui";
import {UserSettingsPanel} from "./UserSettingsPanel.js";
import {client, fileShare, JmapDataSource, modules} from "@intermesh/groupoffice-core";
import {EmailTemplatesSettingsPanel} from "./EmailTemplatesSettingsPanel";

modules.register({
	package: "legacy",
	name: "email",
	mainPanel: "GO.email.EmailClient",
	title: t("E-mail"),
	userSettingsPanels:[UserSettingsPanel, EmailTemplatesSettingsPanel],
	init() {
		client.on("authenticated", ({session}) => {
			if (session.capabilities["go:legacy:email"]) {
				registerFileShare();
			}
		});
	}
});

/**
 * "Email files" in the "Share" menu of the files module: write a message with the selected files as attachments
 */
function registerFileShare() {
	fileShare.register({
		id: "legacy/email",
		get name() {
			return t("Email files", "legacy", "email");
		},
		icon: "mail",
		supports: items => items.every(item => !!item.blobId),
		share: items => {
			GO.email.emailFiles(items.map(item => ({
				blobId: item.blobId,
				name: item.name,
				size: item.size,
				type: item.mediaType
			})));
		}
	});
}

export interface Template extends BaseEntity {
	id: string,
	name: string,
	user_id: string
}

export const templateDS = new JmapDataSource<Template>("Template");