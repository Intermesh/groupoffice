import {FieldSetDialog} from "@intermesh/groupoffice-core";
import {
	AutocompleteChips,
	autocompletechips,
	checkbox,
	CheckboxField,
	column,
	datasourcestore,
	DataSourceStore,
	Fieldset,
	radio,
	RadioField,
	t,
	table,
	Table
} from "@intermesh/goui";
import {addressBookDS} from "./Index.js";

/**
 * The dialog for a custom field set of contacts. A field set can be limited to persons or organizations, and to
 * address books. This is saved in the filter of the field set, see matchesFieldSetFilter().
 */
export class ContactFieldSetDialog extends FieldSetDialog {
	private readonly enableFor: RadioField;
	private readonly enableAddressBookFilter: CheckboxField;
	private readonly addressBooks: AutocompleteChips<Table<DataSourceStore>>;

	/**
	 * The filter as it was loaded, to keep properties that this dialog doesn't know
	 */
	private filter: Record<string, any> = {};

	constructor() {
		super();

		this.stateId = "addressbook-custom-field-set-dialog";

		// These fields have no name: they're not properties of the field set, but are saved in its filter
		this.generalTab.findChildByType(Fieldset)!.items.add(
			this.enableFor = radio({
				label: t("Enable for"),
				type: "button",
				value: "all",
				options: [
					{text: t("All"), value: "all"},
					{text: t("Contacts"), value: "contacts"},
					{text: t("Organizations"), value: "organizations"}
				]
			}),
			this.enableAddressBookFilter = checkbox({
				label: t("Only show this field set for selected address books"),
				listeners: {
					setvalue: ({newValue}) => {
						this.addressBooks.disabled = !newValue;
					}
				}
			}),
			this.addressBooks = autocompletechips({
				label: t("Address books"),
				disabled: true,
				list: table({
					headers: false,
					rowSelectionConfig: {
						multiSelect: true
					},
					store: datasourcestore({
						dataSource: addressBookDS,
						queryParams: {
							limit: 20
						},
						sort: [{property: "name", isAscending: true}]
					}),
					columns: [
						column({
							id: "name"
						})
					]
				}),
				chipRenderer: async (chip, value) => {
					const addressBook = await addressBookDS.single(value);
					chip.text = addressBook?.name ?? "?";
				},
				pickerRecordToValue(field, record): any {
					return record.id;
				},
				listeners: {
					autocomplete: ({target, input}) => {
						target.list.store.setFilter("autocomplete", {text: input});
						void target.list.store.load();
					}
				}
			})
		);

		this.form.on("load", ({data}) => {
			const filter = (data as any).filter;
			// PHP sends an empty filter as an array
			this.filter = filter && !Array.isArray(filter) ? filter : {};

			this.enableFor.value = this.filter.isOrganization === true ? "organizations" : this.filter.isOrganization === false ? "contacts" : "all";

			const addressBookIds = this.filter.addressBookId ?? [];
			this.addressBooks.value = (Array.isArray(addressBookIds) ? addressBookIds : [addressBookIds]).map(id => id + "");
			this.enableAddressBookFilter.value = this.addressBooks.value.length > 0;
		});

		this.form.on("beforesave", ({data}) => {
			const filter = {...this.filter};

			switch (this.enableFor.value) {
				case "contacts":
					filter.isOrganization = false;
					break;
				case "organizations":
					filter.isOrganization = true;
					break;
				default:
					delete filter.isOrganization;
			}

			const addressBookIds = this.enableAddressBookFilter.value ? this.addressBooks.value ?? [] : [];
			if (addressBookIds.length) {
				filter.addressBookId = addressBookIds;
			} else {
				delete filter.addressBookId;
			}

			(data as any).filter = filter;
		});
	}
}
