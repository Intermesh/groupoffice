import {expect} from "chai";
import {root} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {MessageBody} from "../script/MessageBody.js";

describe("MessageBody", () => {
	const saved: Record<string, any> = {};
	let body: MessageBody;
	let email: any;

	const html = '<div>Thanks, see you then</div>'
		+ '<div class="gmail_quote">On Mon, 21 Dec 2026 at 10:00, John &lt;john@example.com&gt; wrote:'
		+ '<blockquote>Shall we meet on Tuesday?</blockquote></div>';

	beforeEach(() => {
		Object.assign(saved, {jmap: client.jmap, parser: (globalThis as any).DOMParser});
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
});
