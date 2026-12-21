import {Notifier, t, Window} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";

/**
 * The codes of validation errors of the server, see go\core\validate\ErrorCode
 */
const ErrorCode = {REQUIRED: 1, UNIQUE: 11};

/**
 * Where a public certificate comes from: an uploaded file or a certificate in PEM format, like of a signature
 */
export type CertificateSource = {blobId: string} | {certificate: string};

/**
 * Add the certificate of someone else, see SmimePublicCertificate. Without an address it's for the first address in
 * the certificate; without one the user enters it. When there is a certificate for the address already, the user may
 * replace it. Errors are shown to the user.
 *
 * @param warn Tell the user when the certificate can't be trusted. Leave it out when the user already knows.
 * @return The ID of the certificate, or undefined when it's not added
 */
export async function addPublicCertificate(source: CertificateSource, email?: string, warn = true): Promise<string | undefined> {
	for (;;) {
		const response = await client.jmap("SmimePublicCertificate/set", {create: {c: email ? {...source, email} : source}});
		const error = response.notCreated?.c;
		if (!error) {
			Notifier.success(t("The certificate is added."));
			if (warn) {
				await warnIfUntrusted(response.created.c.id);
			}
			return response.created.c.id;
		}
		const emailError = error.validationErrors?.email;
		if (emailError?.code === ErrorCode.REQUIRED) {
			email = await Window.prompt({title: t("Add certificate"), inputLabel: t("E-mail"), text: emailError.description.htmlEncode()});
			if (!email) {
				return undefined;
			}
			continue;
		}
		if (emailError?.code === ErrorCode.UNIQUE) {
			return replace(source, emailError.id, emailError.email, warn);
		}
		const description = Object.values(error.validationErrors ?? {}).map((e: any) => e.description).join("\n");
		void Window.error(description || error.description || error.type);
		return undefined;
	}
}

/**
 * Replace the certificate of an address, when the user agrees
 *
 * @param id The certificate there is for the address
 */
async function replace(source: CertificateSource, id: string, email: string, warn: boolean): Promise<string | undefined> {
	if (!await Window.confirm(t("There is a certificate for {email} already. Replace it?").replace("{email}", email.htmlEncode()))) {
		return undefined;
	}
	const response = await client.jmap("SmimePublicCertificate/set", {update: {[id]: source}});
	const error = response.notUpdated?.[id];
	if (error) {
		const description = Object.values(error.validationErrors ?? {}).map((e: any) => e.description).join("\n");
		void Window.error(description || error.description || error.type);
		return undefined;
	}
	Notifier.success(t("The certificate is replaced."));
	if (warn) {
		await warnIfUntrusted(id);
	}
	return id;
}

/**
 * The warning that messages are encrypted to a certificate that can't be trusted, as HTML
 */
export function untrustedWarning(email: string, problem: string): string {
	return [
		t("The certificate of {email} can't be trusted:").replace("{email}", email),
		problem,
		t("Messages to this address are encrypted with it. Only keep it when you know it's theirs, like when they gave it to you themselves.")
	].map(line => "<p>" + line.htmlEncode() + "</p>").join("");
}

/**
 * Warn when an added certificate expired or no trusted authority vouches for it: messages are encrypted to it
 * anyway, so the user should know whose it is
 */
async function warnIfUntrusted(id: string) {
	const certificate = (await client.jmap("SmimePublicCertificate/get", {ids: [id], properties: ["email", "problem"]})).list[0];
	if (certificate?.problem) {
		await Window.alert(untrustedWarning(certificate.email, certificate.problem), t("Certificate not trusted"));
	}
}
