import {expect} from "chai";
import {
	composerStart,
	draftProperties,
	FORWARDED_MESSAGE_ID,
	embedImages,
	forwardSubject,
	legacyMessage,
	parseAddressList,
	replyRecipients,
	replySubject,
	sentCopyMailbox,
	submissionArguments,
	threadHeaders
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
			autoLinks: [{entity: "Contact", entityId: "2"}]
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

		it("Keeps the message that a forward forwards", () => {
			const p = draftProperties({...draft, inReplyTo: null, references: null, forwardedMessageId: "orig@x"}, "5");
			expect(p[FORWARDED_MESSAGE_ID]).to.deep.equal(["orig@x"]);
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

		it("Starts empty without a body", () => {
			expect(composerStart({to: "a@example.com"})).to.deep.equal({to: [{name: null, email: "a@example.com"}], cc: [], bcc: [], subject: ""});
		});
	});

	describe("legacyMessage", () => {
		it("Takes the recipients, subject and files of what an old module gives", () => {
			const m = legacyMessage({
				to: '"Doe, John" <john@example.com>', cc: "", subject: "Invoice 12", htmlbody: "<p>Hello</p>",
				attachments: [
					{name: "Invoice 12.pdf", mime: "application/pdf", tmp_file: "5/Invoice 12.pdf", blobId: null},
					{name: "logo.png", mime: "image/png", tmp_file: false, blobId: "b1"},
					{name: "nothing", tmp_file: false, blobId: null}
				]
			});
			expect(m.to).to.deep.equal([{name: "Doe, John", email: "john@example.com"}]);
			expect(m.cc).to.deep.equal([]);
			expect(m.subject).to.equal("Invoice 12");
			expect(m.files).to.deep.equal([
				{name: "Invoice 12.pdf", type: "application/pdf", tmpFile: "5/Invoice 12.pdf", cid: undefined},
				{name: "logo.png", type: "image/png", blobId: "b1", cid: undefined}
			]);
		});

		it("Gives inline images their cid: again", () => {
			const url = "legacy.php?r=email/message/attachment&amp;tmp_file=5%2Flogo.png&amp;token=abc";
			const m = legacyMessage({
				htmlbody: '<p><img src="' + url + '"> and <img src="' + url + '"></p>',
				inlineAttachments: [{name: "logo.png", mime: "image/png", tmp_file: "5/logo.png", content_id: "logo@x", url}]
			});
			expect(m.html).to.equal('<p><img src="cid:logo@x"> and <img src="cid:logo@x"></p>');
			expect(m.files).to.deep.equal([{name: "logo.png", type: "image/png", tmpFile: "5/logo.png", cid: "logo@x"}]);
		});
	});
});

