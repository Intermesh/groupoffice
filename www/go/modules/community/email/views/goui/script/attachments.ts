import {btn, Button, comp, Component, EntityID, Format, menu, Menu, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {client, FileHandlerItem, fileHandlers, files, isViewableImage, Search, SelectSearchWindow} from "@intermesh/groupoffice-core";
import type {EmailBodyPart} from "./MessageBody.js";
import {showMessageBlob} from "./MessageWindow.js";
import {emailDS} from "./Index.js";

/**
 * What the attachments do outside the browser page. Tests replace the functions.
 */
export const attachmentServices = {
	open: (item: FileHandlerItem) => fileHandlers.openWith(item),
	openWithMenu: (item: FileHandlerItem): Menu => fileHandlers.openWithMenu(item),
	showMessageBlob: (blobId: string) => void showMessageBlob(blobId),
	download: (blobId: string, name: string) => client.downloadBlobId(blobId, name),
	filesAvailable: () => files.isAvailable(),
	saveAs: files.saveAs.bind(files),
	pickFolder: files.pickFolder.bind(files),
	confirm: (text: string, title: string) => Window.confirm(text, title),
	destroyEmail: async (id: EntityID) => {
		await emailDS.destroy(id);
		// the copy that Email/import added
		void emailDS.updateFromServer();
	},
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
 * An attachment as the file handlers of GroupOffice core open it: read-only, as it has no file to save to
 *
 * @param part The attachment
 * @param all The attachments of the message, for browsing through the images
 */
function handlerItem(part: EmailBodyPart, all: EmailBodyPart[] = []): FileHandlerItem {
	const item = (p: EmailBodyPart): FileHandlerItem => ({name: p.name || t("Unnamed"), blobId: p.blobId, mediaType: p.type, size: p.size});
	return {...item(part), siblings: all.filter(p => !isMessage(p)).map(item)};
}

function isMessage(part: EmailBodyPart) {
	return part.type.toLowerCase() === "message/rfc822";
}

function isImage(part: EmailBodyPart) {
	return isViewableImage({name: part.name ?? "", mediaType: part.type});
}

/**
 * Open an attachment with its default action: a message in a message window, other files with the default file
 * handler of GroupOffice core, like the image viewer, a player, an office editor or the browser
 *
 * @param part The attachment
 * @param all The attachments of the message, for browsing through the images
 */
export function openAttachment(part: EmailBodyPart, all: EmailBodyPart[]) {
	if (isMessage(part)) {
		attachmentServices.showMessageBlob(part.blobId);
		return;
	}
	// the handlers show their own errors
	void attachmentServices.open(handlerItem(part, all));
}

/**
 * The items of the menu of an attachment, like in the old e-mail module. "Open with" has the file handlers of
 * GroupOffice core. A message has none: it opens in a message window.
 *
 * @param part The attachment
 * @param all The attachments of the message, for browsing through the images
 */
export function attachmentMenuItems(part: EmailBodyPart, all: EmailBodyPart[] = []): Component[] {
	const items: Component[] = [];
	if (!isMessage(part)) {
		items.push(btn({icon: "open_in_new", text: t("Open with"), menu: attachmentServices.openWithMenu(handlerItem(part, all))}));
	}
	items.push(
		btn({icon: "download", text: t("Download"), handler: () => void attachmentServices.download(part.blobId, part.name || t("Unnamed"))})
	);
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
 * Let the user pick an item, like a project or a contact, and give the folder of it
 *
 * @return The folder ID, undefined when the user picked nothing
 */
async function pickItemFolder(): Promise<number | undefined> {
	const item = await attachmentServices.pickItem();
	if (!item) {
		return undefined;
	}
	// a folder of the files module is a folder already
	return item.entity === "Folder"
		? Number(item.entityId)
		: (await attachmentServices.jmap("community/files/Files/entityFolder", {entity: item.entity, entityId: item.entityId})).folderId;
}

/**
 * Save an attachment in the folder of an item that the user picks, like a project or a contact
 */
async function saveToItem(part: EmailBodyPart) {
	try {
		const folderId = await pickItemFolder();
		if (folderId) {
			saveToFolder(part, folderId);
		}
	} catch (e) {
		void Window.error(e);
	}
}

/**
 * Save attachments in a folder. A file with the same name is kept: the attachment gets a free name, like
 * "name (1).pdf", as the old e-mail module did.
 */
async function saveAll(parts: EmailBodyPart[], folderId: number) {
	for (const part of parts) {
		await attachmentServices.jmap("community/files/Files/addBlob", {folderId, blobId: part.blobId, name: part.name || t("Unnamed")});
	}
}

/**
 * Replace a message by a copy without its attachments, in the same mailboxes with the same keywords and date
 *
 * @return The ID of the copy, undefined when the message had no attachments
 */
export async function replaceWithoutAttachments(emailId: EntityID): Promise<EntityID | undefined> {
	const {blobId} = await attachmentServices.jmap("Email/withoutAttachments", {emailId});
	if (!blobId) {
		return undefined;
	}
	const {list} = await attachmentServices.jmap("Email/get", {ids: [emailId], properties: ["mailboxIds", "keywords", "receivedAt"]});
	if (!list[0]) {
		throw t("The message isn't on the mail server anymore.");
	}
	const {mailboxIds, keywords, receivedAt} = list[0];
	const result = await attachmentServices.jmap("Email/import", {emails: {copy: {blobId, mailboxIds, keywords, receivedAt}}});
	const copy = result.created?.copy;
	if (!copy) {
		throw result.notCreated?.copy?.description ?? t("The message could not be saved");
	}
	// only when the copy is there
	await attachmentServices.destroyEmail(emailId);
	return copy.id;
}

/**
 * What can be done with all attachments of a message
 */
export interface AllAttachmentsOptions {
	/**
	 * The stored message, when the user may replace it by a copy without the attachments. Not for a message that a
	 * reader showed, like a decrypted one.
	 */
	emailId?: EntityID,
	/** Called with the ID of the copy without attachments */
	onDeleted?: (emailId: EntityID) => void
}

/**
 * The items of the menu of all attachments of a message, like in the old e-mail module
 *
 * @param parts The attachments
 * @param options
 */
export function allAttachmentsMenuItems(parts: EmailBodyPart[], options: AllAttachmentsOptions = {}): Component[] {
	const failed = (e: unknown) => void Window.error(e);
	const items: Component[] = [];
	if (parts.length > 1) {
		items.push(btn({
			icon: "folder_zip",
			text: t("Download all as zipfile"),
			handler: async () => {
				try {
					const zip = await attachmentServices.jmap("core/Blob/zip", {blobIds: parts.map(p => p.blobId), name: t("Attachments")});
					await attachmentServices.download(zip.blobId, zip.name);
				} catch (e) {
					failed(e);
				}
			}
		}));
	}
	if (options.emailId !== undefined) {
		const emailId = options.emailId;
		items.push(btn({
			icon: "delete",
			text: t("Delete all attachments"),
			handler: async () => {
				if (!await attachmentServices.confirm(t("Are you sure that you wish to remove all attachments from this email message?"), t("Delete all attachments"))) {
					return;
				}
				try {
					const copyId = await replaceWithoutAttachments(emailId);
					if (copyId !== undefined) {
						options.onDeleted?.(copyId);
					}
				} catch (e) {
					failed(e);
				}
			}
		}));
	}
	if (attachmentServices.filesAvailable()) {
		items.push(
			btn({
				icon: "save",
				text: t("Save all to personal folder"),
				handler: async () => {
					try {
						const folder = await attachmentServices.pickFolder();
						if (folder?.id) {
							await saveAll(parts, folder.id);
						}
					} catch (e) {
						failed(e);
					}
				}
			}),
			btn({
				icon: "save",
				text: t("Save all to item"),
				handler: async () => {
					try {
						const folderId = await pickItemFolder();
						if (folderId) {
							await saveAll(parts, folderId);
						}
					} catch (e) {
						failed(e);
					}
				}
			})
		);
	}
	return items;
}

/**
 * The button with the menu of all attachments, hidden when the menu would be empty
 */
export function allAttachmentsButton(parts: EmailBodyPart[], options: AllAttachmentsOptions = {}): Button {
	const items = allAttachmentsMenuItems(parts, options);
	return btn({
		icon: "more_horiz",
		cls: "email-all-attachments",
		title: t("All attachments"),
		hidden: !items.length,
		menu: menu({}, ...items)
	});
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
	if (isMessage(part)) {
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
		attachmentMenu.items.replace(...attachmentMenuItems(part, all));
		return attachmentMenu;
	};
	const moreButton = btn({
		icon: "more_vert",
		cls: "small",
		title: t("More options"),
		menu: menu({
			listeners: {
				beforeshow: ({target}) => {
					target.items.replace(...attachmentMenuItems(part, all));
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
