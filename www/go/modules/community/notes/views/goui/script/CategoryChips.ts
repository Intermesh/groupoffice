import {
	AutocompleteChips,
	CheckboxField,
	checkboxselectcolumn,
	column,
	comp,
	Component,
	createComponent,
	DataSourceStore,
	datasourcestore,
	EntityID,
	FieldConfig,
	t,
	Table,
	table,
	Window
} from "@intermesh/goui";
import {noteCategoryDS} from "./Index";
import {CategoryDialog} from "./CategoryDialog";

/**
 * Field to select the categories of a note
 *
 * A name that doesn't exist yet opens the dialog to create it. The category is added to the note when it's saved.
 */
export class CategoryChips extends AutocompleteChips<Table<DataSourceStore>> {

	/**
	 * Categories of this note book can be selected too
	 */
	public noteBookId?: EntityID;

	constructor() {
		super(
			table({
				headers: false,
				store: datasourcestore({
					dataSource: noteCategoryDS,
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

		this.label = t("Categories");
		this.name = "categoryIds";

		this.chipRenderer = async (chip, id) => {
			try {
				const category = await noteCategoryDS.single(id);
				chip.text = category.name;
				if (category.color) {
					chip.el.style.color = "#" + category.color;
				}
			} catch (e) {
				// A personal category of another user. The chip must stay, because it holds the value.
				chip.hidden = true;
			}
		};

		this.findValue = name => this.findCategory(name);
		this.createValue = name => this.createCategory(name);

		this.on("autocomplete", ({input}) => {
			this.list.store.setFilter("noteBook", this.selectableFilter());
			this.list.store.setFilter("search", input ? {text: input} : undefined);
			void this.list.store.load();
		});
	}

	/**
	 * The personal and global categories and those of the note book of the note
	 */
	private selectableFilter() {
		return {
			operator: "OR" as const,
			conditions: [{mine: true}, {inNoteBooks: this.noteBookId ? [this.noteBookId] : []}]
		};
	}

	/**
	 * The ID of the category with this name, or undefined when it doesn't exist
	 */
	private async findCategory(name: string): Promise<EntityID | undefined> {
		try {
			const {ids} = await noteCategoryDS.query({
				filter: {operator: "AND", conditions: [this.selectableFilter(), {text: name}]}
			});
			const {list} = await noteCategoryDS.get(ids);
			return list.find(c => c.name.toLowerCase() === name.toLowerCase())?.id;
		} catch (e) {
			void Window.error(e);
			throw e;
		}
	}

	/**
	 * Create a category in the dialog. Resolves with its ID, or undefined when the dialog is closed without saving.
	 */
	private createCategory(name: string): Promise<EntityID | undefined> {
		return new Promise(resolve => {
			let id: EntityID | undefined;

			const dlg = new CategoryDialog();
			dlg.form.on("save", ({data}) => {
				// a category of another note book can't be on this note
				if (!data.noteBookId || data.noteBookId == this.noteBookId) {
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

/**
 * Labels of the categories that the user can read
 */
export async function categoryLabels(ids: EntityID[] | undefined): Promise<Component | undefined> {
	if (!ids?.length) {
		return undefined;
	}

	const {list} = await noteCategoryDS.get(ids);
	if (!list.length) {
		return undefined;
	}

	return comp({cls: "note-categories"},
		...list.sort((a, b) => a.name.localeCompare(b.name)).map(category => {
			const label = comp({tagName: "span"}, comp({tagName: "span", text: category.name}));
			if (category.color) {
				label.el.style.color = "#" + category.color;
			}
			return label;
		})
	);
}
