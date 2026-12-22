import {expect} from "chai";
import {attachmentItem, attachmentMenuItems, attachmentServices} from "../script/attachments.js";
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
			openBlob: async (blob: EmailBodyPart, others: EmailBodyPart[]) => {
				calls.push(["open", blob.blobId, others.length]);
				return "browser";
			},
			showMessageBlob: (blobId: string) => calls.push(["message", blobId]),
			download: async (p: EmailBodyPart) => calls.push(["download", p.blobId]),
			filesAvailable: () => true,
			saveAs: (config: any, save: (r: any) => void) => {
				calls.push(["saveAs", config.name, config.folderId]);
				save({folderId: 7, name: "renamed.pdf", dialog: {hide: () => calls.push(["hide"])}});
			},
			jmap: async (method: string, params: any) => {
				calls.push([method, params]);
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

	it("Opens a file with its default action, with the other attachments, and a message in a window", () => {
		const items = all.map(p => attachmentItem(p, all));
		items.forEach(i => {
			i.render(document.body);
			i.items.get(0)!.el.click();
			i.remove();
		});
		expect(calls).to.deep.equal([["open", "b1", 3], ["open", "b2", 3], ["message", "b3"]]);
	});

	it("Has a menu like the old module, without Open with, and Copy image only for images", () => {
		expect(menuTexts(pdf)).to.deep.equal(["Download", "Save to personal folder", "Save to item"]);
		expect(menuTexts(photo)).to.deep.equal(["Download", "Save to personal folder", "Save to item", "Copy image"]);
		attachmentServices.filesAvailable = () => false;
		expect(menuTexts(pdf), "without the files module").to.deep.equal(["Download"]);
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
		expect(calls).to.deep.equal([["download", "b2"], ["copy", "b2"]]);
	});
});
