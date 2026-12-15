import {AppSettingsPanel, customFields, FormFieldset, modules, User, userDS} from "@intermesh/groupoffice-core";
import {
	ArrayField,
	arrayfield,
	autocompletechips,
	btn,
	column,
	comp,
	ContainerField,
	containerfield,
	datasourceform,
	DataSourceForm,
	datasourcestore,
	datefield,
	fieldset,
	hr,
	radio,
	select,
	t,
	table,
	textarea,
	textfield,
	Window
} from "@intermesh/goui";
import {contactDS} from "./Index";

/**
 * Edits the profile contact of the user (the contact with goUserId = user id) through the "profile" property of the
 * user, like the old ExtJS panel did. The server then finds or creates the right contact.
 */
export class UserProfileSettingsPanel extends AppSettingsPanel {
	private readonly form: DataSourceForm<User>;

	constructor() {
		super();

		this.title = t("Profile");
		this.icon = "person";

		this.form = datasourceform({
				dataSource: userDS
			},
			// keepUnknownValues is false so the contact id isn't sent. With an id the server only links that contact
			// as profile and ignores the other values.
			containerfield({name: "profile", keepUnknownValues: false},

				fieldset({},
					// The parts of the name, like in the contact dialog. The server builds the name from them.
					comp({cls: "flow"},
						textfield({name: "prefixes", label: t("Prefix"), width: 100}),
						textfield({name: "firstName", label: t("First"), flex: 1}),
						textfield({name: "middleName", label: t("Middle"), width: 120}),
						textfield({name: "lastName", label: t("Last"), flex: 1}),
						textfield({name: "suffixes", label: t("Suffix"), width: 100})
					),
					comp({cls: "flow"},
						textfield({name: "initials", label: t("Initials"), width: 120}),
						textfield({name: "salutation", label: t("Salutation"), flex: 1})
					),
					textfield({
						name: "jobTitle",
						label: t("Job title")
					}),
					textfield({
						name: "department",
						label: t("Department")
					}),
					radio({
						name: "gender",
						type: "box",
						value: null,
						options: [
							{text: t("Unknown"), value: null},
							{text: t("Male"), value: 'M'},
							{text: t("Female"), value: 'F'},
						]
					}),
					autocompletechips({
						label: t("Organizations"),
						name: "organizationIds",
						list: table({
							headers: false,
							store: datasourcestore({
								dataSource: contactDS,
								filters: {
									defaults: {
										isOrganization: true
									}
								}
							}),
							columns: [
								column({
									id: "name"
								})
							]
						}),
						chipRenderer: async (chip, value) => {
							contactDS.single(value).then(record => {
								chip.text = record.name!;
							});
						},
						// Enter on a name that isn't in the list creates the organization in the address book of the
						// users, like the old panel did
						textInputToValue: async (text: string) => {
							const name = text.trim();
							if(!name) {
								return false;
							}
							try {
								const organization = await contactDS.create({
									name,
									isOrganization: true,
									addressBookId: modules.get("core", "core")?.settings.userAddressBookId
								});
								return organization.id;
							} catch(e) {
								void Window.error(e);
								return false;
							}
						},
						listeners: {
							autocomplete: ({target, input}) => {
								target.list.store.setFilter("autocomplete", {text: input});
								void target.list.store.load();
							}
						}
					})
				),
				fieldset({},
					hr(),
					comp({tagName: "h3", html: t("Communication")}),
					arrayfield({
						name: "phoneNumbers",
						buildField: () => {
							return containerfield({cls: "group"},
								select({
									name: "type",
									label: t("Type"),
									valueField: "value",
									textRenderer: (t) => {
										return t.name
									},
									options: this.getSelectTypes("phoneTypes"),
									value: "work"
								}),
								textfield({
									name: "number",
									label: t("Number"),
									required: true
								}),
								btn({
									icon: "delete",
									handler: (btn) => {
										btn.findAncestorByType(ContainerField)!.remove();
									}
								})
							);
						}
					}),
					btn({
						width: 250,
						text: t("Add phone number"),
						handler: () => {
							(this.form.findField("phoneNumbers")! as ArrayField).addValue({});
						}
					}),
					arrayfield({
						name: "addresses",
						buildField: () => {
							return containerfield({},
								comp({cls: "hbox gap"},
									comp({cls: "flow gap", flex: 1},
										select({
											name: "type",
											label: t("Type"),
											textRenderer: (t) => {
												return t.name
											},
											options: this.getSelectTypes("addressTypes"),
											value: "work"
										}),
										textarea({
											name: "address",
											label: t("Address"),
											autoHeight: true
										}),
										textfield({
											name: "zipCode",
											label: t("ZIP code")
										}),
										textfield({
											name: "city",
											label: t("City")
										}),
										textfield({
											name: "state",
											label: t("State")
										}),
										select({
											name: "countryCode",
											label: t("Country"),
											options: this.getCountries(),
											textRenderer: (t) => {
												return t.name
											}
										})
									),
									hr(),
									btn({
										icon: "delete",
										handler: (btn) => {
											btn.findAncestorByType(ContainerField)!.remove();
										}
									})
								)
							)
						}
					}),
					btn({
						width: 250,
						text: t("Add street address"),
						handler: () => {
							(this.form.findField("addresses")! as ArrayField).addValue({});
						}
					}),
				),
				fieldset({},
					hr(),
					comp({tagName: "h3", html: t("Other")}),
					comp({cls: "flow gap", flex: 1},
						arrayfield({
							name: "dates",
							buildField: () => {
								return containerfield({cls: "group"},
									select({
										name: "type",
										label: t("Type"),
										valueField: "value",
										textRenderer: (t) => {
											return t.name
										},
										options: this.getSelectTypes("dateTypes"),
										value: "birthday"
									}),
									datefield({
										name: "date",
										label: t("Date"),
										required: true
									}),
									btn({
										icon: "delete",
										handler: (btn) => {
											btn.findAncestorByType(ContainerField)!.remove();
										}
									})
								)
							}
						}),
						btn({
							width: 250,
							text: t("Add date"),
							handler: () => {
								(this.form.findField("dates")! as ArrayField).addValue({});
							}
						})
					),
					comp({cls: "flow gap", flex: 1},
						arrayfield({
							name: "urls",
							buildField: () => {
								return containerfield({cls: "group"},
									select({
										name: "type",
										label: t("Type"),
										valueField: "value",
										textRenderer: (t) => {
											return t.name
										},
										options: this.getSelectTypes("urlTypes"),
										value: "homepage"
									}),
									textfield({
										name: "url",
										label: t("URL"),
										required: true
									}),
									btn({
										icon: "delete",
										handler: (btn) => {
											btn.findAncestorByType(ContainerField)!.remove();
										}
									})
								)
							}
						}),
						btn({
							width: 250,
							text: t("Add online url"),
							handler: () => {
								(this.form.findField("urls")! as ArrayField).addValue({});
							}
						})
					)
				),
				...customFields.getFieldSets("Contact")
					.filter(fs => fs.permissionLevel > 10)
					.map(fs => new FormFieldset(fs))
			)
		);

		this.items.add(this.form);
	}

	/**
	 * The profile is always shown, also for users without access to the address book, like the old ExtJS panel did.
	 */
	public isAllowed(user: User): boolean {
		return true;
	}

	async save() {
		return this.form.submit();
	}

	async load(user: User) {
		this.form.currentId = user.id;
		this.form.value = {profile: user.profile ?? {}};
	}

	// Separate from getSelectTypes because translate on types doesn't work without package and module
	private getCountries() {
		const countries = t("countries");

		return Object.entries(countries).map(([value, name]) => ({
			value,
			name
		}));
	}

	private getSelectTypes(translateKey: string) {
		const types = t(translateKey, "community", "addressbook");

		return Object.entries(types).map(([value, name]) => ({
			value,
			name
		}));
	}
}