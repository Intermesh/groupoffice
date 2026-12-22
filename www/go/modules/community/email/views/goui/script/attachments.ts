import {btn, comp, Component, Format, menu, Menu, t, Window} from "@intermesh/goui";
import {client, files, isImage, openBlob, Search, SelectSearchWindow} from "@intermesh/groupoffice-core";
import type {EmailBodyPart} from "./MessageBody.js";
import {showMessageBlob} from "./MessageWindow.js";

/**
 * What the attachments do outside the browser page. Tests replace the functions.
 */
export const attachmentServices = {
	openBlob,
	showMessageBlob: (blobId: string) => void showMessageBlob(blobId),
	download: (part: EmailBodyPart) => client.downloadBlobId(part.blobId, part.name || t("Unnamed")),
	filesAvailable: () => files.isAvailable(),
	saveAs: files.saveAs.bind(files),
	jmap: (method: string, params: Record<string, unknown>) => client.jmap(method, params),
	pickItem: (): Promise<Search | undefined> => new Promise(resolve => {
		const win = new SelectSearchWindow();
		win.on("select", ({records}) => {
			resolve(records[0]);
			// a double click selects without closing the window, "Ok" closes it after this
			setTimeout(() => {
				if (win.el.isConnected) {
					win.close();
				}
			});
		});
		win.on("close", () => resolve(undefined));
		win.show();
	}),
	copyImage
};

/**
 * Open an attachment with its default action: a message in a message window, other files with openBlob() of
 * GroupOffice core, which shows images in the viewer and plays audio and video
 *
 * @param part The attachment
 * @param all The attachments of the message, for browsing through the images
 */
export function openAttachment(part: EmailBodyPart, all: EmailBodyPart[]) {
	if (part.type.toLowerCase() === "message/rfc822") {
		attachmentServices.showMessageBlob(part.blobId);
		return;
	}
	void attachmentServices.openBlob(part, all).catch(e => void Window.error(e));
}

/**
 * The items of the menu of an attachment, like in the old e-mail module, without "Open with": files are opened with
 * their default action, see {@link openAttachment}
 */
export function attachmentMenuItems(part: EmailBodyPart): Component[] {
	const items: Component[] = [
		btn({icon: "download", text: t("Download"), handler: () => void attachmentServices.download(part)})
	];
	if (attachmentServices.filesAvailable()) {
		items.push(
			btn({icon: "save", text: t("Save to personal folder"), handler: () => saveToFolder(part)}),
			btn({icon: "save", text: t("Save to item"), handler: () => void saveToItem(part)})
		);
	}
	if (isImage(part) && typeof ClipboardItem !== "undefined") {
		items.push(btn({
			icon: "content_copy",
			text: t("Copy image"),
			handler: () => void attachmentServices.copyImage(part).catch(e => void Window.error(e))
		}));
	}
	return items;
}

/**
 * Save an attachment in a folder of the files module that the user picks, with the name the user gives
 *
 * @param part
 * @param folderId The folder that the dialog opens, like the folder of an item
 */
function saveToFolder(part: EmailBodyPart, folderId?: number) {
	attachmentServices.saveAs({
		name: part.name || t("Unnamed"),
		folderId,
		stateId: folderId ? "email-save-attachment-item" : "email-save-attachment"
	}, async ({folderId, name, dialog}) => {
		dialog.el?.mask?.();
		try {
			// the dialog asked before it replaces a file
			await attachmentServices.jmap("community/files/Files/addBlob", {folderId, blobId: part.blobId, name, replace: true});
			dialog.hide();
		} catch (e) {
			void Window.error(e);
		} finally {
			dialog.el?.unmask?.();
		}
	});
}

/**
 * Save an attachment in the folder of an item that the user picks, like a project or a contact
 */
async function saveToItem(part: EmailBodyPart) {
	const item = await attachmentServices.pickItem();
	if (!item) {
		return;
	}
	try {
		// a folder of the files module is a folder already
		const folderId = item.entity === "Folder"
			? Number(item.entityId)
			: (await attachmentServices.jmap("community/files/Files/entityFolder", {entity: item.entity, entityId: item.entityId})).folderId;
		saveToFolder(part, folderId);
	} catch (e) {
		void Window.error(e);
	}
}

/**
 * Copy an image to the clipboard, as PNG: browsers only accept that type for images
 */
async function copyImage(part: EmailBodyPart) {
	const response = await fetch(await client.getBlobURL(part.blobId));
	const bitmap = await createImageBitmap(await response.blob());
	const canvas = document.createElement("canvas");
	canvas.width = bitmap.width;
	canvas.height = bitmap.height;
	canvas.getContext("2d")!.drawImage(bitmap, 0, 0);
	const png = await new Promise<Blob>((resolve, reject) => canvas.toBlob(b => b ? resolve(b) : reject(new Error("The image could not be copied")), "image/png"));
	await navigator.clipboard.write([new ClipboardItem({"image/png": png})]);
}

/**
 * The icon of an attachment
 */
function iconOf(part: EmailBodyPart): string {
	const type = part.type.toLowerCase();
	if (type === "message/rfc822") {
		return "mail";
	}
	if (isImage(part)) {
		return "image";
	}
	if (type.startsWith("audio/")) {
		return "audio_file";
	}
	if (type.startsWith("video/")) {
		return "video_file";
	}
	if (type === "application/pdf") {
		return "picture_as_pdf";
	}
	return "attach_file";
}

/**
 * An attachment in the list of a message: a click opens it, the button next to it and a right click open its menu
 *
 * @param part
 * @param all The attachments of the message
 */
export function attachmentItem(part: EmailBodyPart, all: EmailBodyPart[]): Component {
	let attachmentMenu: Menu | undefined;
	const showMenu = () => {
		// the items depend on the modules, which are known when the menu is opened
		attachmentMenu ??= menu({isDropdown: true, removeOnClose: false});
		attachmentMenu.items.replace(...attachmentMenuItems(part));
		return attachmentMenu;
	};
	const moreButton = btn({
		icon: "more_vert",
		cls: "small",
		title: t("More options"),
		menu: menu({
			listeners: {
				beforeshow: ({target}) => {
					target.items.replace(...attachmentMenuItems(part));
				}
			}
		})
	});
	const item = comp({cls: "email-attachment hbox"},
		btn({
			icon: iconOf(part) as any,
			text: (part.name || t("Unnamed")) + " (" + Format.fileSize(part.size) + ")",
			title: part.name || "",
			handler: () => openAttachment(part, all)
		}),
		moreButton
	);
	item.el.addEventListener("contextmenu", (e) => {
		e.preventDefault();
		showMenu().showAt(e);
	});
	item.on("remove", () => attachmentMenu?.remove());
	return item;
}
