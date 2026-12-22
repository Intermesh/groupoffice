import {expect} from "chai";
import {Button} from "@intermesh/goui";
import {client, files} from "@intermesh/groupoffice-core";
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

	describe("autosave", () => {
		let calls: any[];
		let jmap: any;
		let created: number;

		beforeEach(() => {
			calls = [];
			created = 0;
			jmap = client.jmap;
			(client as any).jmap = async (method: string, params: any) => {
				calls.push([method, params]);
				if (params.create) {
					return {created: {draft: {id: "d" + (++created)}}};
				}
				return {};
			};
			(composer as any).mailboxes = async () => ({drafts: {id: "m1"}});
			(composer as any).replaceDraft = async (id: string) => { (composer as any).draftId = id; };
		});

		afterEach(() => {
			(client as any).jmap = jmap;
		});

		const c = () => composer as any;

		it("Saves a changed message without asking, and nothing when it didn't change", async () => {
			c().savedState = c().state();
			await c().autosave();
			expect(calls).to.have.length(0);

			c().subjectField.value = "Plans";
			await c().autosave();
			expect(calls).to.have.length(1);
			expect(calls[0][1].create.draft.subject).to.equal("Plans");
			expect(c().savedState).to.equal(c().state());
			expect(c().autosaveStatus.text).to.match(/./);
		});

		it("Leaves what is typed in an address field, while the user may still be typing", async () => {
			let typed = 0;
			c().toField.addTyped = () => typed++;
			c().subjectField.value = "Plans";
			await c().autosave();
			expect(typed).to.equal(0);
		});

		it("Doesn't save after sending started, and drops a draft that was being saved", async () => {
			c().subjectField.value = "Plans";
			const saving = c().saveDraft(false);
			c().sending = true;
			expect(await saving).to.equal(false);
			expect(calls.map(([, params]) => Object.keys(params)[0])).to.deep.equal(["create", "destroy"]);
			expect(calls[1][1].destroy).to.deep.equal(["d1"]);

			calls = [];
			c().subjectField.value = "More plans";
			await c().autosave();
			expect(calls).to.have.length(0);
		});

		it("Saves after the user stopped typing, and at least once a minute while typing", () => {
			const timers: number[] = [];
			const setTimeout = globalThis.setTimeout;
			(globalThis as any).setTimeout = (_fn: () => void, delay: number) => timers.push(delay);
			try {
				Object.defineProperty(composer, "rendered", {value: true, configurable: true});
				c().subjectField.value = "Plans";
				c().scheduleAutosave();
				c().changedSince = Date.now() - 58000;
				c().scheduleAutosave();
				c().changedSince = Date.now() - 70000;
				c().scheduleAutosave();
			} finally {
				(globalThis as any).setTimeout = setTimeout;
				delete (composer as any).rendered;
			}
			expect(timers[0]).to.equal(5000);
			expect(timers[1]).to.be.within(1900, 2000);
			expect(timers[2]).to.equal(0);
		});
	});
});
