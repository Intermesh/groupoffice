import {btn, Button, EntityID, t, Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";

/**
 * The identity of the composer of the e-mail module, as far as it's used here
 */
interface Identity {
	id: EntityID,
	emailAccountId: EntityID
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
				this.setOptions(!!account?.smime?.alwaysSign, false);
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

	public async onSendError(error: {type: string, description?: string}, identity: Identity): Promise<boolean | undefined> {
		if (error.type === "smimePasswordRequired") {
			return askPassword(identity.emailAccountId);
		}
		return undefined;
	}
}
