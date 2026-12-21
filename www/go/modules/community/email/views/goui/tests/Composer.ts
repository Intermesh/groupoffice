import {expect} from "chai";
import {Button} from "@intermesh/goui";
import {files} from "@intermesh/groupoffice-core";
import {Composer} from "../script/Composer.js";

describe("Composer", () => {
	let composer: Composer;
	const execCommand = (document as any).execCommand;
	const {isAvailable, pickBlobs} = files;
	let filesModule: boolean;

	before(() => {
		// jsdom has no execCommand, which the editor calls when it's made
		(document as any).execCommand = () => false;
	});

	after(() => {
		(document as any).execCommand = execCommand;
		Object.assign(files, {isAvailable, pickBlobs});
	});

	beforeEach(() => {
		filesModule = true;
		files.isAvailable = () => filesModule;
		files.pickBlobs = async () => [{blobId: "b1", name: "report.pdf", size: 100, type: "application/pdf"}, {blobId: "b2", name: "notes"}];
		composer = new Composer();
		(composer as any).identity = () => ({name: "Me", email: "me@example.com"});
	});

	afterEach(() => {
		// a window that wasn't shown has nothing to remove
		if (composer?.rendered) {
			composer.remove();
		}
	});

	it("Adds picked people once", () => {
		const to = (composer as any).toField;
		to.value = [{name: null, email: "alice@example.com"}];
		to.addAddresses([{name: "Alice", email: "ALICE@example.com"}, {name: "Bob", email: "bob@example.com"}, {name: "Bob", email: "bob@example.com"}]);
		expect(to.addresses()).to.deep.equal([{name: null, email: "alice@example.com"}, {name: "Bob", email: "bob@example.com"}]);
	});

	it("Has a button to pick people on each address field", () => {
		for (const field of ["toField", "ccField", "bccField"]) {
			const buttons = (composer as any)[field].buttons as Button[];
			expect(buttons.map(b => b.icon), field).to.deep.equal(["person_add"]);
		}
	});

	it("Puts the priority and the read notification in the draft, and counts them as a change", () => {
		const state = (composer as any).state();
		expect((composer as any).draft()).to.include({priority: "3", readNotification: false});

		(composer as any).setPriority("1");
		(composer as any).readNotificationButton.handler((composer as any).readNotificationButton, new MouseEvent("click"));
		expect((composer as any).draft()).to.include({priority: "1", readNotification: true});
		expect((composer as any).state()).to.not.equal(state);
		expect((composer as any).priorityButton.el.classList.contains("accent")).to.equal(true);
	});

	it("Attaches files of GroupOffice", async () => {
		const attach = (composer as any).attachButton() as Button;
		const fromGroupOffice = attach.menu!.items.find(i => i instanceof Button && i.text == "From GroupOffice") as Button;
		await (composer as any).pickGroupOfficeFiles();
		expect(fromGroupOffice).to.not.equal(undefined);
		expect((composer as any).attachments).to.deep.equal([
			{blobId: "b1", type: "application/pdf", name: "report.pdf", size: 100, disposition: "attachment"},
			{blobId: "b2", type: "application/octet-stream", name: "notes", size: undefined, disposition: "attachment"}
		]);

		filesModule = false;
		expect(((composer as any).attachButton() as Button).menu, "only from the device").to.equal(undefined);
	});

	it("Sends on Ctrl+Enter and Cmd+Enter, not on Enter", () => {
		let sent = 0;
		(composer as any).send = async () => {
			sent++;
		};
		composer.render(document.body);
		const subject = (composer as any).subjectField.el as HTMLElement;
		subject.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", bubbles: true}));
		expect(sent).to.equal(0);
		const ctrl = new KeyboardEvent("keydown", {key: "Enter", ctrlKey: true, bubbles: true, cancelable: true});
		subject.dispatchEvent(ctrl);
		subject.dispatchEvent(new KeyboardEvent("keydown", {key: "Enter", metaKey: true, bubbles: true}));
		expect(sent).to.equal(2);
		expect(ctrl.defaultPrevented).to.equal(true);
	});
});
