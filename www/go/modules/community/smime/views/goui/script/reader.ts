import {btn, comp, Component, EntityID, Format, t, tbar, textfield, Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";
import {addPublicCertificate, untrustedWarning} from "./publicCertificates.js";

/**
 * A part of an Email, as far as it's used here
 */
interface Part {
	type: string
}

/**
 * The body of an Email of the e-mail module: htmlBody, attachments and bodyValues
 */
export interface Body {
	htmlBody?: Part[] | null,
	attachments?: Part[] | null,
	bodyValues?: Record<string, unknown>
}

/**
 * The signature of SmimeCertificate/openEmail
 */
export interface Signature {
	/** The content is unchanged and the certificate is trusted */
	isValid: boolean,
	/** The content is unchanged */
	isIntact: boolean,
	/** The certificate has the address of the sender */
	signerIsSender: boolean,
	/** The sender's address when the certificate has it */
	senderEmail: string | null,
	/** The authority that issued the certificate revoked it */
	isRevoked: boolean,
	/** The signer's certificate in PEM format */
	certificate: string | null,
	emailAddresses: string[],
	name: string | null,
	issuer: string | null,
	validFrom: string | null,
	validUntil: string | null,
	/** Why it isn't valid, as plain text for the user */
	error: string | null
}

export interface OpenResult {
	isEncrypted: boolean | null,
	signature: Signature | null,
	email: Body | null,
	error: {type: string, description: string} | null
}

/**
 * The largest body that is fetched, in bytes, like the e-mail module does
 */
const MAX_BODY_BYTES = 2 * 1024 * 1024;

const ENCRYPTED_TYPES = ["application/pkcs7-mime", "application/x-pkcs7-mime"];
const SIGNATURE_TYPES = ["application/pkcs7-signature", "application/x-pkcs7-signature"];

/**
 * Whether a message is encrypted (or signed opaque): its only part is S/MIME data
 */
export function isEncrypted(email: Body): boolean {
	const parts = [...(email.htmlBody ?? []), ...(email.attachments ?? [])];
	return parts.length === 1 && ENCRYPTED_TYPES.includes(parts[0].type.toLowerCase());
}

/**
 * Whether a message has a signature part
 */
export function isSigned(email: Body): boolean {
	return (email.attachments ?? []).some(p => SIGNATURE_TYPES.includes(p.type.toLowerCase()));
}

/**
 * The password that the user entered for a message, used for the next read of it only
 */
const passwords = new Map<string, string>();

/**
 * The password that the user entered for a message in a blob, with the account it's for, used for the next read only
 */
const blobPasswords = new Map<string, {password: string, emailAccountId: string}>();

/**
 * Whether the messages that were read to answer or forward them were encrypted or signed, so the answer is too, see
 * {@link SigningPlugin.setOriginal}
 */
export const originals = new Map<string, {encrypted: boolean, signed: boolean}>();

async function open(emailId: EntityID, password?: string): Promise<OpenResult> {
	try {
		return await client.jmap("SmimeCertificate/openEmail", {
			emailId,
			password,
			fetchHTMLBodyValues: true,
			fetchTextBodyValues: true,
			maxBodyValueBytes: MAX_BODY_BYTES
		});
	} catch (e: any) {
		console.error(e);
		return {isEncrypted: null, signature: null, email: null, error: {type: "serverFail", description: e.message ?? String(e)}};
	}
}

/**
 * Reads signed and encrypted messages for the e-mail module, see its extension point "community/email/messageReaders"
 *
 * The server decrypts the message on every read, and keeps the password in the session when it's right.
 */
export const smimeReader = {
	handles(email: Body): boolean {
		return isEncrypted(email) || isSigned(email);
	},

	async read(emailId: EntityID, reload: () => void, email: Body): Promise<{email?: Body, banner?: Component}> {
		const password = passwords.get(String(emailId));
		passwords.delete(String(emailId));
		const result = await open(emailId, password);
		return {
			// a signed message is shown as it is when its signature can't be read
			email: result.email ?? (isEncrypted(email) ? undefined : email),
			banner: banner(result, (password: string) => {
				passwords.set(String(emailId), password);
				reload();
			})
		};
	},

	/**
	 * A message in a blob, like a linked e-mail or an .eml file: a signed one is shown with its signature, an encrypted
	 * one is decrypted with the certificate of an account it was encrypted for
	 */
	async readParsed(blobId: string, reload: () => void, email: Body): Promise<{email?: Body, banner?: Component}> {
		const unlock = blobPasswords.get(blobId);
		blobPasswords.delete(blobId);
		let result: OpenResult & {error: {emailAccountId?: string | null} | null};
		try {
			result = await client.jmap("SmimeCertificate/openBlob", {
				blobId,
				...(unlock ?? {}),
				fetchHTMLBodyValues: true,
				maxBodyValueBytes: MAX_BODY_BYTES
			});
		} catch (e: any) {
			console.error(e);
			result = {isEncrypted: null, signature: null, email: null, error: {type: "serverFail", description: e.message ?? String(e)}};
		}
		const accountId = result.error?.emailAccountId;
		return {
			// a signed message is shown as Email/parse read it
			email: result.email ?? (isEncrypted(email) ? undefined : email),
			banner: banner(result, (password: string) => {
				if (accountId) {
					blobPasswords.set(blobId, {password, emailAccountId: accountId});
				}
				reload();
			})
		};
	},

	/**
	 * The decrypted body to quote, forward or save. Asks for the password of the certificate when it isn't in the
	 * session. A signed message whose signature can't be read is used as it is.
	 */
	async readBody(emailId: EntityID, email: Body): Promise<Body | undefined> {
		let password: string | undefined;
		for (;;) {
			const result = await open(emailId, password);
			if (result.email) {
				originals.set(String(emailId), {encrypted: !!result.isEncrypted, signed: !!result.signature});
				return result.email;
			}
			const error = result.error;
			if (error?.type === "smimePasswordRequired" || error?.type === "smimeWrongPassword") {
				password = await Window.prompt({
					title: t("Password of your certificate"),
					inputLabel: t("Password"),
					fieldType: "password",
					text: error.description.htmlEncode()
				});
				if (password === undefined) {
					return undefined;
				}
				continue;
			}
			if (!isEncrypted(email)) {
				return email;
			}
			void Window.error(error?.description ?? t("The message can't be decrypted"));
			return undefined;
		}
	}
};

/**
 * What is shown above the message: the password field, an error, or whether it was encrypted and who signed it
 *
 * Everything from the certificate is set as text.
 *
 * @param unlock Opens the message again with the password
 */
export function banner(result: OpenResult, unlock: (password: string) => void): Component {
	const error = result.error;
	if (error && (error.type === "smimePasswordRequired" || error.type === "smimeWrongPassword")) {
		const password = textfield({type: "password", label: t("Password of your certificate"), flex: 1, autocomplete: "off"});
		const submit = () => {
			if (password.value) {
				unlock(password.value as string);
			}
		};
		password.on("render", () => {
			password.input!.addEventListener("keydown", e => {
				if (e.key === "Enter") {
					submit();
				}
			});
		});
		return comp({cls: "smime-banner smime-locked"},
			comp({tagName: "p", text: error.description}),
			tbar({},
				password,
				btn({icon: "lock_open", cls: "filled primary", text: t("Open"), handler: submit})
			)
		);
	}
	if (error) {
		return comp({cls: "smime-banner smime-invalid", text: error.description});
	}

	const lines: Component[] = [];
	if (result.isEncrypted) {
		lines.push(line("lock", t("This message was encrypted")));
	}
	const signature = result.signature;
	if (signature) {
		const signer = signature.emailAddresses.join(", ") || signature.name || t("Unknown");
		if (!signature.isValid) {
			lines.push(line("gpp_bad", signature.isIntact ? t("The signature can't be trusted") : t("The signature isn't valid")));
			if (signature.error) {
				lines.push(comp({cls: "smime-details", text: signature.error}));
			}
			const keep = keepButton(signature);
			if (keep) {
				lines.push(tbar({}, keep));
			}
		} else if (!signature.signerIsSender) {
			lines.push(line("gpp_maybe", t("Signed by {signer}, who is not the sender").replace("{signer}", signer)));
		} else {
			lines.push(line("verified_user", t("Signed by {signer}").replace("{signer}", signer)));
		}
		const details = [
			signature.issuer ? t("Issued by") + " " + signature.issuer : "",
			signature.validUntil ? t("Valid until") + " " + Format.date(signature.validUntil) : ""
		].filter(d => d);
		if (details.length) {
			lines.push(comp({cls: "smime-details", text: details.join(", ")}));
		}
	}
	const valid = !signature || signature.isValid && signature.signerIsSender;
	return comp({cls: "smime-banner " + (valid ? "smime-valid" : "smime-invalid")}, ...lines);
}

/**
 * A button to keep the certificate of a signer that isn't trusted, so the user can encrypt messages to the sender. Only
 * for an intact signature of the sender with a certificate that wasn't revoked.
 */
export function keepButton(signature: Signature): Component | undefined {
	const certificate = signature.certificate, email = signature.senderEmail;
	if (signature.isValid || !signature.isIntact || signature.isRevoked || !certificate || !email) {
		return undefined;
	}
	const button = btn({
		icon: "person_add",
		text: t("Keep certificate"),
		title: t("Keep the certificate of the sender, to encrypt messages to them"),
		handler: async () => {
			const question = untrustedWarning(email, signature.error ?? "") + "<p>" + t("Keep it?").htmlEncode() + "</p>";
			if (!await Window.confirm(question, t("Keep certificate"))) {
				return;
			}
			if (await addPublicCertificate({certificate}, email, false)) {
				button.hidden = true;
			}
		}
	});
	return button;
}

function line(icon: string, text: string): Component {
	return comp({cls: "hbox smime-line"},
		comp({tagName: "i", cls: "icon", text: icon}),
		comp({text})
	);
}
