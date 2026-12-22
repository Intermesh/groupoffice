import {t, translate} from "@intermesh/goui";
import {Settings} from "./Settings";
import {InviteDialog} from "./InviteDialog";
import {moduleSystemSettings, client, modules, fileHandlers, filePreviews, imagePreview, fileShare, fileExtension} from "@intermesh/groupoffice-core";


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
			registerFileShare();

			registerFileHandler();
			registerFilePreview();

		});
	}
});

/**
 * The files the editor can open for editing, see Document::EDIT_EXTENSIONS
 */
const EDIT_EXTENSIONS = ["docx", "dotx", "xlsx", "xlst", "csv", "pptx", "potx", "txt", "ods", "ots", "odt", "ott", "rtf", "odp", "otp"];

/**
 * The files the editor can open, see filehandler/DocumentServer.php
 */
const OPEN_EXTENSIONS = [...new Set([...EDIT_EXTENSIONS, "doc", "xls", "ppt", "pdf"])];

/**
 * The files the editor opens when the user didn't choose a program. The browser shows these itself.
 */
const BROWSER_EXTENSIONS = ["pdf", "txt"];

/**
 * "Open with" the editor: a file of the files module opens by its ID and saves to it, a blob opens read-only.
 * The server decides whether the file is editable.
 */
function registerFileHandler() {
	fileHandlers.register({
		id: "community/documentserver",
		name: "GroupOffice Docs",
		icon: "edit_document",
		supports: item => OPEN_EXTENSIONS.includes(fileExtension(item.name)),
		isDefault: item => !BROWSER_EXTENSIONS.includes(fileExtension(item.name)),
		open: (item, target) => {
			go.util.viewFile(target
				? client.pageUrl('community/documentserver/editor/' + target.fileId)
				: client.pageUrl('community/documentserver/blob/' + item.blobId) + "?name=" + encodeURIComponent(item.name));
		}
	});
}

/** See DocumentPreview::MAX_SIZE */
const MAX_PREVIEW_SIZE = 20 * 1024 * 1024;

/**
 * The first page of a document as the preview of a file. The document server makes an image of it.
 */
function registerFilePreview() {
	filePreviews.register({
		id: "community/documentserver",
		// the browser shows a PDF itself
		supports: item => !!item.blobId && (item.size ?? 0) <= MAX_PREVIEW_SIZE && fileExtension(item.name) !== "pdf"
			&& OPEN_EXTENSIONS.includes(fileExtension(item.name)),
		create: async item => {
			const {blobId} = await client.jmap("community/documentserver/DocumentServer/preview", {blobId: item.blobId, name: item.name});
			return imagePreview(client.downloadUrl(blobId) + "&inline=1", item.name);
		}
	});
}

/**
 * "Invite guests" in the "Share" menu of the files module, for one file that the editor can edit and the user may
 * change. The server checks the permission again.
 */
function registerFileShare() {
	fileShare.register({
		id: "community/documentserver",
		get name() {
			return t("Invite guests", "community", "documentserver");
		},
		icon: "person_add",
		supports: items => items.length === 1 && !items[0].isFolder && items[0].mayWrite
			&& EDIT_EXTENSIONS.includes(fileExtension(items[0].name)),
		share: ([item]) => {
			new InviteDialog(parseInt(item.id), item.name).show();
		}
	});
}

/**
 * Add "Invite guests" to the "Share" menu of a file in the old files module, for one file that the editor can edit in a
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
