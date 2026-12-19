import {
	avatar,
	column,
	comp,
	Config,
	createComponent,
	datasourcestore,
	DataSourceStore,
	datecolumn,
	Format,
	h3,
	t,
	Table
} from "@intermesh/goui";
import {AclLevel, client, img, JmapDataSource, principalDS} from "@intermesh/groupoffice-core";
import {addressBookDS, Contact, contactDS} from "./Index";
import {genderText} from "./ContactDetail.js";

/**
 * Renders a part of the addresses of a contact, like the legacy grid did
 */
const addressPartRenderer = (part: string) => (columnValue: any, record: any) =>
	(record.addresses ?? []).map((a: Record<string, any>) => a[part]).filter((v: any) => !!v)
		.filter((v: any, i: number, all: any[]) => all.indexOf(v) === i).join(", ");

export class ContactGrid extends Table<DataSourceStore<JmapDataSource<Contact>, Contact>> {
	constructor() {
		const store = datasourcestore({
			dataSource: contactDS,
			queryParams: {
				limit: 20
			},
			filters: {
				permissionLevel: {permissionLevel: AclLevel.READ}
			},
			// the user chooses to sort persons on the first ("name") or last name
			sort: [{property: client.user.addressBookSettings?.sortBy ?? "name", isAscending: true}],
			relations: {
				creator: {
					dataSource: principalDS,
					path: "createdBy"
				},
				modifier: {
					dataSource: principalDS,
					path: "modifiedBy"
				},
				organizations: {
					dataSource: contactDS,
					path: "organizationIds"
				},
				addressbook: {
					dataSource: addressBookDS,
					path: "addressBookId"
				}
			}
		});

		const columns = [
			column({
				id: "index",
				width: 48,
				renderer: (columnValue, record, td, table, storeIndex) => {
					const sortProperty = table.store.sort[0]?.property;
					if (sortProperty !== "name" && sortProperty !== "firstName" && sortProperty !== "lastName") {
						return "";
					}

					const indexChar = (r: any) => {
						const v = r[r.isOrganization ? "name" : sortProperty];
						return typeof v === "string" && v ? v[0].toUpperCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '') : "";
					};

					const char = indexChar(record);
					if (!char) {
						return "";
					}

					const lastRecord = storeIndex > 0 ? table.store.get(storeIndex - 1) : undefined;

					return !lastRecord || indexChar(lastRecord) !== char ? h3({text: char}) : "";
				}
			}),
			column({
				id: "id",
				header: t("ID"),
				sortable: true,
				hidden: true,
				width: 60
			}),
			column({
				id: 'photoBlobId',
				width: 75,
				sortable: false,
				renderer: (value, record) => {
					return comp({cls: "meta"},
						record?.photoBlobId ?
							img({
								cls: "goui-avatar",
								blobId: value,
								title: record.name
							}) :
							avatar({
								...(record.isOrganization ? {
									displayName: record.name,
									icon: "business"
								} : {displayName: record.name})
							}));
				}
			}),
			column({
				header: t("Name"),
				id: "name",
				width: 220,
				resizable: true,
				sortable: true,
				renderer: (columnValue, record) => {
					const name = comp({text: columnValue ?? ""});
					// the color is chosen per contact, so it can't be a class
					if (record.color && /^[0-9a-f]{6}$/i.test(record.color)) {
						name.el.style.color = "#" + record.color;
					}
					return name;
				}
			}),
			column({
				id: "gender",
				header: t("Gender"),
				width: 160,
				hidden: true,
				sortable: true,
				renderer: (columnValue) => genderText(columnValue)
			}),
			column({
				id: "organizations",
				header: t("Organizations"),
				sortable: false,
				width: 300,
				renderer: (columnValue) => {
					return columnValue ? columnValue.column("name").join(", ") : "";
				}
			}),
			column({
				id: "addressbook",
				header: t("Address book"),
				sortable: false,
				renderer: (columnValue) => {
					if (columnValue)
						return columnValue.name;
				},
				width: 200,
				hidden: true
			}),
			datecolumn({
				id: "lastContactAt",
				header: t("Last contact at"),
				width: 160,
				sortable: true
			}),
			datecolumn({
				id: "createdAt",
				header: t("Created at"),
				sortable: true,
				width: 160,
				hidden: true
			}),
			column({
				id: "creator",
				header: t("Created by"),
				width: 160,
				hidden: true,
				renderer: (columnValue) => {
					if (columnValue)
						return columnValue.displayName;
				}
			}),
			column({
				id: "modifier",
				header: t("Modified by"),
				width: 160,
				hidden: true,
				renderer: (columnValue) => {
					if (columnValue)
						return columnValue.displayName;
				}
			}),
			column({
				id: "jobTitle",
				header: t("Job title"),
				width: 160,
				sortable: true,
				hidden: true
			}),
			column({
				id: "department",
				header: t("Department"),
				width: 160,
				sortable: true,
				hidden: true
			}),
			column({
				id: "registrationNumber",
				header: t("Registration number"),
				width: 160,
				sortable: true,
				hidden: true
			}),
			column({
				id: "debtorNumber",
				header: t("Debtor number"),
				width: 160,
				sortable: true,
				hidden: true
			}),
			column({
				id: "IBAN",
				header: t("IBAN"),
				width: 160,
				sortable: true,
				hidden: true
			}),
			column({
				id: "vatNo",
				header: t("VAT number"),
				width: 160,
				sortable: true,
				hidden: true
			}),
			column({
				id: "phoneNumbers",
				header: t("Phone numbers"),
				sortable: false,
				width: 300,
				hidden: true,
				renderer: (columnValue) => {
					return columnValue ? columnValue.column("number").join(", ") : "";
				}
			}),
			column({
				id: "emailAddresses",
				header: t("E-mail addresses"),
				sortable: false,
				width: 300,
				hidden: true,
				renderer: (columnValue) => {
					return columnValue ? columnValue.column("email").join(", ") : "";
				}
			}),
			column({
				id: "firstName",
				header: t("First name"),
				sortable: true,
				width: 160,
				hidden: true
			}),
			column({
				id: "middleName",
				header: t("Middle name"),
				sortable: true,
				width: 160,
				hidden: true
			}),
			column({
				id: "lastName",
				header: t("Last name"),
				sortable: true,
				width: 160,
				hidden: true
			}),
			column({
				id: "birthday",
				header: t("Birthday"),
				sortable: true,
				width: 160,
				hidden: true,
				renderer: (columnValue, record) => {
					if (!record.dates) {
						return "";
					}
					const birthday = record.dates.find((date: { type: string, date: string }) => date.type === "birthday");
					return birthday ? Format.date(birthday.date) : "";
				}
			}),
			column({
				id: "age",
				header: t("Age"),
				sortable: true,
				width: 160,
				hidden: true,
				// the server returns 0 without a birthday
				renderer: (columnValue) => columnValue ? columnValue : ""
			}),
			datecolumn({
				id: "actionAt",
				header: t("Action date"),
				sortable: true,
				width: 160,
				hidden: true
			}),
			column({
				id: "address",
				header: t("Address"),
				sortable: true,
				width: 300,
				hidden: true,
				renderer: addressPartRenderer("address")
			}),
			column({
				id: "zipCode",
				header: t("ZIP code"),
				sortable: true,
				width: 300,
				hidden: true,
				renderer: addressPartRenderer("zipCode")
			}),
			column({
				id: "city",
				header: t("City"),
				sortable: true,
				width: 300,
				hidden: true,
				renderer: addressPartRenderer("city")
			}),
			column({
				id: "state",
				header: t("State"),
				sortable: true,
				width: 300,
				hidden: true,
				renderer: addressPartRenderer("state")
			}),
			column({
				id: "country",
				header: t("Country"),
				sortable: true,
				width: 300,
				hidden: true,
				renderer: addressPartRenderer("country")
			})
		];

		super(store, columns);
		this.headers = true;
		this.scrollLoad = true;
	}
}

export const contactgrid = (config?: Config<ContactGrid>) => createComponent(new ContactGrid(), config);