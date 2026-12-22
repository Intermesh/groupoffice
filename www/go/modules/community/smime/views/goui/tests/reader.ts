import {expect} from "chai";
import {Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {banner, isEncrypted, isSigned, keepButton, OpenResult, Signature} from "../script/reader.js";

describe("reader", () => {
	const part = (type: string) => ({type});

	describe("isEncrypted", () => {
		it("Finds a message that is only S/MIME data", () => {
			expect(isEncrypted({htmlBody: [], attachments: [part("application/pkcs7-mime")]})).to.equal(true);
			expect(isEncrypted({htmlBody: [], attachments: [part("Application/X-PKCS7-MIME")]})).to.equal(true);
		});

		it("Skips a message with an encrypted file as attachment", () => {
			expect(isEncrypted({htmlBody: [part("text/plain")], attachments: [part("application/pkcs7-mime")]})).to.equal(false);
		});
	});

	describe("isSigned", () => {
		it("Finds the signature part", () => {
			expect(isSigned({htmlBody: [part("text/plain")], attachments: [part("application/pkcs7-signature")]})).to.equal(true);
			expect(isSigned({htmlBody: [part("text/plain")], attachments: [part("application/pdf")]})).to.equal(false);
		});
	});

	describe("banner", () => {
		const signature: Signature = {
			isValid: true, isIntact: true, signerIsSender: true, senderEmail: "bob@example.com", isRevoked: false,
			certificate: "-----BEGIN CERTIFICATE-----", emailAddresses: ["bob@example.com"], name: "Bob",
			issuer: "Test <b>authority</b>", validFrom: null, validUntil: null, error: null
		};
		const result = (changes: Partial<OpenResult>): OpenResult => ({isEncrypted: false, signature: null, email: {}, error: null, ...changes});

		/**
		 * The text of the banner. GOUI sets text with innerText, which jsdom keeps as a property without text nodes.
		 */
		function text(el: HTMLElement): string {
			return [el, ...Array.from(el.querySelectorAll<HTMLElement>("*"))].map(e => e.innerText ?? "").join(" ");
		}

		function render(r: OpenResult, unlock: (p: string) => void = () => {}): HTMLElement {
			const c = banner(r, unlock);
			c.render(document.body);
			return c.el;
		}

		it("Shows a valid signature and sets the certificate as text", () => {
			const el = render(result({isEncrypted: true, signature}));
			expect(el.classList.contains("smime-valid")).to.equal(true);
			expect(text(el)).to.contain("This message was encrypted");
			expect(text(el)).to.contain("Signed by bob@example.com");
			expect(el.querySelector("b")).to.equal(null);
			expect(text(el)).to.contain("Test <b>authority</b>");
		});

		it("Warns when the signer isn't the sender or the signature isn't trusted", () => {
			expect(render(result({signature: {...signature, signerIsSender: false}})).classList.contains("smime-invalid")).to.equal(true);
			const el = render(result({signature: {...signature, isValid: false, error: "The certificate of the signer expired on 1-1-2026."}}));
			expect(el.classList.contains("smime-invalid")).to.equal(true);
			expect(text(el)).to.contain("The signature can't be trusted");
			expect(text(el)).to.contain("The certificate of the signer expired on 1-1-2026.");
			expect(text(render(result({signature: {...signature, isValid: false, isIntact: false}})))).to.contain("The signature isn't valid");
		});

		describe("keepButton", () => {
			const untrusted = {...signature, isValid: false, error: "Its owner made the certificate themselves"};
			const jmap = client.jmap, confirm = Window.confirm;

			afterEach(() => {
				(client as any).jmap = jmap;
				(Window as any).confirm = confirm;
			});

			it("Is only there for an intact signature of the sender that isn't trusted or revoked", () => {
				expect(keepButton(untrusted)).to.not.equal(undefined);
				expect(text(render(result({signature: untrusted})))).to.contain("Keep certificate");
				expect(keepButton(signature)).to.equal(undefined, "Valid: kept already");
				expect(keepButton({...untrusted, isIntact: false})).to.equal(undefined);
				expect(keepButton({...untrusted, isRevoked: true})).to.equal(undefined);
				expect(keepButton({...untrusted, signerIsSender: false, senderEmail: null})).to.equal(undefined);
			});

			it("Keeps the certificate for the sender's address after asking", async () => {
				const calls: any[] = [];
				let question = "";
				(Window as any).confirm = async (text: string) => {
					question = text;
					return true;
				};
				(client as any).jmap = async (method: string, params: any) => {
					calls.push({method, params});
					return {created: {c: {id: "5"}}};
				};
				const button = keepButton({...untrusted, senderEmail: "<i>bob</i>@example.com"})!;
				button.render(document.body);
				await (button as any).handler(button, new MouseEvent("click"));
				expect(question).to.contain("<i>bob</i>@example.com", "the dialog shows text");
				expect(calls).to.deep.equal([{method: "SmimePublicCertificate/set", params: {create: {c: {certificate: "-----BEGIN CERTIFICATE-----", email: "<i>bob</i>@example.com"}}}}]);
				expect(button.hidden).to.equal(true);
			});
		});

		it("Asks for the password", () => {
			let entered: string | undefined;
			const el = render(result({email: null, error: {type: "smimePasswordRequired", description: "Enter the <i>password</i>"}}), p => entered = p);
			expect(el.querySelector("p i")).to.equal(null);
			expect(text(el)).to.contain("Enter the <i>password</i>");
			const input = el.querySelector<HTMLInputElement>("input[type=password]")!;
			input.value = "Test-p12-password";
			input.dispatchEvent(new Event("input"));
			input.dispatchEvent(new Event("change"));
			el.querySelector<HTMLButtonElement>("button")!.click();
			expect(entered).to.equal("Test-p12-password");
		});
	});
});
