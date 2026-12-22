import {
	browser,
	btn,
	Button,
	checkbox,
	CheckboxField,
	column,
	comp,
	datasourcestore,
	DataSourceStore,
	datecolumn,
	h3,
	menu,
	menucolumn,
	Notifier,
	Table,
	table,
	tbar,
	Window
} from "@intermesh/goui";
import {t} from "./translate.js";
import {AclLevel, client, jmapds} from "@intermesh/groupoffice-core";

import {askPassword, SmimeAccount} from "./signing.js";
import {addPublicCertificate} from "./publicCertificates.js";

/**
 * The certificates of an e-mail account, and the certificates of other people that the user encrypts messages with
 *
 * Who may write the account adds and deletes its certificates and sets it to always sign. Who may read it uses them
 * and can enter or forget the password.
 */
export class CertificateWindow extends Window {
	private readonly certificates: Table<DataSourceStore>;
	private readonly publicCertificates: Table<DataSourceStore>;
	private readonly alwaysSignField: CheckboxField;
	private readonly passwordButton: Button;
	private isUnlocked = false;

	constructor(private readonly account: SmimeAccount) {
		super();
		this.title = t("S/MIME certificates");
		this.width = 800;
		this.height = 640;
		this.resizable = true;
		this.modal = true;

		const mayWrite = account.permissionLevel >= AclLevel.WRITE;

		this.certificates = table({
			cls: "smime-certificates",
			store: datasourcestore({
				dataSource: jmapds("SmimeCertificate"),
				filters: {account: {emailAccountId: account.id}}
			}),
			emptyStateHtml: t("Add the certificate of this account as a PKCS#12 file (.p12 or .pfx) to sign and read encrypted messages.").htmlEncode(),
			columns: [
				column({id: "issuer", header: t("Issued by"), resizable: true, width: 220}),
				column({id: "serialNumber", header: t("Serial number"), resizable: true, width: 160}),
				datecolumn({id: "validFrom", header: t("Valid from")}),
				datecolumn({id: "validUntil", header: t("Valid until")}),
				column({id: "isValid", header: t("Valid"), width: 80, renderer: (v: boolean) => v ? t("Yes") : t("No")}),
				menucolumn({
					hidden: !mayWrite,
					menu: menu({},
						btn({
							icon: "download",
							text: t("Download"),
							title: t("Download the certificate with its private key, protected by its password, like for a desktop mail program"),
							handler: (button) => {
								const record = this.certificates.store.get(button.parent!.dataSet.rowIndex)!;
								void client.downloadBlobId("community-smime-certificate-" + record.id, "certificate.p12");
							}
						}),
						btn({
							icon: "delete",
							text: t("Delete"),
							handler: async (button) => {
								const record = this.certificates.store.get(button.parent!.dataSet.rowIndex)!;
								await jmapds("SmimeCertificate").confirmDestroy([record.id]);
							}
						})
					)
				})
			]
		});

		this.publicCertificates = table({
			cls: "smime-certificates",
			store: datasourcestore({
				dataSource: jmapds("SmimePublicCertificate"),
				sort: [{property: "email", isAscending: true}]
			}),
			emptyStateHtml: t("The certificate of someone who sends you a signed message is added when you open it. You can also add the certificate file that someone gave you.").htmlEncode(),
			columns: [
				column({id: "email", header: t("E-mail"), resizable: true, width: 220}),
				column({id: "issuer", header: t("Issued by"), resizable: true, width: 200}),
				datecolumn({id: "validUntil", header: t("Valid until")}),
				column({
					id: "problem",
					header: t("Trusted"),
					resizable: true,
					width: 220,
					// from the certificate, so as text
					renderer: (problem: string | null) => problem ?
						comp({cls: "hbox smime-problem", title: problem},
							comp({tagName: "i", cls: "icon", text: "warning"}),
							comp({text: problem})
						) :
						comp({text: t("Yes")})
				}),
				menucolumn({
					menu: menu({},
						btn({
							icon: "delete",
							text: t("Delete"),
							handler: async (button) => {
								const record = this.publicCertificates.store.get(button.parent!.dataSet.rowIndex)!;
								await jmapds("SmimePublicCertificate").confirmDestroy([record.id]);
							}
						})
					)
				})
			]
		});

		this.items.add(
			comp({cls: "vbox fit scroll pad"},
				h3(t("Certificates of this account")),
				tbar({},
					this.alwaysSignField = checkbox({
						type: "switch",
						label: t("Sign new messages"),
						hidden: !mayWrite,
						value: !!account.smime?.alwaysSign,
						listeners: {
							change: ({newValue}) => void this.setAlwaysSign(!!newValue)
						}
					}),
					"->",
					this.passwordButton = btn({
						icon: "lock",
						text: t("Forget password"),
						hidden: true,
						handler: () => void this.togglePassword()
					}),
					btn({
						icon: "add",
						cls: "filled primary",
						text: t("Add certificate"),
						hidden: !mayWrite,
						handler: () => void this.add()
					})
				),
				this.certificates,
				tbar({},
					h3(t("Certificates of others")),
					"->",
					btn({
						icon: "add",
						text: t("Add certificate"),
						title: t("Add the certificate file (.pem, .crt or .cer) of someone you want to send encrypted messages"),
						handler: () => void this.importPublicCertificate()
					})
				),
				comp({tagName: "p", text: t("Messages to these addresses can be encrypted.")}),
				this.publicCertificates
			)
		);

		this.on("render", () => {
			void this.certificates.store.load();
			void this.publicCertificates.store.load();
			void this.updatePasswordButton();
		});
	}

	/**
	 * Whether the password is in the session
	 */
	private async updatePasswordButton() {
		const result = await client.jmap("SmimeCertificate/unlock", {emailAccountId: this.account.id});
		this.isUnlocked = result.isUnlocked;
		this.passwordButton.hidden = false;
		this.passwordButton.icon = this.isUnlocked ? "lock" : "lock_open";
		this.passwordButton.text = this.isUnlocked ? t("Forget password") : t("Enter password");
	}

	private async togglePassword() {
		if (this.isUnlocked) {
			await client.jmap("SmimeCertificate/lock", {emailAccountId: this.account.id});
		} else {
			await askPassword(this.account.id);
		}
		await this.updatePasswordButton();
	}

	/**
	 * Upload a PKCS#12 file with its password
	 */
	private async add() {
		const [file] = await browser.pickLocalFiles(false, false, ".p12,.pfx,application/x-pkcs12");
		if (!file) {
			return;
		}
		let text = "";
		this.mask();
		try {
			const blob = await client.upload(file);
			for (;;) {
				const password = await Window.prompt({
					title: t("Add certificate"),
					inputLabel: t("Password of the certificate"),
					fieldType: "password",
					text
				});
				if (password === undefined) {
					return;
				}
				const response = await client.jmap("SmimeCertificate/set", {
					create: {c: {emailAccountId: this.account.id, blobId: blob.id, password}}
				});
				const error = response.notCreated?.c;
				if (!error) {
					break;
				}
				if (!error.properties?.includes("password")) {
					void Window.error(error.validationErrors?.blobId?.description ?? error.description ?? error.type);
					return;
				}
				text = error.validationErrors?.password?.description ?? t("The password of the certificate is wrong");
			}
			Notifier.success(t("The certificate is added."));
			await this.certificates.store.reload();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
		}
	}

	/**
	 * Add the certificate file of someone else, see {@link addPublicCertificate}
	 */
	private async importPublicCertificate() {
		const [file] = await browser.pickLocalFiles(false, false, ".pem,.crt,.cer,.der,application/x-x509-ca-cert,application/pkix-cert");
		if (!file) {
			return;
		}
		this.mask();
		try {
			const blob = await client.upload(file);
			if (await addPublicCertificate({blobId: blob.id})) {
				await this.publicCertificates.store.reload();
			}
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
		}
	}

	private async setAlwaysSign(alwaysSign: boolean) {
		try {
			const response = await client.jmap("EmailAccount/set", {update: {[this.account.id]: {smime: {alwaysSign}}}});
			const error = response.notUpdated?.[this.account.id];
			if (error) {
				throw error;
			}
			this.account.smime = {alwaysSign};
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		}
	}
}
