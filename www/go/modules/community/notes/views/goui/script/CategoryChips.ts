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
	table
} from "@intermesh/goui";
import {noteCategoryDS} from "./Index";

/**
 * Field to select the categories of a note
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

		this.on("autocomplete", ({input}) => {
			this.list.store.setFilter("noteBook", {
				operator: "OR",
				conditions: [{mine: true}, {inNoteBooks: this.noteBookId ? [this.noteBookId] : []}]
			});
			this.list.store.setFilter("search", input ? {text: input} : undefined);
			void this.list.store.load();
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
