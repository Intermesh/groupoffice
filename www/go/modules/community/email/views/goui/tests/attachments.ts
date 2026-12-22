import {expect} from "chai";
import {menu} from "@intermesh/goui";
import {allAttachmentsButton, allAttachmentsMenuItems, attachmentItem, attachmentMenuItems, attachmentServices, replaceWithoutAttachments} from "../script/attachments.js";
import type {EmailBodyPart} from "../script/MessageBody.js";

const part = (blobId: string, name: string, type: string): EmailBodyPart =>
	({partId: blobId, blobId, size: 1024, name, type, cid: null, disposition: "attachment"});

describe("Attachments", () => {
	const saved = {...attachmentServices};
	let calls: any[];
	const pdf = part("b1", "report.pdf", "application/pdf");
	const photo = part("b2", "photo.jpg", "image/jpeg");
	const mail = part("b3", "forwarded.eml", "message/rfc822");
	const all = [pdf, photo, mail];

	beforeEach(() => {
		calls = [];
		Object.assign(attachmentServices, {
			open: async (item: any) => {
				calls.push(["open", item.blobId, item.name, item.mediaType, item.siblings.map((s: any) => s.blobId)]);
			},
			openWithMenu: () => menu({}),
			showMessageBlob: (blobId: string) => calls.push(["message", blobId]),
			download: async (blobId: string, name: string) => calls.push(["download", blobId, name]),
			pickFolder: async () => ({id: 9, path: "users/john"}),
			confirm: async () => true,
			destroyEmail: async (id: string) => calls.push(["destroy", id]),
			filesAvailable: () => true,
			saveAs: (config: any, save: (r: any) => void) => {
				calls.push(["saveAs", config.name, config.folderId]);
				save({folderId: 7, name: "renamed.pdf", dialog: {hide: () => calls.push(["hide"])}});
			},
			jmap: async (method: string, params: any) => {
				calls.push([method, params]);
				switch (method) {
					case "core/Blob/zip": return {blobId: "zip1", name: "Attachments.zip"};
					case "Email/withoutAttachments": return {blobId: "copy-blob", removed: 2};
					case "Email/get": return {list: [{mailboxIds: {"1": true}, keywords: {"$seen": true}, receivedAt: "2026-12-21T10:00:00Z"}]};
					case "Email/import": return {created: {copy: {id: "99"}}};
				}
				return {folderId: 42};
			},
			pickItem: async () => ({entity: "Project", entityId: "5"} as any),
			copyImage: async (p: EmailBodyPart) => calls.push(["copy", p.blobId])
		});
		(globalThis as any).ClipboardItem ??= class {};
	});

	afterEach(() => {
		Object.assign(attachmentServices, saved);
	});

	const menuTexts = (p: EmailBodyPart) => attachmentMenuItems(p).map(i => (i as any).text);
	const click = (p: EmailBodyPart, text: string) => {
		const item = attachmentMenuItems(p).find(i => (i as any).text === text)!;
		item.render(document.body);
		item.el.click();
		item.remove();
	};
	const flush = () => new Promise(r => setTimeout(r));

	it("Opens a file with the file handlers, with the other files of the message, and a message in a window", () => {
		const items = all.map(p => attachmentItem(p, all));
		items.forEach(i => {
			i.render(document.body);
			i.items.get(0)!.el.click();
			i.remove();
		});
		// the message isn't a file that a handler shows
		expect(calls).to.deep.equal([
			["open", "b1", "report.pdf", "application/pdf", ["b1", "b2"]],
			["open", "b2", "photo.jpg", "image/jpeg", ["b1", "b2"]],
			["message", "b3"]
		]);
	});

	it("Has a menu like the old module, with Open with, and Copy image only for images", () => {
		expect(menuTexts(pdf)).to.deep.equal(["Open with", "Download", "Save to personal folder", "Save to item"]);
		expect(menuTexts(photo)).to.deep.equal(["Open with", "Download", "Save to personal folder", "Save to item", "Copy image"]);
		attachmentServices.filesAvailable = () => false;
		expect(menuTexts(pdf), "without the files module").to.deep.equal(["Open with", "Download"]);
	});

	it("Has the menu of the file handlers in Open with, but not for a message", () => {
		const asked: any[] = [], handlersMenu = menu({});
		attachmentServices.openWithMenu = (item: any) => {
			asked.push([item.blobId, item.name, item.siblings.map((s: any) => s.blobId)]);
			return handlersMenu;
		};

		const openWith = attachmentMenuItems(photo, all)[0] as any;
		expect(openWith.menu).to.equal(handlersMenu);
		expect(asked).to.deep.equal([["b2", "photo.jpg", ["b1", "b2"]]]);

		expect(menuTexts(mail)).to.deep.equal(["Download", "Save to personal folder", "Save to item"]);
		expect(asked.length).to.equal(1);
	});

	it("Saves to the folder and name that the user picked, replacing after the dialog asked", async () => {
		click(pdf, "Save to personal folder");
		await flush();
		expect(calls).to.deep.equal([
			["saveAs", "report.pdf", undefined],
			["community/files/Files/addBlob", {folderId: 7, blobId: "b1", name: "renamed.pdf", replace: true}],
			["hide"]
		]);
	});

	it("Saves to the folder of an item", async () => {
		click(pdf, "Save to item");
		await flush();
		expect(calls.slice(0, 2)).to.deep.equal([
			["community/files/Files/entityFolder", {entity: "Project", entityId: "5"}],
			["saveAs", "report.pdf", 42]
		]);
	});

	it("Keeps the dialog open when saving fails", async () => {
		attachmentServices.jmap = async () => {
			throw new Error("Quota exceeded");
		};
		click(pdf, "Save to personal folder");
		await flush();
		expect(calls.map(c => c[0])).to.not.include("hide");
		document.querySelectorAll(".goui-window").forEach(w => w.remove());
	});

	it("Downloads and copies an image", async () => {
		click(photo, "Download");
		click(photo, "Copy image");
		await flush();
		expect(calls).to.deep.equal([["download", "b2", "photo.jpg"], ["copy", "b2"]]);
	});

	const clickAll = (parts: EmailBodyPart[], text: string, options = {}) => {
		const item = allAttachmentsMenuItems(parts, options).find(i => (i as any).text === text)!;
		item.render(document.body);
		item.el.click();
		item.remove();
	};
	const allTexts = (parts: EmailBodyPart[], options = {}) => allAttachmentsMenuItems(parts, options).map(i => (i as any).text);

	it("Has a menu of all attachments like the old module, deleting only for a stored message", () => {
		expect(allTexts([pdf, photo], {emailId: "5"})).to.deep.equal(["Download all as zipfile", "Delete all attachments", "Save all to personal folder", "Save all to item"]);
		expect(allTexts([pdf]), "no zip of one file, no delete without a message").to.deep.equal(["Save all to personal folder", "Save all to item"]);
		attachmentServices.filesAvailable = () => false;
		expect(allAttachmentsButton([pdf]).hidden, "an empty menu").to.equal(true);
	});

	it("Downloads all as a zip file", async () => {
		clickAll([pdf, photo], "Download all as zipfile");
		await flush();
		expect(calls).to.deep.equal([
			["core/Blob/zip", {blobIds: ["b1", "b2"], name: "Attachments"}],
			["download", "zip1", "Attachments.zip"]
		]);
	});

	it("Saves all to the picked folder and to the folder of an item", async () => {
		clickAll([pdf, photo], "Save all to personal folder");
		await flush();
		clickAll([pdf], "Save all to item");
		await flush();
		expect(calls).to.deep.equal([
			["community/files/Files/addBlob", {folderId: 9, blobId: "b1", name: "report.pdf"}],
			["community/files/Files/addBlob", {folderId: 9, blobId: "b2", name: "photo.jpg"}],
			["community/files/Files/entityFolder", {entity: "Project", entityId: "5"}],
			["community/files/Files/addBlob", {folderId: 42, blobId: "b1", name: "report.pdf"}]
		]);
	});

	it("Replaces the message by a copy without attachments, in the same mailboxes, and destroys it after", async () => {
		const deleted: string[] = [];
		clickAll([pdf, photo], "Delete all attachments", {emailId: "5", onDeleted: (id: string) => deleted.push(id)});
		await flush();
		expect(calls.map(c => c[0])).to.deep.equal(["Email/withoutAttachments", "Email/get", "Email/import", "destroy"]);
		expect(calls[2][1]).to.deep.equal({emails: {copy: {blobId: "copy-blob", mailboxIds: {"1": true}, keywords: {"$seen": true}, receivedAt: "2026-12-21T10:00:00Z"}}});
		expect(calls[3]).to.deep.equal(["destroy", "5"]);
		expect(deleted).to.deep.equal(["99"]);
	});

	it("Keeps the message when the copy can't be added, and asks first", async () => {
		const jmap = attachmentServices.jmap;
		attachmentServices.jmap = async (method: string, params: any) => method === "Email/import"
			? {notCreated: {copy: {description: "Over quota"}}}
			: jmap(method, params);
		let error: unknown;
		try {
			await replaceWithoutAttachments("5");
		} catch (e) {
			error = e;
		}
		expect(error).to.equal("Over quota");
		expect(calls.map(c => c[0])).to.not.include("destroy");

		calls = [];
		attachmentServices.confirm = async () => false;
		clickAll([pdf], "Delete all attachments", {emailId: "5"});
		await flush();
		expect(calls, "nothing without confirming").to.deep.equal([]);
	});
});
