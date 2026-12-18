import {CustomFieldCheckbox, FormWindow, groupchips, groupDS} from "@intermesh/groupoffice-core";
import {
	ArrayField,
	arrayfield,
	autocompletechips, btn, checkbox, CheckboxField,
	checkboxselectcolumn,
	column,
	comp, containerfield,
	datasourcestore, Field,
	fieldset, InputField, NumberField, numberfield, passwordfield, select,
	t,
	table, tbar, textarea, TextField, textfield
} from "@intermesh/goui";

export class LdapAuthServerDialog extends FormWindow {
	private arrayFld: ArrayField;
	private ldapUserNameFld: TextField;
	private ldapPasswordFld: TextField;
	private ldapUseAuthCb: CheckboxField;
	private createEmailCheckbox: CheckboxField;
	private syncUsersDeleteCb: CheckboxField;
	private syncUsersDelePercFld: NumberField;
	private syncGroupsDelePercFld: NumberField;
	private syncGroupsDeleteCb: CheckboxField;
	private syncGroupsCb!: CheckboxField;

	constructor() {
		super("LdapAuthServer");
		this.resizable = true;
		this.closable = true;
		this.maximizable = true;
		this.width = 800;
		this.height = 800;
		this.title = t("Server");

		this.ldapUserNameFld = textfield({
			name: 'username',
			disabled: true,
			label: t('Username'),
			autocomplete: "new-password",
			ignorePasswordManagers: true,
			placeholder: "cn=Administrator,dc=com"
		});
		this.ldapPasswordFld = passwordfield({
			name: 'password',
			disabled: true,
			label: t('Password'),
			autocomplete: "off"
		});

		const imapFs = fieldset({
				hidden: true,
				legend: t("IMAP Server"),
			},
			checkbox({
				type: "switch",
				label: t("Use e-mail instead of LDAP username as IMAP username", "community", "ldapauthenticator"),
				name: "imapUseEmailForUsername"
			}),
			textfield({
				name: "imapHostname",
				label: t("Imap Hostname")
			}),

			comp({
				cls: "flow"
			},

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
					name: 'imapValidateCertificate',
					label: t("Validate certificate"),
					value: true
				}),
				numberfield({
					flex: 1,
					decimals: 0,
					thousandsSeparator: "",
					name: "imapPort",
					label: t("Port"),
					value: 143
				}),
			)
		);

		const smtpFs = fieldset({
				legend: t("SMTP Server", "community", "ldapauthenticator"),
				hidden: true
			},
			textfield({
				name: "smtpHostname",
				label: t("SMTP Hostname"),
			}),
			comp({
					cls: "flow"
				},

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
						change: ({newValue}) => {
							setTimeout(()=>{
								this.form.findField("smtpValidateCertificate")!.disabled = (newValue == null)
							})
						}
					}
				}),

				checkbox({
					flex: 2,
					type: "switch",
					name: 'smtpValidateCertificate',
					label: t("Validate certicate"),
					value: true
				}),

				numberfield({
					flex: 1,
					decimals: 0,
					thousandsSeparator: "",
					name: "smtpPort",
					label: t("Port"),
					value: 587
				}),

			),


			checkbox({
				type: "switch",
				label: t("Use user credentials", "community", "ldapauthenticator"),
				name: "smtpUseUserCredentials",
				hint: t("Enable this if the SMTP server credentials are identical to the IMAP server.", "community", "ldapauthenticator"),
				listeners: {
					setvalue: ({newValue, oldValue}) => {
						const suf = this.form.findField("smtpUsername"),
							spf = this.form.findField("smtpPassword");
						if (spf && suf) {
							suf.hidden = newValue;
							spf.hidden = newValue;
							suf.disabled = newValue;
							spf.disabled = newValue;
						}
					}
				}
			}),

			textfield({
				name: "smtpUsername",
				label: t("Username")
			}),

			textfield({
				name: "smtpPassword",
				label: t("Password"),

			}),


		);

		const ldapServerFs = fieldset({
				legend: t("LDAP Server", "community", "ldapauthenticator"),
			},
			comp({html: t("Enter the domains this ldap server should be used to authenticate. Users must login with their e-mail address and if the domain matches this profile it will be used.", "community", "ldapauthenticator")}),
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
				name: "hostname",
				label: t("Hostname"),
				required: true
			}),
			comp({cls: "flow"},

				select({
					flex: 1,
					name: "encryption",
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
								this.form.findField("ldapVerifyCertificate")!.disabled = (newValue == null)
							})
						}
					}
				}),
				checkbox({
					flex: 2,
					type: "switch",
					name: 'ldapVerifyCertificate',
					label: t("Verify SSL certicate"),
					value: true
				}),
				numberfield({
					flex: 1,
					required: true,
					label: t("Port"),
					thousandsSeparator: "",
					name: "port",
					value: 389,
					decimals: 0
				})
			),
			this.ldapUseAuthCb = checkbox({
				type: "switch",
				label: t('Use authentication', 'ldapauthenticator'),
				// name: 'ldapUseAuthentication',
				hint: t("Enable this if the LDAP server requires authentication to lookup users or groups"),
				listeners: {
					setvalue: ({newValue, oldValue}) => {
						this.ldapUserNameFld.disabled = !newValue;
						this.ldapPasswordFld.disabled = !newValue;
					}
				}
			}),
			this.ldapUserNameFld,
			this.ldapPasswordFld,
			checkbox({
				type: "switch",
				label: t("Follow referrals"),
				name: 'followReferrals',
				value: true,
				hint: t("For older Microsoft ActiveDirectory installation this has to be disabled")
			})
		);

		const userFs = fieldset({
				legend: t("Users")
			},
			textfield({
				name: 'usernameAttribute',
				label: t("Username attribute"),
				value: "uid",
				required: true,
				hint: t("Use 'samaccountname' for Microsoft ActiveDirectory.")
			}),
			checkbox({
				type: "switch",
				name: 'loginWithEmail',
				label: t("Login with e-mail address")

			}),
			textarea({
				name: 'syncUsersQuery',
				label: t("User query"),
				required: true,
				value: "(objectClass=InetOrgPerson)",
				hint: t("For Microsoft ActiveDirectory use '(objectCategory=InetOrgPerson)'")
			}),
			textfield({
				name: "peopleDN",
				label: "peopleDN",
				required: true,
				value: "ou=people,dc=example,dc=com",
				hint: t("For Microsoft ActiveDirectory it's typically 'cn=Users,dc=example,dc=com'."),
			}),
			textfield({
				name: 'groupsDN',
				label: "groupsDN",
				required: true,
				value: "ou=people,dc=example,dc=com",
				hint: t("For Microsoft ActiveDirectory it's typically 'cn=Groups,dc=example,dc=com'."),
			}),
			this.createEmailCheckbox = checkbox({
				type: "switch",
				label: t("Create e-mail account for users"),
				listeners: {
					setvalue: ({newValue, oldValue}) => {
						imapFs.hidden = !newValue;
						smtpFs.hidden = !newValue;
						imapFs.findChildrenByType(InputField).forEach((fld) => {
							if (!(fld instanceof CheckboxField)) {
								fld.required = newValue;
							}
						});
					}
				}
			})
		);

		const userOptionsFs = fieldset({
				legend: t("User Options", "community", "ldapauthenticator"),
			},
			groupchips()
		);
		this.syncUsersDelePercFld = numberfield({
			name: "syncUsersMaxDeletePercentage",
			label: t("Max delete percentage", "community", "ldapauthenticator"),
			value: 5,
			decimals: 0,
			max: 100
		});
		this.syncUsersDeleteCb = checkbox({
			type: "switch",
			label: t("Delete users"),
			name: "syncUsersDelete",
			listeners: {
				setvalue: ({newValue, oldValue}) => {
					this.syncUsersDelePercFld.hidden = !newValue;
				}
			}
		});
		this.syncGroupsDelePercFld = numberfield({
			name: "syncGroupsMaxDeletePercentage",
			label: t("Max delete percentage", "community", "ldapauthenticator"),
			hidden: true,
			value: 5,
			decimals: 0,
			max: 100
		});
		this.syncGroupsDeleteCb = checkbox({
			type: "switch",
			label: t("Delete groups"),
			name: "syncGroupsDelete",
			hidden: true,
			listeners: {
				setvalue: ({newValue}) => {
					this.syncGroupsDelePercFld.hidden = !newValue || !this.syncGroupsCb?.value;
				}
			}
		});

		const syncFs = fieldset({
				legend: t("Synchronization")
			},
			checkbox({
				type: "switch",
				value: false,
				label: t('Synchronize users'),
				name: "syncUsers",
				listeners: {
					setvalue: ({newValue, oldValue}) => {
						if (!newValue) {
							// this.syncUsersDeleteCb.value = false;
						}
						this.syncUsersDeleteCb.disabled = !newValue;
						this.syncUsersDelePercFld.disabled = !newValue;
						// this.syncUsersDeleteCb.hidden = !newValue;
					}
				}
			}),
			this.syncUsersDeleteCb,
			this.syncUsersDelePercFld,
			this.syncGroupsCb = checkbox({
				type: "switch",
				value: false,
				label: t('Synchronize groups'),
				name: 'syncGroups',
				listeners: {
					setvalue: ({newValue}) => {
						this.syncGroupsDeleteCb.hidden = !newValue;
						this.syncGroupsDelePercFld.hidden = !newValue || !this.syncGroupsDeleteCb.value;
					},
					change: () => {
						// Deleting groups must be switched on deliberately, like in the old ExtJS form
						this.syncGroupsDeleteCb.value = false;
					}
				}
			}),
			this.syncGroupsDeleteCb,
			this.syncGroupsDelePercFld,
			textarea({
				name: "syncGroupsQuery",
				label: t("Group query"),
				required: true,
				value: "(objectClass=Group)",
				hint: t("For Microsoft ActiveDirectory use '(objectCategory=group)'")
			})
		);

		this.generalTab.items.add(ldapServerFs, userFs, imapFs, smtpFs, userOptionsFs, syncFs);

		this.form.on("load", ({data}) => {

			// The password is write only and never loaded, so the username tells if authentication is used
			this.ldapUseAuthCb.value = !!data.username;
			this.createEmailCheckbox.value = !!data.imapHostname;
		});

		this.form.on("beforeload", ({data}) => {
			// The server returns [{serverId, groupId}], the group chips use group IDs
			if (data.groups) {
				data.groups = data.groups.map((g: any) => g.groupId);
			}
		});

		this.form.on("beforesave", ({data}) => {
			const currentId = this.form.currentId;

			if (!this.ldapUseAuthCb.value) {
				data.username = null;
				data.password = null;
			}

			if (!this.createEmailCheckbox.value) {
				data.imapHostname = null;
			}

			if (data.groups) {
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