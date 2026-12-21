import {t} from "@intermesh/goui";
import {modules} from "@intermesh/groupoffice-core";
import {smimeReader} from "./reader.js";
import {SigningPlugin, SmimeAccount} from "./signing.js";
import {CertificateWindow} from "./CertificateWindow.js";

/**
 * S/MIME in the e-mail module: reading signed and encrypted messages, signing and encrypting messages, and the
 * certificates of the accounts. It plugs into the extension points of the e-mail module.
 */
modules.register({
	package: "community",
	name: "smime",
	extensions: {
		"community/email/messageReaders": [smimeReader],
		"community/email/composerExtensions": [{create: () => new SigningPlugin()}],
		"community/email/accountActions": [{
			icon: "verified_user",
			get text() { return t("S/MIME certificates"); },
			handler: (account: SmimeAccount) => new CertificateWindow(account).show()
		}]
	}
});
