import {modules} from "@intermesh/groupoffice-core";
import {
	AutocompleteChips,
	btn,
	column,
	comp,
	createComponent,
	datasourcestore,
	DataSourceStore,
	EntityID,
	FieldConfig,
	h3,
	p,
	t,
	table,
	Table,
	Window
} from "@intermesh/goui";
import {contactDS} from "./Index";

/**
 * Picks organizations of the address book and creates new ones in the address book of the users, like the old
 * organization combo did. Without a match the empty state of the list offers to create the typed name, and Enter does
 * the same. With matches a "Create new" entry below the list creates a name that is part of an existing organization.
 */
export class OrganizationChips extends AutocompleteChips<Table<DataSourceStore>> {

	private readonly emptyHeading;
	private readonly emptyDescription;
	private readonly emptyCreateBtn;
	private input = "";

	constructor() {
		super(table({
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
		}));

		// Guides to creating the organization when the list has no match
		this.list.emptyState = comp({cls: "list-empty-state"},
			comp({tagName: "i", cls: "icon", text: "domain_add"}),
			this.emptyHeading = h3(),
			this.emptyDescription = p(),
			this.emptyCreateBtn = btn({
				cls: "filled primary",
				icon: "add",
				handler: () => void this.addText(this.input)
			})
		);

		this.list.store.on("datachanged", () => this.refreshEmptyState());

		this.chipRenderer = async (chip, value) => {
			const record = await contactDS.single(value);
			chip.text = record.name!;
		};

		this.createValue = name => this.createOrganization(name);

		this.on("autocomplete", ({input}) => {
			this.list.store.setFilter("autocomplete", {text: input});
			void this.list.store.load();

			this.input = input.trim();
			this.refreshEmptyState();
		});
	}

	/**
	 * Without a match the empty state offers to create the typed name already
	 */
	protected showCreateButton() {
		return this.list.store.count() > 0;
	}

	private refreshEmptyState() {
		this.emptyHeading.text = this.input ? t("Organization not found", "community", "addressbook") : t("No items found");
		this.emptyDescription.text = this.input ? t("Press Enter or click the button to create it.", "community", "addressbook") : "";
		this.emptyDescription.hidden = !this.input;
		this.emptyCreateBtn.text = t("Create") + " \"" + this.input + "\"";
		this.emptyCreateBtn.hidden = !this.input;
	}

	/**
	 * Creates an organization with the given name and returns its id, or undefined when the user may not create it.
	 */
	private async createOrganization(name: string): Promise<EntityID | undefined> {
		try {
			const organization = await contactDS.create({
				name,
				isOrganization: true,
				addressBookId: modules.get("core", "core")?.settings.userAddressBookId
			});
			return organization.id;
		} catch(e) {
			void Window.error(e);
			return undefined;
		}
	}
}

/**
 * Shorthand function to create {@link OrganizationChips}
 */
export const organizationchips = (config: FieldConfig<OrganizationChips>) => createComponent(new OrganizationChips(), config);
