import {expect} from "chai";
import {
	accountTemplate,
	accountTemplateChoice,
	blobImages,
	composerStart,
	draftProperties,
	FORWARDED_MESSAGE_ID,
	PRIORITY,
	priorityOf,
	READ_NOTIFICATION,
	embedImages,
	forwardSubject,
	parseAddressList,
	replyRecipients,
	replySubject,
	sentCopyMailbox,
	submissionArguments,
	templateAttachments,
	templateBlock,
	templateSubject,
	threadHeaders,
	USER_DEFAULT_TEMPLATE,
	previousRecipientRecords
} from "../script/compose.js";

const alice = {name: "Alice", email: "alice@example.com"};
const bob = {name: "Bob", email: "bob@example.com"};
const carol = {name: null, email: "carol@example.com"};
const me = {name: "Me", email: "me@example.com"};

describe("compose", () => {

	describe("replySubject", () => {
		it("Adds Re: once", () => {
			expect(replySubject("Plan")).to.equal("Re: Plan");
			expect(replySubject("Re: Plan")).to.equal("Re: Plan");
			expect(replySubject("AW: Plan")).to.equal("AW: Plan");
			expect(replySubject("")).to.equal("Re: ");
		});

		it("Adds Fwd: once", () => {
			expect(forwardSubject("Plan")).to.equal("Fwd: Plan");
			expect(forwardSubject("Fwd: Plan")).to.equal("Fwd: Plan");
			expect(forwardSubject("FW: Plan")).to.equal("FW: Plan");
			// a reply is forwarded as such
			expect(forwardSubject("Re: Plan")).to.equal("Fwd: Re: Plan");
		});
	});

	describe("replyRecipients", () => {
		const email = {from: [alice], to: [me, bob], cc: [carol], replyTo: null};

		it("Replies to the sender", () => {
			expect(replyRecipients(email, [me.email], false)).to.deep.equal({to: [alice], cc: []});
		});

		it("Replies to Reply-To instead of the sender", () => {
			expect(replyRecipients({...email, replyTo: [bob]}, [me.email], false)).to.deep.equal({to: [bob], cc: []});
		});

		it("Replies to all others in CC, without the user and without doubles", () => {
			const result = replyRecipients({...email, to: [me, bob, alice], cc: [carol, {name: "B", email: "BOB@example.com"}]}, ["ME@example.com"], true);
			expect(result).to.deep.equal({to: [alice], cc: [bob, carol]});
		});

		it("Replies to the recipients of a message the user sent", () => {
			expect(replyRecipients({from: [me], to: [bob], cc: [carol], replyTo: null}, [me.email], true))
				.to.deep.equal({to: [bob], cc: [carol]});
		});

		it("Leaves out every address of the user", () => {
			const result = replyRecipients({from: [alice], to: [me, {name: null, email: "alias@example.com"}], cc: null, replyTo: null}, [me.email, "alias@example.com"], true);
			expect(result).to.deep.equal({to: [alice], cc: []});
		});
	});

	describe("threadHeaders", () => {
		it("Refers to the message and its references", () => {
			expect(threadHeaders({messageId: ["c@x"], inReplyTo: ["b@x"], references: ["a@x", "b@x"]}))
				.to.deep.equal({inReplyTo: ["c@x"], references: ["a@x", "b@x", "c@x"]});
		});

		it("Takes In-Reply-To when there are no references", () => {
			expect(threadHeaders({messageId: ["c@x"], inReplyTo: ["b@x"], references: null}))
				.to.deep.equal({inReplyTo: ["c@x"], references: ["b@x", "c@x"]});
		});

		it("Has nothing to refer to without a Message-ID", () => {
			expect(threadHeaders({messageId: null, inReplyTo: ["b@x"], references: null}))
				.to.deep.equal({inReplyTo: null, references: null});
		});

		it("Keeps the newest references of a long thread", () => {
			const references = Array.from({length: 30}, (_, i) => i + "@x");
			const result = threadHeaders({messageId: ["new@x"], inReplyTo: null, references});
			expect(result.references).to.have.length(20);
			expect(result.references![19]).to.equal("new@x");
			expect(result.references![0]).to.equal("11@x");
		});
	});

	describe("embedImages", () => {
		it("Makes images of blobs inline parts with cid: URLs, once per blob", () => {
			const {html, inline} = embedImages(
				'<p>Hi</p><img src="blob:http://x/1" data-blob-id="b1" data-type="image/jpeg" data-name="a.jpg">' +
				'<img src="blob:http://x/1" data-blob-id="b1" data-type="image/jpeg">' +
				'<img src="blob:http://x/2" data-blob-id="b2" data-type="image/png" data-cid="kept@x">');
			expect(inline).to.have.length(2);
			expect(inline[0]).to.include({blobId: "b1", type: "image/jpeg", name: "a.jpg", disposition: "inline"});
			expect(inline[1]).to.deep.equal({blobId: "b2", type: "image/png", name: null, disposition: "inline", cid: "kept@x"});
			const div = document.createElement("div");
			div.innerHTML = html;
			const srcs = Array.from(div.querySelectorAll("img")).map(img => img.getAttribute("src"));
			expect(srcs).to.deep.equal(["cid:" + inline[0].cid, "cid:" + inline[0].cid, "cid:kept@x"]);
			expect(html).to.not.contain("data-blob-id");
			expect(html).to.not.contain("blob:");
		});

		it("Leaves out images with a URL that means nothing to the recipient", () => {
			const {html, inline} = embedImages('<img src="blob:http://x/1"><img src="data:image/png;base64,AA=="><img src="cid:x"><img src="https://example.com/a.png">');
			expect(inline).to.deep.equal([]);
			expect(html).to.equal('<img src="https://example.com/a.png">');
		});
	});

	describe("draftProperties", () => {
		const draft = {
			from: me, to: [alice], cc: [], bcc: [carol], subject: "Plan",
			html: '<p>Hi</p><img src="blob:x" data-blob-id="img" data-type="image/png">',
			attachments: [{blobId: "file", type: "application/pdf", name: "plan.pdf", size: 10, disposition: "attachment" as const}],
			inReplyTo: ["a@x"], references: ["a@x"], forwardedMessageId: null,
			autoLinks: [{entity: "Contact", entityId: "2"}],
			priority: "3" as const,
			readNotification: false
		};

		it("Gives the properties that Email/set takes for a draft", () => {
			const p = draftProperties(draft, "5", new Date("2026-12-18T10:00:00Z"));
			expect(Object.keys(p).sort()).to.deep.equal(["attachments", "autoLinks", "bcc", "bodyValues", "from", "htmlBody", "inReplyTo",
				"keywords", "mailboxIds", "references", "sentAt", "subject", "to"]);
			expect(p.autoLinks).to.deep.equal([{entity: "Contact", entityId: "2"}]);
			expect(p.mailboxIds).to.deep.equal({"5": true});
			expect(p.keywords).to.deep.equal({"$draft": true, "$seen": true});
			expect(p.from).to.deep.equal([me]);
			expect(p.sentAt).to.equal("2026-12-18T10:00:00.000Z");
			expect(p.htmlBody).to.deep.equal([{partId: "html", type: "text/html"}]);
			expect(p.bodyValues.html.value).to.contain("cid:");
			// no size or other properties of the part that the server refuses
			expect(p.attachments[0]).to.deep.equal({blobId: "file", type: "application/pdf", name: "plan.pdf", disposition: "attachment"});
			expect(p.attachments[1]).to.include({blobId: "img", disposition: "inline"});
		});

		it("Leaves out empty recipients and thread headers", () => {
			const p = draftProperties({...draft, to: [], bcc: [], inReplyTo: null, references: []}, "5");
			expect(p).to.not.have.any.keys("to", "cc", "bcc", "inReplyTo", "references", FORWARDED_MESSAGE_ID);
		});

		it("Sends no links as an empty list, so that the server removes the tags of removed links", () => {
			expect(draftProperties({...draft, autoLinks: []}, "5").autoLinks).to.deep.equal([]);
		});

		it("Has a priority other than normal, and a read notification to the from address", () => {
			expect(draftProperties(draft, "5")).to.not.have.any.keys(PRIORITY, READ_NOTIFICATION);
			const p = draftProperties({...draft, priority: "1", readNotification: true}, "5");
			expect(p[PRIORITY]).to.equal("1");
			expect(p[READ_NOTIFICATION]).to.deep.equal([me]);
		});

		it("Keeps the message that a forward forwards", () => {
			const p = draftProperties({...draft, inReplyTo: null, references: null, forwardedMessageId: "orig@x"}, "5");
			expect(p[FORWARDED_MESSAGE_ID]).to.deep.equal(["orig@x"]);
		});
	});

	describe("priorityOf", () => {
		it("Reads the priority of the header, also as another client writes it", () => {
			expect(priorityOf("1")).to.equal("1");
			expect(priorityOf("2 (High)")).to.equal("1");
			expect(priorityOf("3")).to.equal("3");
			expect(priorityOf("5 (Lowest)")).to.equal("5");
			expect(priorityOf(null)).to.equal("3");
			expect(priorityOf("urgent")).to.equal("3");
		});
	});

	describe("sentCopyMailbox", () => {
		it("Keeps the copy in the sent mailbox", () => {
			expect(sentCopyMailbox({saveSent: true, ignoreSentFolder: false}, "3", "7")).to.equal("3");
		});

		it("Keeps the copy of a reply with the replied message with ignoreSentFolder", () => {
			expect(sentCopyMailbox({saveSent: true, ignoreSentFolder: true}, "3", "7")).to.equal("7");
			expect(sentCopyMailbox({saveSent: true, ignoreSentFolder: true}, "3")).to.equal("3");
		});

		it("Keeps no copy with saveSent off or without a sent mailbox", () => {
			expect(sentCopyMailbox({saveSent: false, ignoreSentFolder: true}, "3", "7")).to.equal(null);
			expect(sentCopyMailbox({saveSent: true, ignoreSentFolder: false})).to.equal(null);
		});
	});

	describe("submissionArguments", () => {
		it("Moves the draft to the copy mailbox and removes $draft", () => {
			expect(submissionArguments("2", "1", "3")).to.deep.equal({
				create: {send: {identityId: "2", emailId: "#draft"}},
				onSuccessUpdateEmail: {"#send": {"keywords/$draft": null, "mailboxIds/1": null, "mailboxIds/3": true}}
			});
		});

		it("Only removes $draft when the copy stays where the draft is", () => {
			expect(submissionArguments("2", "3", "3").onSuccessUpdateEmail).to.deep.equal({"#send": {"keywords/$draft": null}});
		});

		it("Deletes the draft when no copy is kept", () => {
			expect(submissionArguments("2", "1", null)).to.deep.equal({
				create: {send: {identityId: "2", emailId: "#draft"}},
				onSuccessDestroyEmail: ["#send"]
			});
		});
	});

	describe("parseAddressList", () => {
		it("Reads names, quoted names with commas, and plain addresses", () => {
			expect(parseAddressList('Alice <alice@example.com>, "Last, First" <first@example.com>; bob@example.com')).to.deep.equal([
				{name: "Alice", email: "alice@example.com"},
				{name: "Last, First", email: "first@example.com"},
				{name: null, email: "bob@example.com"}
			]);
		});

		it("Takes a list and leaves out what isn't an address", () => {
			expect(parseAddressList(["alice@example.com", "not an address", ""])).to.deep.equal([{name: null, email: "alice@example.com"}]);
			expect(parseAddressList(undefined)).to.deep.equal([]);
		});
	});

	describe("composerStart", () => {
		it("Escapes a text body and keeps its lines", () => {
			const start = composerStart({to: "alice@example.com", name: "Alice", subject: "Hi", body: "<b>Hello</b>\nBye"});
			expect(start.to).to.deep.equal([{name: "Alice", email: "alice@example.com"}]);
			expect(start.subject).to.equal("Hi");
			expect(start.html).to.equal("<div>&lt;b&gt;Hello&lt;/b&gt;<br>Bye</div>");
		});

		it("Sanitises the HTML body of values, like from a mailto link", () => {
			const start = composerStart({values: {to: "a@example.com", cc: "b@example.com", body: 'Hi<img src=x onerror="alert(1)"><script>alert(2)</script>'}});
			expect(start.cc).to.deep.equal([{name: null, email: "b@example.com"}]);
			expect(start.html).to.not.match(/onerror|script|<img/i);
			expect(start.html).to.contain("Hi");
		});

		it("Takes a list of addresses, like the calendar passes", () => {
			expect(composerStart({to: ["a@example.com", "b@example.com"]}).to.map(a => a.email)).to.deep.equal(["a@example.com", "b@example.com"]);
		});

		it("Links the message to the item it's written from", () => {
			expect(composerStart({to: "a@example.com", entity: "Contact", entityId: 2}).autoLinks).to.deep.equal([{entity: "Contact", entityId: "2"}]);
			expect(composerStart({to: "a@example.com", entity: "Contact"})).to.not.have.key("autoLinks");
		});

		it("Attaches the blobs that a module made, as core gives them or with blobId", () => {
			const start = composerStart({blobs: [
				{id: "b1", name: "contacts.vcf", type: "text/vcard", size: 120},
				{blobId: "b2", name: "plan.pdf"},
				{name: "no blob"} as any
			]});
			expect(start.attachments).to.deep.equal([
				{blobId: "b1", type: "text/vcard", name: "contacts.vcf", size: 120, disposition: "attachment"},
				{blobId: "b2", type: "application/octet-stream", name: "plan.pdf", size: undefined, disposition: "attachment"}
			]);
		});

		it("Links the message to more items, once each", () => {
			expect(composerStart({entity: "Contact", entityId: 2, links: [{entity: "FinanceDocument", entityId: "7"}, {entity: "Contact", entityId: "2"}]}).autoLinks)
				.to.deep.equal([{entity: "Contact", entityId: "2"}, {entity: "FinanceDocument", entityId: "7"}]);
		});

		it("Keeps the blob images of a template, to send them inline", () => {
			const id = "a".repeat(40);
			const start = composerStart({values: {body: '<p>Hi</p><img src="https://go.example.com/api/download.php?blob=' + id + '">'}});
			expect(start.inlineBlobIds).to.deep.equal([id]);
			expect(start.html).to.contain('src="cid:' + id + '"');
		});

		it("Starts empty without a body", () => {
			expect(composerStart({to: "a@example.com"})).to.deep.equal({to: [{name: null, email: "a@example.com"}], cc: [], bcc: [], subject: ""});
		});
	});

	describe("blobImages", () => {
		const id = "0123456789abcdef0123456789abcdef01234567";

		it("Gives images of blobs their blob ID as cid", () => {
			const r = blobImages('<img src="api/download.php?blob=' + id + '"><img src="https://other.example.com/api/download.php?foo=1&amp;blob=' + id + '"><img data-blob-id="' + id + '" src="blob:x">');
			expect(r.blobIds).to.deep.equal([id]);
			expect(r.html).to.equal('<img src="cid:' + id + '"><img src="cid:' + id + '"><img data-blob-id="' + id + '" src="cid:' + id + '">');
		});

		it("Leaves other images alone", () => {
			const html = '<img src="https://example.com/logo.png"><img src="https://example.com/download.php?blob=' + id + '"><img src="api/download.php?blob=short">';
			expect(blobImages(html)).to.deep.equal({html, blobIds: []});
		});
	});

	describe("templateBlock", () => {
		it("puts the text in the place of {body}", () => {
			expect(templateBlock("<p>Hi,</p>{body}<p>Bye</p>", "<p>Text</p>"))
				.to.equal('<div data-template="1"><p>Hi,</p><p>Text</p><p>Bye</p></div>');
		});

		it("puts the text above a template without {body}", () => {
			expect(templateBlock("<p>Bye</p>", "<p><br></p>")).to.equal('<div data-template="1"><p><br></p><p>Bye</p></div>');
		});

		it("puts the text in once, and doesn't read it as a pattern", () => {
			expect(templateBlock("{body}<hr>{body}", "<p>$& $1</p>")).to.equal('<div data-template="1"><p>$& $1</p><hr></div>');
		});

		it("is only the text without a template", () => {
			expect(templateBlock(null, "<p>Text</p>")).to.equal('<div data-template="1"><p>Text</p></div>');
		});
	});

	describe("templateSubject", () => {
		it("takes the subject of the template for an empty subject", () => {
			expect(templateSubject(" ", undefined, "Offer")).to.equal("Offer");
		});

		it("replaces the subject of the previous template", () => {
			expect(templateSubject("Offer", "Offer", "Invoice")).to.equal("Invoice");
			expect(templateSubject("Offer", "Offer", "")).to.equal("");
		});

		it("keeps a subject that the user typed or of a reply", () => {
			expect(templateSubject("Re: Question", undefined, "Offer")).to.equal("Re: Question");
			expect(templateSubject("Typed", "Offer", "Invoice")).to.equal("Typed");
		});
	});

	describe("templateAttachments", () => {
		const file = (blobId: string) => ({blobId, type: "application/pdf", name: blobId + ".pdf", disposition: "attachment" as const});

		it("replaces the attachments of the previous template and keeps the others", () => {
			expect(templateAttachments([file("own"), file("old")], ["old"], [file("new")]).map(a => a.blobId))
				.to.deep.equal(["own", "new"]);
		});

		it("doesn't add an attachment twice", () => {
			expect(templateAttachments([file("same")], [], [file("same")]).map(a => a.blobId)).to.deep.equal(["same"]);
		});
	});

	describe("accountTemplateChoice", () => {
		it("maps the template of an account to a choice and back", () => {
			for (const [template, choice] of [[null, USER_DEFAULT_TEMPLATE], [{templateId: null}, null], [{templateId: "24"}, "24"]] as const) {
				expect(accountTemplateChoice(template)).to.equal(choice);
				expect(accountTemplate(choice)).to.deep.equal(template);
			}
			expect(accountTemplateChoice(undefined)).to.equal(USER_DEFAULT_TEMPLATE);
		});
	});

	it("Adds the addresses the user wrote to after the users and contacts, once each", () => {
		expect(previousRecipientRecords(
			[{email: "Piet@example.com"}, {email: null}],
			[{name: "Piet", email: "piet@EXAMPLE.com"}, {name: null, email: "anna@example.com"}, {name: "Anna", email: "Anna@example.com"}]
		)).to.deep.equal([{id: "address:anna@example.com", name: null, email: "anna@example.com"}]);
	});
});
