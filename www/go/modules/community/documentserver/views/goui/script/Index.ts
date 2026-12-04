import {t, translate} from "@intermesh/goui";
import {Settings} from "./Settings";
import {InviteDialog} from "./InviteDialog";
import {moduleSystemSettings, client, modules} from "@intermesh/groupoffice-core";


modules.register({
	package: "community",
	name: "documentserver",
	async init() {
		// Called by the file handler (see filehandler/DocumentServer.php) to open a file in the editor
		go.modules.community.documentserver.edit = (id: number) => {
			go.util.viewFile(client.pageUrl('community/documentserver/editor/' + id));
		};

		client.on("authenticated", ( {session}) => {
			if (!session.capabilities["go:community:documentserver"]) {
				return;
			}

			translate.load(GO.lang.community.documentserver, "community", "documentserver");
			if (session.isAdmin) {
				moduleSystemSettings.addPanel("community", "documentserver", Settings);
			}

			addInviteToFilesMenu();

		});
	}
});

/**
 * The files the editor can open for editing, see Document::EDIT_EXTENSIONS
 */
const EDIT_EXTENSIONS = ["docx", "dotx", "xlsx", "xlst", "csv", "pptx", "potx", "txt", "ods", "ots", "odt", "ott", "rtf", "odp", "otp"];

/**
 * Add "Invite guests" to the "Share" menu of a file in the files module, for one file that the editor can edit in a
 * folder the user may change. The server checks the permission again.
 */
function addInviteToFilesMenu() {
	const menuCls = GO.files?.FilesContextMenu;
	if (!menuCls || menuCls.prototype.documentServerInvite) {
		return;
	}
	menuCls.prototype.documentServerInvite = true;

	const showAt = menuCls.prototype.showAt;
	menuCls.prototype.showAt = function (this: any, xy: any, records: any[], clickedAt: any, forFileSearchModule: any) {
		if (this.shareMenuButton?.menu && !this.inviteGuestsButton) {
			this.inviteGuestsButton = this.shareMenuButton.menu.add({
				iconCls: "ic-person-add",
				text: t("Invite guests", "community", "documentserver"),
				handler: () => {
					const record = this.records[0];
					new InviteDialog(parseInt(record.data.id), record.data.name).show();
				}
			});
		}

		if (this.inviteGuestsButton) {
			const record = records.length === 1 ? records[0] : undefined;
			const folderLevel = record?.store?.reader?.jsonData?.permission_level ?? 0;
			this.inviteGuestsButton.setVisible(!!record
				&& EDIT_EXTENSIONS.includes(String(record.data.extension).toLowerCase())
				&& folderLevel >= GO.permissionLevels.write);
		}

		return showAt.call(this, xy, records, clickedAt, forFileSearchModule);
	};
}
