import {btn, Button, EntityID, t, Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {originals} from "./reader.js";

/**
 * The identity of the composer of the e-mail module, as far as it's used here
 */
interface Identity {
	id: EntityID,
	emailAccountId: EntityID
}

/**
 * An address of the e-mail module
 */
interface Address {
	name?: string | null,
	email: string
}

/**
 * A public certificate of someone else that can't be trusted, see SmimePublicCertificate
 */
export interface UntrustedCertificate {
	email: string,
	/** Why it can't be trusted, as plain text */
	problem: string
}

/**
 * The certificates of the recipients that can't be trusted, like when they expired
 *
 * @param emails The addresses of the recipients; the ones without a certificate are refused by the server when sending
 */
export async function findUntrusted(emails: string[]): Promise<UntrustedCertificate[]> {
	const unique = [...new Set(emails.map(e => e.toLowerCase()))];
	if (!unique.length) {
		return [];
	}
	const ids = (await client.jmap("SmimePublicCertificate/query", {filter: {email: unique}})).ids;
	if (!ids.length) {
		return [];
	}
	const list: {email: string, problem: string | null}[] = (await client.jmap("SmimePublicCertificate/get", {ids, properties: ["email", "problem"]})).list;
	return list.filter(c => c.problem).map(c => ({email: c.email, problem: c.problem!}));
}

/**
 * The question whether to encrypt to certificates that can't be trusted, as HTML
 */
export function untrustedQuestion(untrusted: UntrustedCertificate[]): string {
	return "<p>" + t("These certificates can't be trusted:").htmlEncode() + "</p><ul>" +
		untrusted.map(c => "<li><b>" + c.email.htmlEncode() + "</b>: " + c.problem.htmlEncode() + "</li>").join("") +
		"</ul><p>" + t("Only send the message encrypted when you know these certificates are theirs. Send it?").htmlEncode() + "</p>";
}

/**
 * The e-mail account of the e-mail module with the property of this module
 */
export interface SmimeAccount {
	id: EntityID,
	permissionLevel: number,
	smime?: {alwaysSign: boolean} | null
}

/**
 * Ask for the password of the certificates of an account until it's right, and keep it in the session
 *
 * @return Whether it was entered
 */
export async function askPassword(accountId: EntityID, text = ""): Promise<boolean> {
	for (;;) {
		const password = await Window.prompt({
			title: t("Password of your certificate"),
			inputLabel: t("Password"),
			fieldType: "password",
			text
		});
		if (password === undefined) {
			return false;
		}
		const result = await client.jmap("SmimeCertificate/unlock", {emailAccountId: accountId, password});
		if (result.isUnlocked) {
			return true;
		}
		text = (result.error?.description ?? t("The password of the certificate is wrong")).htmlEncode();
	}
}

/**
 * The buttons to sign and encrypt a message in the composer of the e-mail module, see its extension point
 * "community/email/composerExtensions"
 *
 * They show when the account of the identity has a valid certificate. Signing is on by default when the account is set
 * to always sign.
 */
export class SigningPlugin {
	public readonly items: Button[];
	private readonly signButton: Button;
	private readonly encryptButton: Button;
	private sign = false;
	private encrypt = false;
	/** The account whose certificates were looked up last, to ignore an earlier lookup */
	private accountId?: EntityID;
	/** The untrusted certificates the user agreed to, so they aren't asked again when the message is sent again */
	private accepted = "";
	/** The message that this one answers or forwards was encrypted or signed, see {@link setOriginal} */
	private original?: {encrypted: boolean, signed: boolean};

	constructor() {
		this.items = [
			this.signButton = btn({
				icon: "verified_user",
				text: t("Sign"),
				title: t("Sign the message with your certificate, so the recipients can check that you sent it"),
				hidden: true,
				handler: () => this.setOptions(!this.sign, this.encrypt)
			}),
			this.encryptButton = btn({
				icon: "lock",
				text: t("Encrypt"),
				title: t("Encrypt the message, so only the recipients can read it. You need a certificate of each recipient."),
				hidden: true,
				handler: () => this.setOptions(this.sign, !this.encrypt)
			})
		];
	}

	/**
	 * An answer to an encrypted message is encrypted and one to a signed message signed, as far as the account can
	 */
	public setOriginal(emailId: EntityID) {
		this.original = originals.get(String(emailId));
	}

	public setIdentity(identity: Identity, account: SmimeAccount | undefined) {
		if (this.accountId === identity.emailAccountId) {
			return;
		}
		const accountId = this.accountId = identity.emailAccountId;
		this.show(false);
		this.setOptions(false, false);
		void client.jmap("SmimeCertificate/query", {filter: {emailAccountId: accountId, isValid: true}, limit: 1})
			.then(result => {
				if (this.accountId !== accountId || !result.ids.length) {
					return;
				}
				this.show(true);
				this.setOptions(!!account?.smime?.alwaysSign || !!this.original?.signed, !!this.original?.encrypted);
			})
			.catch(e => console.error(e));
	}

	private show(visible: boolean) {
		this.signButton.hidden = this.encryptButton.hidden = !visible;
	}

	private setOptions(sign: boolean, encrypt: boolean) {
		this.sign = sign;
		this.encrypt = encrypt;
		this.signButton.el.classList.toggle("pressed", sign);
		this.encryptButton.el.classList.toggle("pressed", encrypt);
	}

	public submissionProperties(): Record<string, any> {
		return this.sign || this.encrypt ? {smime: {sign: this.sign, encrypt: this.encrypt}} : {};
	}

	/**
	 * Ask before encrypting to certificates that can't be trusted
	 */
	public async beforeSend(recipients: {to: Address[], cc: Address[], bcc: Address[]}): Promise<boolean> {
		if (!this.encrypt) {
			return true;
		}
		const emails = [...recipients.to, ...recipients.cc, ...recipients.bcc].map(a => a.email);
		const untrusted = await findUntrusted(emails);
		const key = JSON.stringify(untrusted);
		if (!untrusted.length || key === this.accepted) {
			return true;
		}
		if (!await Window.confirm(untrustedQuestion(untrusted), t("Certificates not trusted"))) {
			return false;
		}
		this.accepted = key;
		return true;
	}

	public async onSendError(error: {type: string, description?: string}, identity: Identity): Promise<boolean | undefined> {
		if (error.type === "smimePasswordRequired") {
			return askPassword(identity.emailAccountId);
		}
		return undefined;
	}
}
