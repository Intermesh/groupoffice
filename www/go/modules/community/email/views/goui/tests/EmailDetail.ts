import {expect} from "chai";
import {Button, comp, Menu, root} from "@intermesh/goui";
import {activeItem, client, listenToMailtoLinks, modules, sharedAddressMenu} from "@intermesh/groupoffice-core";
import {EmailDetail, MESSAGE_DETAILS} from "../script/EmailDetail.js";
import {emailAccountDS, emailDS, mailboxDS, threadDS} from "../script/Index.js";

describe("EmailDetail", () => {
	const rights = {mayReadItems: true, mayAddItems: true, mayRemoveItems: true, maySetSeen: true, maySetKeywords: true, mayCreateChild: true, mayRename: true, mayDelete: true, maySubmit: true};
	const mailboxes = [
		{id: "1", name: "Inbox", role: "inbox", myRights: rights},
		{id: "2", name: "Sent", role: "sent", myRights: rights},
		{id: "3", name: "Trash", role: "trash", myRights: rights}
	];
	const message = (id: string, receivedAt: string, mailboxId: string, seen = true) => ({
		id, threadId: "9", emailAccountId: "1", mailboxIds: {[mailboxId]: true}, keywords: seen ? {"$seen": true} : {},
		from: [{name: "Sender " + id, email: id + "@example.com"}], to: null, cc: null, bcc: null, replyTo: null,
		messageId: null, inReplyTo: null, references: null, subject: "Plan", receivedAt, sentAt: null, size: 10,
		hasAttachment: false, preview: "Preview " + id, blobId: "b" + id, permissionLevel: 50
	});

	const saved: Record<string, any> = {};
	let emails: Record<string, any>;
	/** The messages whose body was loaded, and the patches of Email/set */
	let bodies: string[], updates: [string, any][];
	let detail: EmailDetail;

	beforeEach(() => {
		emails = {
			"10": message("10", "2026-12-01T10:00:00Z", "1"),
			"11": message("11", "2026-12-02T10:00:00Z", "2"),
			"12": message("12", "2026-12-03T10:00:00Z", "3"),
			"13": message("13", "2026-12-04T10:00:00Z", "1", false)
		};
		bodies = [];
		updates = [];
		Object.assign(saved, {
			emailSingle: emailDS.single, emailGet: emailDS.get, emailUpdate: emailDS.update, threadSingle: threadDS.single,
			mailboxQuery: mailboxDS.query, mailboxGet: mailboxDS.get, jmap: client.jmap, getExtensions: modules.getExtensions,
			set: activeItem.set, raf: (globalThis as any).requestAnimationFrame, scroll: (Element.prototype as any).scrollIntoView,
			parser: (globalThis as any).DOMParser, accountSingle: emailAccountDS.single
		});
		(emailAccountDS as any).single = async () => ({id: "1", labels: [{keyword: "$label1", name: "Important", color: "FF5959"}]});
		(emailDS as any).single = async (id: string) => emails[id];
		(emailDS as any).get = async (ids: string[]) => ({list: ids.map(id => emails[id])});
		(emailDS as any).update = async (id: string, patch: any) => {
			updates.push([id, patch]);
		};
		(threadDS as any).single = async () => ({id: "9", emailIds: Object.keys(emails)});
		(mailboxDS as any).query = async () => ({ids: mailboxes.map(m => m.id)});
		(mailboxDS as any).get = async () => ({list: mailboxes});
		(client as any).jmap = async (method: string, params: any) => {
			bodies.push(...params.ids);
			return {list: [{htmlBody: [], attachments: [], bodyValues: {}}]};
		};
		(modules as any).getExtensions = () => [];
		(activeItem as any).set = () => {};
		(globalThis as any).requestAnimationFrame = (fn: () => void) => fn();
		(Element.prototype as any).scrollIntoView = () => {};
		// jsdom has it, jsdom-global doesn't expose it; MessageBody parses the body with it
		(globalThis as any).DOMParser = (window as any).DOMParser;

		detail = new EmailDetail();
		root.items.add(detail);
	});

	afterEach(() => {
		detail.remove();
		Object.assign(emailDS, {single: saved.emailSingle, get: saved.emailGet, update: saved.emailUpdate});
		(threadDS as any).single = saved.threadSingle;
		Object.assign(mailboxDS, {query: saved.mailboxQuery, get: saved.mailboxGet});
		(client as any).jmap = saved.jmap;
		(modules as any).getExtensions = saved.getExtensions;
		(activeItem as any).set = saved.set;
		(globalThis as any).requestAnimationFrame = saved.raf;
		(Element.prototype as any).scrollIntoView = saved.scroll;
		(globalThis as any).DOMParser = saved.parser;
		(emailAccountDS as any).single = saved.accountSingle;
	});

	const cards = () => Array.from(detail.el.querySelectorAll<HTMLElement>(".email-message"));
	const senders = () => cards().map(c => c.querySelector<HTMLElement>(".email-message-from")!.innerText);
	const expanded = () => cards().map(c => c.classList.contains("expanded"));

	it("Shows the messages of the thread oldest first, with only the opened one expanded", async () => {
		await detail.load("11");
		expect(senders()).to.deep.equal(["Sender 10", "Sender 11", "Sender 13"], "Not the message in the trash");
		expect(expanded()).to.deep.equal([false, true, false]);
		expect(cards()[1].classList.contains("active")).to.equal(true);
		expect(bodies).to.deep.equal(["11"], "Only the body of the opened message is loaded");
		expect(cards()[0].querySelector<HTMLElement>(".email-message-preview")!.innerText).to.equal("Preview 10");
	});

	it("Shows the attachment icon in the line of the messages with attachments", async () => {
		emails["10"].hasAttachment = true;
		await detail.load("11");
		const icons = cards().map(c => !c.querySelector<HTMLElement>(".email-message-attachment")!.hidden);
		expect(icons).to.deep.equal([true, false, false]);
	});

	it("Shows what other modules add under the headers of an expanded message, once", async () => {
		const called: string[] = [];
		(modules as any).getExtensions = (point: string) => point === MESSAGE_DETAILS ? [
			(email: any) => {
				called.push(email.id);
				return comp({cls: "test-links", text: "Linked to " + email.id});
			},
			() => undefined,
			() => {
				throw new Error("A broken module");
			}
		] : [];
		await detail.load("11");
		const details = cards()[1].querySelector<HTMLElement>(".email-message-details")!;
		expect(details.querySelector<HTMLElement>(".test-links")!.innerText).to.equal("Linked to 11");
		expect(details.children[1].classList.contains("test-links"), "right under the headers").to.equal(true);
		expect(called, "not for the collapsed messages").to.deep.equal(["11"]);

		cards()[1].querySelector<HTMLElement>(".email-message-summary")!.click();
		cards()[1].querySelector<HTMLElement>(".email-message-summary")!.click();
		expect(called, "not again when it's expanded again").to.deep.equal(["11"]);
	});

	it("Expands an older message on a click, loads its body and acts on it", async () => {
		await detail.load("11");
		cards()[0].querySelector<HTMLElement>(".email-message-summary")!.click();
		expect(expanded()).to.deep.equal([true, true, false]);
		expect(cards()[0].classList.contains("active")).to.equal(true);
		expect(cards()[1].classList.contains("active")).to.equal(false);
		expect(bodies).to.deep.equal(["11", "10"]);
	});

	it("Flags and labels the message from one menu", async () => {
		await detail.load("11");
		const button = (detail as any).labelButton as Button;
		expect(button.disabled).to.equal(false);
		expect(button.icon).to.equal("label");

		const labelMenu = button.menu as Menu;
		(detail as any).updateLabelMenu(labelMenu);
		const items = labelMenu.items.getArray().filter(i => i instanceof Button) as Button[];
		expect(items.map(i => i.text)).to.deep.equal(["Flag", "Important"]);

		await (items[0].handler as any)(items[0], new MouseEvent("click"));
		await (items[1].handler as any)(items[1], new MouseEvent("click"));
		expect(updates).to.deep.equal([["11", {"keywords/$flagged": true}], ["11", {"keywords/$label1": true}]]);
		expect(button.icon).to.equal("flag", "a flagged message shows the flag");
		const chips = () => Array.from(detail.el.querySelectorAll<HTMLElement>(".email-subject .email-label-chip")).map(c => c.innerText);
		expect(chips(), "the label after the subject").to.deep.equal(["Important"]);

		(detail as any).updateLabelMenu(labelMenu);
		const again = labelMenu.items.getArray().filter(i => i instanceof Button) as Button[];
		expect(again.map(i => [i.text, i.icon])).to.deep.equal([["Remove flag", "flag"], ["Important", "check"]]);

		await (again[1].handler as any)(again[1], new MouseEvent("click"));
		expect(chips(), "removed").to.deep.equal([]);

		// the labels of the message that becomes active
		emails["10"].keywords = {"$label1": true};
		cards()[0].querySelector<HTMLElement>(".email-message-summary")!.click();
		expect(chips()).to.deep.equal(["Important"]);
	});

	it("Marks an unread message as read when it's expanded", async () => {
		await detail.load("11");
		expect(updates).to.deep.equal([]);
		cards()[2].querySelector<HTMLElement>(".email-message-summary")!.click();
		expect(updates).to.deep.equal([["13", {"keywords/$seen": true}]]);
	});

	it("Collapses an expanded message on a click, and expands it again", async () => {
		await detail.load("11");
		const summary = cards()[1].querySelector<HTMLElement>(".email-message-summary")!;
		summary.click();
		expect(expanded()).to.deep.equal([false, false, false]);
		expect(cards()[1].querySelector<HTMLElement>(".email-message-preview")!.hidden).to.equal(false);
		summary.click();
		expect(expanded()).to.deep.equal([false, true, false]);
		expect(bodies).to.deep.equal(["11"], "The body is loaded once");
	});

	it("Makes an expanded message that isn't active the active one on a click, instead of collapsing it", async () => {
		await detail.load("11");
		const first = cards()[0].querySelector<HTMLElement>(".email-message-summary")!;
		first.click();
		cards()[1].querySelector<HTMLElement>(".email-message-summary")!.click();
		expect(expanded()).to.deep.equal([true, true, false]);
		expect(cards()[1].classList.contains("active")).to.equal(true);
		first.click();
		expect(expanded()).to.deep.equal([true, true, false]);
		expect(cards()[0].classList.contains("active")).to.equal(true);
		first.click();
		expect(expanded()).to.deep.equal([false, true, false], "the active message collapses");
	});

	it("Shows only the opened message without threads, and doesn't collapse it", async () => {
		detail.showThread = false;
		await detail.load("11");
		expect(senders()).to.deep.equal(["Sender 11"]);
		cards()[0].querySelector<HTMLElement>(".email-message-summary")!.click();
		expect(expanded()).to.deep.equal([true]);
	});

	it("Shows the addresses as links that open the menu of the address", async () => {
		const searched: string[] = [];
		detail.searchSender = (email) => searched.push(email);
		await detail.load("11");
		const link = cards()[1].querySelector<HTMLElement>(".email-message-details .go-address-link")!;
		expect(link.innerText).to.equal("Sender 11 <11@example.com>");
		// GroupOffice's Main listens to the mailto links of the page
		const stop = listenToMailtoLinks();
		link.dispatchEvent(new MouseEvent("click", {bubbles: true, cancelable: true}));
		stop();
		const menu = sharedAddressMenu();
		const texts = menu.items.getArray().map(i => (i as Button).text);
		expect(texts.slice(0, 3)).to.deep.equal(["Compose", "Search through GroupOffice", "Messages from this sender"]);
		const own = menu.items.getArray()[2] as Button;
		own.handler!.call(own, own, new MouseEvent("click"));
		expect(searched).to.deep.equal(["11@example.com"]);
		menu.close();
	});

	it("Searches the messages from the sender of the active message", async () => {
		const searched: string[] = [];
		const more = () => (detail as any).moreMenu.items.find((i: any) => i.text == "Messages from this sender");
		await detail.load("11");
		expect(more(), "not without a search").to.equal(undefined);

		detail.searchSender = (email) => searched.push(email);
		await detail.load("11");
		more().handler(more(), new MouseEvent("click"));
		expect(searched).to.deep.equal(["11@example.com"]);
	});

	it("Shows the messages in the trash when the opened message is there", async () => {
		await detail.load("12");
		expect(senders()).to.deep.equal(["Sender 10", "Sender 11", "Sender 12", "Sender 13"]);
		expect(expanded()).to.deep.equal([false, false, true, false]);
	});
});
