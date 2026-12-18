import {checkbox, CheckboxField, Config, createComponent, E, Field, t} from "@intermesh/goui";

/**
 * An entity type that can be picked for an MCP key, as returned by McpKey/entities
 */
export interface PickableEntity {
	id: string,
	/**
	 * A single item of a tool provider, like an e-mail account
	 */
	entityId?: string,
	name: string,
	package: string,
	module: string,
	/**
	 * Translated title of the module, for the heading
	 */
	moduleTitle?: string
}

/**
 * A picked entity type of an MCP key
 */
export interface KeyEntity {
	entityTypeId: string,
	entityId?: string | null,
	mayWrite: boolean
}

/**
 * Identifies a row: an entity type, or a single item of it
 */
const rowKey = (entityTypeId: string, entityId?: string | null) => String(entityTypeId) + ":" + (entityId ?? "");

/**
 * Checkboxes for the entities an AI assistant may read, and may change, grouped by module
 *
 * The value is the "entities" property of an McpKey: [{entityTypeId, entityId, mayWrite}]. Write access includes
 * reading. "Select all" selects reading and "Change all" writing, so write access is always picked on purpose. Single
 * items, like e-mail accounts, are never selected by them: a shared mailbox must be picked on purpose.
 */
export class EntityPickerField extends Field {
	private boxes = new Map<string, {entityTypeId: string, entityId?: string, read: CheckboxField, write: CheckboxField}>();
	private readAll?: CheckboxField;
	private writeAll?: CheckboxField;

	constructor(private readonly options: PickableEntity[]) {
		super("div");
		this.baseCls = "goui-form-field mcp-entity-picker";
	}

	protected createControl(): HTMLElement {
		// Styled in style/style.scss
		const el = E("div").cls("mcp-entity-list");

		if (this.options.length) {
			// Same columns as the rows of the entities
			const header = E("div").cls("mcp-entity-row mcp-entity-header");
			this.readAll = checkbox({
				label: t("Select all"),
				value: false,
				listeners: {
					change: ({newValue}) => {
						this.entityTypeBoxes().forEach(b => {
							b.read.value = newValue;
							if (!newValue) {
								b.write.value = false;
							}
						});
						this.fireChange();
					}
				}
			});
			this.writeAll = checkbox({
				label: t("Change all"),
				value: false,
				listeners: {
					change: ({newValue}) => {
						this.entityTypeBoxes().forEach(b => {
							b.write.value = newValue;
							if (newValue) {
								b.read.value = true;
							}
						});
						this.fireChange();
					}
				}
			});
			this.readAll.render(header);
			this.writeAll.render(header);
			el.appendChild(header);
		}

		const modules = new Map<string, PickableEntity[]>();
		for (const o of this.options) {
			const key = o.package + "/" + o.module;
			if (!modules.has(key)) {
				modules.set(key, []);
			}
			modules.get(key)!.push(o);
		}

		for (const [, entities] of modules) {
			const first = entities[0];
			const heading = E("h4", first.moduleTitle ?? t("name", first.package, first.module));
			el.appendChild(heading);

			for (const entity of entities) {
				const row = E("div").cls("mcp-entity-row");
				const read = checkbox({
					label: entity.name,
					value: false,
					listeners: {
						change: ({newValue}) => {
							// No write access without read access
							if (!newValue) {
								write.value = false;
							}
							this.fireChange();
						}
					}
				});
				const write = checkbox({
					label: t("Change"),
					value: false,
					listeners: {
						change: ({newValue}) => {
							if (newValue) {
								read.value = true;
							}
							this.fireChange();
						}
					}
				});
				this.boxes.set(rowKey(entity.id, entity.entityId), {entityTypeId: entity.id, entityId: entity.entityId, read, write});
				read.render(row);
				write.render(row);
				el.appendChild(row);
			}
		}

		if (!this.options.length) {
			el.appendChild(E("p", t("There are no items you can give an AI assistant access to.")));
		}

		this.internalSetValue(this._value as KeyEntity[] | undefined);
		return el;
	}

	protected internalSetValue(v?: KeyEntity[]) {
		const picked = new Map((v ?? []).map(e => [rowKey(e.entityTypeId, e.entityId), !!e.mayWrite]));
		this.boxes.forEach((b, id) => {
			b.read.value = picked.has(id);
			b.write.value = picked.get(id) ?? false;
		});
		this.updateSelectAll();
	}

	protected fireChange(fireSetValue = true) {
		this.updateSelectAll();
		super.fireChange(fireSetValue);
	}

	/**
	 * The rows of whole entity types, without single items like e-mail accounts
	 */
	private entityTypeBoxes() {
		return [...this.boxes.values()].filter(b => !b.entityId);
	}

	/**
	 * Check "Select all" and "Change all" when all rows are. Setting a value doesn't fire "change".
	 */
	private updateSelectAll(): void {
		const all = this.entityTypeBoxes();
		if (this.readAll && this.writeAll) {
			this.readAll.value = all.length > 0 && all.every(b => b.read.value);
			this.writeAll.value = all.length > 0 && all.every(b => b.write.value);
		}
	}

	protected internalGetValue(): KeyEntity[] {
		if (!this.boxes.size) {
			return structuredClone((this._value ?? []) as KeyEntity[]);
		}

		// Keep what the dialog doesn't show, like entities of a module the user no longer has access to
		const previous = ((this._value ?? []) as KeyEntity[]).filter(e => !this.boxes.has(rowKey(e.entityTypeId, e.entityId)));
		const picked: KeyEntity[] = [];
		this.boxes.forEach(b => {
			if (b.read.value) {
				picked.push({entityTypeId: b.entityTypeId, entityId: b.entityId ?? null, mayWrite: !!b.write.value});
			}
		});
		return previous.concat(picked);
	}

	public isEmpty(): boolean {
		return this.internalGetValue().length === 0;
	}
}

/**
 * Create an {@link EntityPickerField}
 *
 * @param options The entities that can be picked
 * @param config
 */
export const entitypickerfield = (options: PickableEntity[], config?: Config<EntityPickerField>) => createComponent(new EntityPickerField(options), config);
