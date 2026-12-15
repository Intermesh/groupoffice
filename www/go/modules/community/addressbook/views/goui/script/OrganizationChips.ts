import {modules} from "@intermesh/groupoffice-core";
import {
	AutocompleteChips,
	btn,
	Button,
	column,
	comp,
	createComponent,
	datasourcestore,
	DataSourceStore,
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

	private createBtn?: Button;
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
				handler: () => void this.createFromInput()
			})
		);

		this.list.store.on("datachanged", () => this.refreshCreate());

		this.chipRenderer = async (chip, value) => {
			const record = await contactDS.single(value);
			chip.text = record.name!;
		};

		this.textInputToValue = async (text: string) => this.createOrganization(text);

		this.on("autocomplete", ({input}) => {
			this.list.store.setFilter("autocomplete", {text: input});
			void this.list.store.load();

			this.input = input.trim();
			this.refreshCreate();
		});
	}

	protected createMenu() {
		const menu = super.createMenu();

		this.createBtn = btn({
			icon: "add",
			hidden: true,
			handler: () => void this.createFromInput()
		});
		menu.items.add(this.createBtn);

		return menu;
	}

	/**
	 * Without a match the empty state offers to create the typed name, otherwise the "Create new" entry below the list,
	 * for a name that is part of an existing organization.
	 */
	private refreshCreate() {
		const hasMatches = this.list.store.count() > 0;

		if(this.createBtn) {
			this.createBtn.hidden = !this.input || !hasMatches;
			this.createBtn.text = t("Create new") + ": " + this.input;
		}

		this.emptyHeading.text = this.input ? t("Organization not found", "community", "addressbook") : t("No items found");
		this.emptyDescription.text = this.input ? t("Press Enter or click the button to create it.", "community", "addressbook") : "";
		this.emptyDescription.hidden = !this.input;
		this.emptyCreateBtn.text = t("Create") + " \"" + this.input + "\"";
		this.emptyCreateBtn.hidden = !this.input;
	}

	private async createFromInput() {
		const id = await this.createOrganization(this.input);
		if(id) {
			this.value = (this.value || []).concat([id]);
			this.editor.el.innerText = "";
			this.input = "";
			this.list.store.clear();
			this.menu?.hide();
			this.focus();
		}
	}

	/**
	 * Creates an organization with the given name and returns its id, or false when the name is empty or the user may
	 * not create it.
	 */
	private async createOrganization(text: string): Promise<string | false> {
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
	}
}

/**
 * Shorthand function to create {@link OrganizationChips}
 */
export const organizationchips = (config: FieldConfig<OrganizationChips>) => createComponent(new OrganizationChips(), config);
