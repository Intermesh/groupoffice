import {
	AutocompleteChips,
	CheckboxField,
	checkboxselectcolumn,
	column,
	createComponent,
	DataSourceStore,
	datasourcestore,
	EntityID,
	FieldConfig,
	Table,
	table,
	Window
} from "@intermesh/goui";
import {jmapds, modules} from "@intermesh/groupoffice-core";
import {t} from "./Index.js";
import {CategoryWindow} from "./CategoryWindow.js";

/**
 * Field to select the categories of an event
 *
 * For users that may change categories, a name that doesn't exist yet opens the window to create it. The category is
 * added to the event when it's saved.
 */
export class CategoryChips extends AutocompleteChips<Table<DataSourceStore>> {

	/**
	 * Categories of this calendar can be selected too
	 */
	public calendarId?: EntityID;

	constructor() {
		super(
			table({
				headers: false,
				store: datasourcestore({
					dataSource: jmapds("CalendarCategory"),
					sort: [{property: "name"}]
				}),
				rowSelectionConfig: {
					multiSelect: true
				},
				columns: [
					checkboxselectcolumn().on("render", ({result, record}) => {
						if (record.color) {
							(result as CheckboxField).color = "#" + record.color;
						}
					}),
					column({id: "name"})
				]
			})
		);

		this.label = t("Categories", "core", "core");
		this.name = "categoryIds";

		this.chipRenderer = async (chip, id) => {
			try {
				const category = await jmapds("CalendarCategory").single(id);
				chip.text = category.name;
				if (category.color) {
					chip.el.style.color = "#" + category.color;
				}
			} catch (e) {
				chip.text = "???";
			}
		};

		if (modules.get("community", "calendar")!.userRights.mayChangeCategories) {
			this.findValue = name => this.findCategory(name);
			this.createValue = name => this.createCategory(name);
		}

		this.on("autocomplete", ({input}) => {
			this.list.store.setFilter("calendar", this.selectableFilter());
			this.list.store.setFilter("name", input ? {name: input} : undefined);
			void this.list.store.load();
		});
	}

	/**
	 * The personal and global categories and those of the calendar of the event
	 */
	private selectableFilter() {
		return {
			operator: "OR" as const,
			conditions: [{mine: true}, {inCalendars: this.calendarId ? [this.calendarId] : []}]
		};
	}

	/**
	 * The ID of the category with this name, or undefined when it doesn't exist
	 */
	private async findCategory(name: string): Promise<EntityID | undefined> {
		try {
			const ds = jmapds("CalendarCategory");
			const {ids} = await ds.query({
				filter: {operator: "AND", conditions: [this.selectableFilter(), {name}]}
			});
			const {list} = await ds.get(ids);
			return list.find(c => c.name.toLowerCase() === name.toLowerCase())?.id;
		} catch (e) {
			void Window.error(e);
			throw e;
		}
	}

	/**
	 * Create a category in the window. Resolves with its ID, or undefined when the window is closed without saving.
	 */
	private createCategory(name: string): Promise<EntityID | undefined> {
		return new Promise(resolve => {
			let id: EntityID | undefined;

			const dlg = new CategoryWindow();
			dlg.form.on("save", ({data}) => {
				// a category of another calendar can't be selected for this event
				if (!data.calendarId || data.calendarId == this.calendarId) {
					id = data.id;
				}
			});
			// close fires before the save listener above
			dlg.on("close", () => setTimeout(() => resolve(id)));
			dlg.show();
			dlg.form.create({name});
		});
	}
}

export const categorychips = (config?: Omit<FieldConfig<CategoryChips>, "list">) => createComponent(new CategoryChips(), config);
