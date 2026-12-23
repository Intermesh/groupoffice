import {
	browser,
	btn,
	checkbox,
	CheckboxField,
	comp,
	Component,
	datefield,
	DateField,
	DateTime,
	EntityID,
	Format,
	h4,
	tbar,
	Window
} from "@intermesh/goui";
import {t} from "./Translate.js";
import {JmapDataSource, principalDS} from "@intermesh/groupoffice-core";
import {FileNode, isDirectory, rightsOf} from "./Index.js";
import {folderName} from "./FolderTree.js";

/**
 * A link that gives a file or folder to anyone who has it, see the FileShareLink entity
 */
export interface FileShareLink {
	id: EntityID,
	nodeId: EntityID,
	url: string,
	expiresAt: string,
	deleteWhenExpired: boolean,
	createdBy: string | null
}

export const fileShareLinkDS = new JmapDataSource<FileShareLink>("FileShareLink");

/** How long a new link works, unless the user picks another date */
const DEFAULT_DAYS = 7;

/**
 * Whether the user may make links of a node: who may change it, as a link publishes it
 *
 * @param node
 * @param parent The folder that it's in, when it's known
 */
export function mayMakeLinks(node: FileNode, parent?: FileNode): boolean {
	return node.role !== "trash" && parent?.role !== "trash" && !node.trashedFrom && rightsOf(node, parent).mayModifyContent;
}

/**
 * The value of a date field
 */
function dateValue(daysFromNow: number): string {
	const date = new Date();
	date.setDate(date.getDate() + daysFromNow);
	return [date.getFullYear(), date.getMonth() + 1, date.getDate()].map(n => String(n).padStart(2, "0")).join("-");
}

/**
 * The links of a file or folder that work without logging in: make them, copy them and remove them
 */
export class ShareLinksDialog extends Window {
	private readonly rows: Component;
	private readonly dateField: DateField;
	private readonly deleteField: CheckboxField;

	/**
	 * @param node
	 * @param parent The folder that it's in, when it's known
	 */
	constructor(private readonly node: FileNode, parent?: FileNode) {
		super();
		this.title = t("Share links") + ": " + folderName(node);
		this.width = 560;
		this.height = 560;
		this.modal = true;
		this.resizable = true;

		this.items.add(
			comp({cls: "scroll", flex: 1},
				comp({cls: "pad", text: isDirectory(node)
					? t("Anyone with a link can open this folder and everything in it, without logging in.")
					: t("Anyone with a link can download this file, without logging in.")}),
				this.rows = comp({cls: "pad"}),
				comp({cls: "pad"},
					h4(t("New link")),
					this.dateField = datefield({
						name: "expiresAt",
						label: t("Works until"),
						required: true,
						value: dateValue(DEFAULT_DAYS),
						min: new DateTime()
					}),
					this.deleteField = checkbox({
						name: "deleteWhenExpired",
						label: isDirectory(node) ? t("Permanently delete the folder when the link expires") : t("Permanently delete the file when the link expires"),
						hidden: !!node.role || !rightsOf(node, parent).mayDelete
					})
				)
			),
			tbar({cls: "border-top"},
				"->",
				btn({
					cls: "filled primary",
					icon: "add_link",
					text: t("Create link"),
					handler: () => void this.create()
				})
			)
		);

		this.on("render", () => void this.load());
	}

	private async load() {
		try {
			const {ids} = await fileShareLinkDS.query({filter: {nodeId: this.node.id}});
			const links = ids.length ? (await fileShareLinkDS.get(ids)).list : [];
			this.rows.items.replace(...await Promise.all(links.map(link => this.createRow(link))));
		} catch (e) {
			void Window.error(e);
		}
	}

	private async createRow(link: FileShareLink): Promise<Component> {
		const creator = link.createdBy ? await principalDS.single(link.createdBy).catch(() => undefined) : undefined;
		const expired = new Date(link.expiresAt) < new Date();
		const info = [
			expired ? t("Expired") : t("Works until") + " " + Format.date(link.expiresAt),
			creator?.name,
			link.deleteWhenExpired ? t("Is permanently deleted then") : undefined
		];

		return comp({cls: "hbox gap files-row"},
			comp({flex: 1, cls: "files-link"},
				comp({cls: "files-link-url", text: link.url, title: link.url}),
				comp({cls: "files-row-info", text: info.filter(Boolean).join(" · ")})
			),
			btn({
				icon: "content_copy",
				title: t("Copy to clipboard"),
				disabled: expired,
				handler: () => browser.copyTextToClipboard(link.url)
			}),
			btn({
				icon: "delete",
				title: t("Delete"),
				handler: () => void this.removeLink(link)
			})
		);
	}

	private async create() {
		const [year, month, day] = (this.dateField.value ?? "").split("-").map(Number);
		if (!year || !month || !day || !this.dateField.isValid()) {
			this.dateField.focus();
			return;
		}
		this.mask();
		try {
			await fileShareLinkDS.create({
				nodeId: this.node.id,
				// until the end of that day, for the user
				expiresAt: new Date(year, month - 1, day, 23, 59, 59).toISOString(),
				deleteWhenExpired: !!this.deleteField.value
			});
			this.deleteField.value = false;
			await this.load();
		} catch (e) {
			void Window.error(e);
		} finally {
			this.unmask();
		}
	}

	private async removeLink(link: FileShareLink) {
		if (!await Window.confirm(t("Do you want to delete this link? It stops working for everyone who has it."))) {
			return;
		}
		try {
			await fileShareLinkDS.destroy(link.id);
			await this.load();
		} catch (e) {
			void Window.error(e);
		}
	}
}
