import {modules} from "@intermesh/groupoffice-core";
import {
	AutocompleteChips,
	btn,
	Button,
	column,
	createComponent,
	datasourcestore,
	DataSourceStore,
	FieldConfig,
	t,
	table,
	Table,
	Window
} from "@intermesh/goui";
import {contactDS} from "./Index";

/**
 * Picks organizations of the address book. A "Create new" entry below the list, or Enter on a name that isn't in the
 * list, creates the organization in the address book of the users, like the old organization combo did.
 */
export class OrganizationChips extends AutocompleteChips<Table<DataSourceStore>> {

	private createBtn?: Button;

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

		this.chipRenderer = async (chip, value) => {
			const record = await contactDS.single(value);
			chip.text = record.name!;
		};

		this.textInputToValue = async (text: string) => this.createOrganization(text);

		this.on("autocomplete", ({input}) => {
			this.list.store.setFilter("autocomplete", {text: input});
			void this.list.store.load();

			const name = input.trim();
			if(this.createBtn) {
				this.createBtn.hidden = !name;
				this.createBtn.text = t("Create new") + ": " + name;
			}
		});
	}

	protected createMenu() {
		const menu = super.createMenu();

		this.createBtn = btn({
			icon: "add",
			hidden: true,
			handler: async () => {
				const id = await this.createOrganization(this.editor.el.innerText);
				if(id) {
					this.value = (this.value || []).concat([id]);
					this.editor.el.innerText = "";
					this.createBtn!.hidden = true;
					this.list.store.clear();
					this.focus();
				}
			}
		});
		menu.items.add(this.createBtn);

		return menu;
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
