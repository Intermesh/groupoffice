import {AclItemEntity, AclOwnerEntity, client, customFields, JmapDataSource, modules, GroupCombo, RecipientPicker} from "@intermesh/groupoffice-core";
import {Settings} from "./Settings.js";
import {UserAddressbookSettingsPanel} from "./UserAddressbookSettingsPanel.js";
import {UserProfileSettingsPanel} from "./UserProfileSettingsPanel.js";
import {EntityID, t, translate} from "@intermesh/goui";
import {Main} from "./Main.js";
import {ContactCustomField} from "./ContactCustomField.js";
import {MultiContactCustomField} from "./MultiContactCustomField.js";
import {ContactFieldSetDialog} from "./ContactFieldSetDialog.js";
import {AddressBookCombo} from "./AddressBookCombo.js";
import {ContactDialog} from "./ContactDialog.js";
import {ContactDetail} from "./ContactDetail.js";
// also adds the address book to the recipient picker of core
import {ContactPicker} from "./ContactPicker.js";
import {registerVCardHandler} from "./VCardHandler.js";

export * from "./AddressBookCombo.js";
export * from "./ContactCombo.js";

translate.load(GO.lang.community.addressbook, "community", "addressbook");

export interface AddressBook extends AclOwnerEntity {
	name: string;
	createdBy: string;
	filesFolderId: string | null | undefined;
	salutationTemplate: string;
	groups: string[];
}

export interface Contact extends AclItemEntity {
	name?: string;
	isOrganization?: boolean;
	addressBookId?: string;
	photoBlobId?: string | null;
	jobTitle?: string;
	department?: string;
	gender?: 'M' | 'F' | 'N' | 'P' | null;
	organizationIds?: number[];
	phoneNumbers?: PhoneNumber[];
	emailAddresses?: EmailAddress[];
	addresses?: Address[];
	dates?: ContactDate[];
	urls?: ContactUrl[];
	prefixes?: string,
	suffixes?: string,
	color?: string,
	actionAt?: string;
	groups?: string[];
	starred?: boolean | null;
	vatNo?: string;
	vatReverseCharge?: boolean;
	IBAN?: string;
	registrationNumber?: string;
	debtorNumber?: string;
	notes?: string;
}

interface PhoneNumber {
	type: string;
	number: string;
}

interface EmailAddress {
	type: string;
	email: string;
}

interface Address {
	type: string;
	address?: string;
	zipCode?: string;
	city?: string;
	state?: string;
	countryCode?: string;
}

interface ContactDate {
	type: string;
	date: string;
}

export interface ContactUrl {
	type: string;
	url: string;
}

export const addressBookDS = new JmapDataSource<AddressBook>("AddressBook");
export const contactDS = new JmapDataSource<Contact>("Contact");
export const addressBookGroupDS = new JmapDataSource("AddressBookGroup");

export const typeStoreData = function (langKey: string) {
	const types = t(langKey, "community", "addressbook");

	return Object.entries(types).map(([value, name]) => ({
		value,
		name
	}));
}

/**
 * A dialog for a new contact or organization that is linked to another item. It's created in the address book of that
 * item when it has one, for example when it's a contact too.
 *
 * @param isOrganization
 * @param data The item to link to
 */
function linkWindow(isOrganization: boolean, data: any) {
	const dlg = new ContactDialog(isOrganization);

	if (data?.addressBookId) {
		dlg.form.findField("addressBookId")!.value = data.addressBookId;
	}

	return dlg;
}

customFields.registerType(new ContactCustomField());
customFields.registerType(new MultiContactCustomField());
customFields.registerFieldSetDialog("Contact", ContactFieldSetDialog);

/**
 * Lets the user pick one contact, also one without an e-mail address. Used by the ExtJS e-mail module, see
 * go.modules.community.addressbook.selectContact.
 *
 * @param query Search for this text in all address books when the picker opens
 * @return The id of the contact, or undefined when the picker was closed without picking one
 */
function selectContact(query = ""): Promise<EntityID | undefined> {
	return new Promise(resolve => {
		const picker = new RecipientPicker([
			class extends ContactPicker {
				constructor() {
					super({emailRequired: false, multiSelect: false, query});
				}
			}
		]);

		let picked: EntityID | undefined;
		picker.on("select", ({recipients}) => {
			// the recipient id is "Contact:<id>"
			picked = recipients[0]?.id.toString().replace("Contact:", "");
		});
		picker.on("close", () => {
			resolve(picked);
		});
		picker.show();
	});
}

/**
 * The parts of the name of a person
 */
interface ContactName {
	firstName?: string;
	middleName?: string;
	lastName?: string;
}

/**
 * Opens the dialog for a new contact with the given name and e-mail address. Used by the ExtJS e-mail module, see
 * go.modules.community.addressbook.createContact.
 *
 * @param name The parts of the name, or the full name. Of a full name the first word becomes the first name and the rest
 *   the last name.
 * @param email
 * @param countryCode Adds an address in this country, for example the country of the e-mail domain
 */
function createContact(name: string | ContactName, email: string, countryCode?: string) {
	const dlg = new ContactDialog();

	if (typeof name === "string") {
		const [firstName = "", ...lastName] = name.trim().split(/\s+/);
		name = {firstName, lastName: lastName.join(" ")};
	}

	// not with form.value, which would clear the default address book
	for (const part of ["firstName", "middleName", "lastName"] as const) {
		if (name[part]) {
			dlg.form.findField(part)!.value = name[part];
		}
	}
	dlg.form.findField("emailAddresses")!.value = [{type: "work", email}];
	if (countryCode) {
		dlg.form.findField("addresses")!.value = [{type: "work", countryCode}];
	}
	dlg.show();
}

/**
 * Opens the dialog of the contact with the e-mail address added. Used by the ExtJS e-mail module, see
 * go.modules.community.addressbook.addEmailToContact.
 *
 * @param id The contact or organization
 * @param email
 */
async function addEmailToContact(id: EntityID, email: string) {
	const contact = await contactDS.single(id);
	if (!contact) {
		return;
	}

	const dlg = new ContactDialog(contact.isOrganization);
	dlg.show();
	await dlg.load(id);

	// set the field after the load, so it counts as a change and is saved
	const field = dlg.form.findField("emailAddresses")!;
	field.value = [...(field.value as Contact["emailAddresses"] ?? []), {type: "work", email}];
}

modules.register({
	name:  "addressbook",
	package: "community",

	init() {
		go.modules.community.addressbook.selectContact = selectContact;
		go.modules.community.addressbook.createContact = createContact;
		go.modules.community.addressbook.addEmailToContact = addEmailToContact;

		client.on("authenticated", ({session}) => {
			if (session.capabilities["go:community:addressbook"]) {
				registerVCardHandler();
			}
		});
	},

	panels: {
		addressbook: {
			cmp: Main,
			title: t("Address book"),
			routes: {
				"^addressbook/(\\d+)$"(addressBookId) {
					this.show();
					void this.showAddressBook(addressBookId);
				},
				"^contact/(\\d+)$"(contactId) {
					this.show();
					this.showContact(contactId);
				}
			}
		}
	},

	userSettingsPanels: [UserAddressbookSettingsPanel, UserProfileSettingsPanel],
	systemSettingsPanels: [Settings],

	/**
	 * Title of the module in start menu and main tabs
	 */
	// title: t("Address book"),

	/**
	 * Entities of the address book module
	 */
	entities: [{

		/**
		 * Client name it sends to the server
		 */
		name: "Contact",




		// /**
		//  * Override the custom field set dialog when creating it for a contact in system settings
		//  */
		customFields: {
			fieldSetDialog: "go.modules.community.addressbook.CustomFieldSetDialog"
		},
		/**
		 * Relations that can be fetched in stores and detail views
		 */
		relations: {
			organizations: {store: "Contact", fk: "organizationIds"},
			creator: {store: "Principal", fk: "createdBy"},
			modifier: {store: "Principal", fk: "modifiedBy"},
			addressbook: {store: "AddressBook", fk: "addressBookId"}
		},

		/**
		 * Filter definitions
		 *
		 * Will be used by query fields where you can use these like:
		 *
		 * name: Piet,John age: < 40
		 *
		 * Or when adding custom saved filters.
		 */
		filters: {
			text: {
				wildcards: false,
				type: "string",
				multiple: false,
				title: t("Query")
			},
			comment: {
				title: t("Comment"),
				multiple: true,
				type: 'string'
			},
			lastcontactat: {
				title: t("Last contact at"),
				multiple: false,
				type: 'date'
			},
			commentedat: {
				title: t("Commented at"),
				multiple: false,
				type: 'date'
			},
			modifiedat: {
				title: t("Modified at"),
				multiple: false,
				type: 'date'
			},
			modifiedBy: {
				title: t("Modified by"),
				multiple: true,
				type: 'string'
			},
			createdat: {
				title: t("Created at"),
				multiple: false,
				type: 'date'
			},
			createdby: {
				title: t("Created by"),
				multiple: true,
				type: 'string'
			},
			addressBookId: {
				title: t("Address book"),
				multiple: false,
				type: AddressBookCombo
			},
			isOrganization: {
				title: t('Type'),
				multiple: false,
				type: 'select',
				options: [
					{
						value: true,
						title: t("Organization", 'addressbook', 'community')
					},
					{
						value: false,
						title: t("Contact", 'addressbook', 'community')
					}
				]
			},
			name: {
				title: t("Name"),
				type: "string",
				multiple: true
			},
			lastName: {
				title: t("Last name"),
				type: "string",
				multiple: true
			},
			firstName: {
				title: t("First name"),
				type: "string",
				multiple: true
			},
			notes: {
				title: t("Notes"),
				multiple: true,
				type: 'string'
			},
			email: {
				title: t("E-mail"),
				type: "string",
				multiple: true
			},
			phone: {
				title: t("Phone"),
				type: "string",
				multiple: true
			},
			country: {
				title: t("Country"),
				type: "string",
				multiple: true
			},
			zip: {
				title: t("ZIP code"),
				type: "string",
				multiple: true
			},
			city: {
				title: t("City"),
				type: "string",
				multiple: true
			},
			state: {
				title: t("State"),
				type: "string",
				multiple: true
			},
			address: {
				title: t("Address"),
				type: "string",
				multiple: true
			},
			street: { //deprecated. Alias for "address"
				title: t("Street"),
				type: "string",
				multiple: true
			},
			jobTitle: {
				title: t("Job title") + "/" + t("LOB"),
				type: "string",
				multiple: true
			},
			department: {
				title: t("Department"),
				type: "string",
				multiple: true
			},
			org: {
				title: t("Organization"),
				type: "string",
				multiple: true
			},
			orgCity: {
				title: t("Organization") + ": " + t("City"),
				type: "string",
				multiple: true
			},
			orgCountry: {
				title: t("Organization") + ": " + t("Country"),
				type: "string",
				multiple: true
			},
			gender: {
				title: t("Gender"),
				type: "select",
				multiple: true,
				options: [{
					value: 'M',
					title: t("Male"),
				}, {
					value: 'F',
					title: t("Female")
				}, {
					value: 'N',
					title: t("Non-binary")
				}, {
					value: 'P',
					title: t("Won't say")
				}, {
					value: null,
					title: t("Unknown")
				}]
			},
			age: {
				title: t("Age"),
				multiple: false,
				type: 'number'
			},
			birthday: {
				title: t("Birthday"),
				multiple: false,
				type: 'date'
			},
			actiondate: {
				title: t("Action date"),
				multiple: false,
				type: 'date'
			},
			dateofbirth: {
				title: t("Date of birth"),
				multiple: false,
				type: 'date'
			},
			usergroupid: {
				title: t("User group"),
				multiple: true,
				type: GroupCombo
			},
			link: {
				title: t("Has links to..."),
				multiple: false,
				type: 'link'
			},
			isUser: {
				title: t("Is a user"),
				multiple: false,
				type: 'select',
				options: [
					{
						value: true,
						title: t("Yes")
					},
					{
						value: false,
						title: t("No")
					}
				]
			},
			isInGroup: {
				title: t("Is in a group"),
				multiple: false,
				type: 'select',
				options: [
					{
						value: true,
						title: t("Yes")
					},
					{
						value: false,
						title: t("No")
					}
				]
			},
			hasEmailAddresses: {
				title: t("Has e-mail addresses"),
				multiple: false,
				type: 'select',
				options: [
					{
						value: true,
						title: t("Yes")
					},
					{
						value: false,
						title: t("No")
					}
				]
			},
			hasPhoneNumbers: {
				title: t("Has phone numbers"),
				multiple: false,
				type: 'select',
				options: [
					{
						value: true,
						title: t("Yes")
					},
					{
						value: false,
						title: t("No")
					}
				]
			},
			hasOrganizations: {
				title: t("Has organizations"),
				multiple: false,
				type: 'select',
				options: [
					{
						value: true,
						title: t("Yes")
					},
					{
						value: false,
						title: t("No")
					}
				]
			},
			vatNo: {
				title: t("VAT number"),
				type: "string",
				multiple: true
			}
		},
		/**
		 * Link definitions
		 */
		links: [{

			/**
			 * Will filter only items that have isContact in the "filter" property.
			 * Contacts and Organizations are the same entity but have different link configurations
			 */
			filter: "isContact",

			/**
			 * Icon to show
			 */
			iconCls: "entity ic-person blue",

			/**
			 * Opens a dialog to create a new linked item
			 *
			 * @param entity eg. "Note"
			 * @param entityId
			 * @param data The item to link to
			 */
			linkWindow: (entity, entityId, data) => linkWindow(false, data),

			/**
			 * Return component for the detail view
			 */
			linkDetail: () => new ContactDetail()
		}, {

			/**
			 * Title for the link detail panel, menu item etc.
			 */
			title: t("Organization"),

			iconCls: "entity ic-business purple",

			/**
			 * Will filter only items that have isContact in the "filter" property.
			 * Contacts and Organizations are the same entity but have different link configurations
			 */
			filter: "isOrganization",

			/**
			 * Opens a dialog to create a new linked item
			 *
			 * @param entity eg. "Note"
			 * @param entityId
			 * @param data The item to link to
			 */
			linkWindow: (entity, entityId, data) => linkWindow(true, data),

			/**
			 * Return component for the detail view
			 */
			linkDetail: () => new ContactDetail()
		}]

	}, {
		name: "AddressBook",
		title: t("Address book")
	}, "AddressBookGroup"],

	/**
	 * Extra custom field types this module offers
	 */
	customFieldTypes: [
		"go.modules.community.addressbook.customfield.Contact",
		"go.modules.community.addressbook.customfield.MultiContact"
	],

	/**
	 * This panel will show in the select dialog for persons, e-mail addresses or phone numbers
	 *
	 * @see go.util.SelectDialog
	 */
	selectDialogPanels: [
		"go.modules.community.addressbook.SelectDialogPanel",
	],
})