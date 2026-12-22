import {expect} from "chai";
import {root} from "@intermesh/goui";
import {client, modules} from "@intermesh/groupoffice-core";
import {MESSAGE_INVITATIONS, MessageBody} from "../script/MessageBody.js";

describe("MessageBody", () => {
	const saved: Record<string, any> = {};
	let body: MessageBody;
	let email: any;

	const html = '<div>Thanks, see you then</div>'
		+ '<div class="gmail_quote">On Mon, 21 Dec 2026 at 10:00, John &lt;john@example.com&gt; wrote:'
		+ '<blockquote>Shall we meet on Tuesday?</blockquote></div>';

	beforeEach(() => {
		Object.assign(saved, {jmap: client.jmap, getExtensions: modules.getExtensions, parser: (globalThis as any).DOMParser});
		(globalThis as any).DOMParser = (window as any).DOMParser;
		(client as any).jmap = async () => ({list: [email]});
		email = {
			inReplyTo: ["question@example.com"],
			htmlBody: [{partId: "1", blobId: "b1", size: 10, name: null, type: "text/html", cid: null, disposition: null}],
			attachments: [],
			bodyValues: {"1": {value: html, isTruncated: false}}
		};
		body = new MessageBody();
		root.items.add(body);
	});

	afterEach(() => {
		body.remove();
		(client as any).jmap = saved.jmap;
		(modules as any).getExtensions = saved.getExtensions;
		(globalThis as any).DOMParser = saved.parser;
	});

	const frame = () => body.el.querySelector<HTMLIFrameElement>("iframe")!.srcdoc;
	const quoteButton = () => body.el.querySelector<HTMLElement>(".email-quote-button")!;

	it("Hides the quote of a reply until the button shows it", async () => {
		await body.load("5");
		expect(frame()).to.contain("Thanks, see you then");
		expect(frame()).to.not.contain("Shall we meet");
		expect(quoteButton().hidden).to.equal(false);

		quoteButton().click();
		expect(frame()).to.contain("Shall we meet");
		expect(quoteButton().hidden).to.equal(true);
	});

	it("Shows all of a message that isn't a reply, like a forward", async () => {
		email.inReplyTo = null;
		await body.load("5");
		expect(frame()).to.contain("Shall we meet");
		expect(quoteButton().hidden).to.equal(true);
	});

	it("Shows a reply without a quote as it is", async () => {
		email.bodyValues["1"].value = "<div>Thanks</div>";
		await body.load("5");
		expect(frame()).to.contain("Thanks");
		expect(quoteButton().hidden).to.equal(true);
	});

	describe("Invitations", () => {
		const ics = {partId: "2", blobId: "b2", size: 10, name: "invite.ics", type: "application/octet-stream", cid: null, disposition: "attachment"};
		let calls: {method: string, params: any}[];
		let shown: any[];
		const invitationBar = () => body.el.querySelector<HTMLElement>(".email-invitation")!;

		beforeEach(() => {
			calls = [];
			shown = [];
			(client as any).jmap = async (method: string, params: any) => {
				calls.push({method, params});
				return method === "Email/invitation" ? {itip: {method: "REQUEST"}} : {list: [email]};
			};
			(modules as any).getExtensions = (point: string) => point === MESSAGE_INVITATIONS ? [async (itip: any) => {
				shown.push(itip);
				const el = document.createElement("div");
				el.textContent = "Invitation bar";
				return el;
			}] : [];
		});

		const invitationCalls = () => calls.filter(c => c.method === "Email/invitation");
		const settle = () => new Promise(resolve => setTimeout(resolve, 0));

		it("Shows what the calendar makes of the invitation of a message with an iCalendar file", async () => {
			email.attachments = [ics];
			await body.load("5");
			await settle();
			expect(invitationCalls()).to.deep.equal([{method: "Email/invitation", params: {emailId: "5"}}]);
			expect(shown).to.deep.equal([{method: "REQUEST"}]);
			expect(invitationBar().hidden).to.equal(false);
			expect(invitationBar().textContent).to.equal("Invitation bar");
		});

		it("Doesn't ask the server without an iCalendar file, or without the calendar", async () => {
			await body.load("5");
			await settle();
			expect(invitationCalls()).to.deep.equal([]);
			expect(invitationBar().hidden).to.equal(true);

			email.attachments = [ics];
			(modules as any).getExtensions = () => [];
			await body.load("6");
			await settle();
			expect(invitationCalls()).to.deep.equal([]);
			expect(invitationBar().hidden).to.equal(true);
		});

		it("Clears the invitation when another message is shown", async () => {
			email.attachments = [ics];
			await body.load("5");
			await settle();
			email.attachments = [];
			await body.load("6");
			await settle();
			expect(invitationBar().hidden).to.equal(true);
			expect(invitationBar().textContent).to.equal("");
		});
	});
});
