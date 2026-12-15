import {FormWindow, groupchips, groupDS} from "@intermesh/groupoffice-core";
import {
	ArrayField,
	arrayfield, autocompletechips,
	btn, checkbox, checkboxselectcolumn, column,
	comp,
	containerfield, datasourcestore,
	fieldset,
	numberfield, select,
	t, table,
	tbar, TextField,
	textfield
} from "@intermesh/goui";

export class ImapAuthServerDialog extends FormWindow {
	private arrayFld: ArrayField;
	private smtpUserNameFld: TextField;
	private smtpPasswordFld: TextField;

	constructor() {
		super("ImapAuthServer");
		this.resizable = true;
		this.closable = true;
		this.maximizable = true;
		this.width = 800
		this.height = 1000;

		this.title = t("Server")

		const imapServerFs = fieldset({
				legend: t("IMAP Server")
			},
			comp({html: t("Enter the domains this imap server should be used to authenticate. Users must login with their e-mail address and if the domain matches this profile it will be used.", "community", "imapauthenticator")}),
			comp({html: t("Use a '*' to match all domains.", "community", "imapauthenticator")}),
			this.arrayFld = arrayfield({
				required: true,
				name: "domains",
				label: t("Domains"),
				buildField: () => {
					const field = containerfield({
							cls: "group",
						},

						textfield({
							flex: 1,
							label: t("Name"),
							name: "name",
							placeholder: "example.com",
							required: true
						}),

						btn({
							icon: "delete",
							title: "Delete",
							handler: (btn) => {
								field.remove();
							}
						})
					);

					return field;
				}
			}),
			tbar({},
				'->',
				btn({
					icon: "add",
					cls: "primary filled",
					handler: () => {
						this.arrayFld.addValue({
							name: ""
						});
					}
				})
			),
			textfield({
				name: "imapHostname",
				label: t("Hostname"),
				required: true
			}),

			comp({cls: "flow"},
				select({
					flex: 1,
					name: "imapEncryption",
					label: t("Encryption"),
					value: "tls",
					options: [
						{value: "tls", name: "TLS"},
						{value: "ssl", name: "SSL"},
						{value: null, name: t("None")}
					],
					listeners: {
						setvalue: ({newValue}) => {
							setTimeout(() => {
								this.form.findField("imapValidateCertificate")!.disabled = (newValue == null)
							})
						}
					}
				}),
				checkbox({
					flex: 2,
					type: "switch",
					name: "imapValidateCertificate",
					value: true,
					label: t("Validate certificate")
				}),

				numberfield({
					flex: 1,
					decimals: 0,
					name: "imapPort",
					label: t("Port"),
					required: true,
					value: 143
				}),
			),



			checkbox({
				type: "switch",
				name: "removeDomainFromUsername",
				label: t("Remove domain from username", "community", "imapauthenticator"),
				hint: t("Users must login with their full e-mail adress. Enable this option if the IMAP expects. the username without domain.", "community", "imapauthenticator")
			})
		);

		this.smtpUserNameFld = textfield({
			name: 'smtpUsername',
			label: t('Username'),
		});
		this.smtpPasswordFld = textfield({
			type: "password",
			name: 'smtpPassword',
			label: t('Password'),
		});

		const smtpServerFs = fieldset({
				legend: t("SMTP Server")
			},
			textfield({
				name: "smtpHostname",
				label: t("Hostname"),
			}),

			comp({cls: "flow"},

				select({
					flex: 1,
					name: "smtpEncryption",
					label: t("Encryption"),
					value: "tls",
					options: [
						{value: "tls", name: "TLS"},
						{value: "ssl", name: "SSL"},
						{value: null, name: t("None")}
					],
					listeners: {
						setvalue: ({newValue}) => {
							setTimeout(() => {
								this.form.findField("smtpValidateCertificate")!.disabled = (newValue == null)
							})
						}
					}
				}),
				checkbox({
					flex: 2,
					type: "switch",
					name: "smtpValidateCertificate",
					value: true,
					label: t("Validate certificate")
				}),
				numberfield({
					flex: 1,
					decimals: 0,
					name: "smtpPort",
					label: t("Port"),
					value: 587
				}),
			),

			checkbox({
				type: "switch",
				name: "smtpUseUserCredentials",
				label: t("Use IMAP credentials"),
				hint: t("Enable this if the SMTP server credentials are identical to the IMAP server."),
				listeners: {
					setvalue: ({newValue, oldValue}) => {
						this.smtpUserNameFld.disabled = newValue;
						this.smtpUserNameFld.hidden = newValue;
						this.smtpPasswordFld.disabled = newValue;
						this.smtpPasswordFld.hidden = newValue;
					}
				}
			}),
			this.smtpUserNameFld,
			this.smtpPasswordFld

		);

		const userOptionsFs = fieldset({
				legend: t("User Options")
			},
			groupchips()
		);

		this.generalTab.items.add(imapServerFs, smtpServerFs, userOptionsFs);

		this.form.on("beforeload", ({data}) => {
			// The server returns [{serverId, groupId}], the group chips use group IDs
			if (data.groups) {
				data.groups = data.groups.map((g: any) => g.groupId);
			}
		});

		this.form.on("beforesave", ({data}) => {
			const currentId = this.form.currentId;

			// The SMTP server uses the credentials of the user, don't keep old ones
			if(data.smtpUseUserCredentials) {
				data.smtpUsername = null;
				data.smtpPassword = null;
			}

			if(data.groups) {
				const arGrp = data.groups;
				delete data.groups;
				data.groups = [];
				for (const groupId of arGrp) {
					data.groups.push({serverId: currentId, groupId: groupId});
				}
			}
		});
	}
}