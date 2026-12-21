import {expect} from "chai";
import {banner, isEncrypted, isSigned, OpenResult, Signature} from "../script/reader.js";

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
			isValid: true, isIntact: true, signerIsSender: true, emailAddresses: ["bob@example.com"], name: "Bob",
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
