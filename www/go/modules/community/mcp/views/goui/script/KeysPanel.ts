import {
	browser,
	btn,
	Button,
	column,
	comp,
	datasourcestore,
	DateTime,
	Format,
	hr,
	menu,
	menucolumn,
	t,
	table,
	tbar,
	textfield
} from "@intermesh/goui";
import {AppSettingsPanel, client, jmapds, User} from "@intermesh/groupoffice-core";
import {KeyDialog} from "./KeyDialog.js";

/**
 * The connected AI assistants of the user in the account settings
 *
 * Assistants that connect with OAuth, like claude.ai and ChatGPT, are listed with the MCP keys, because their approval is
 * stored as a key. Keys created here are for scripts and apps that can't log in.
 *
 * An admin that opens the settings of another user sees and can delete that user's keys, but can't create one for them.
 */
export class KeysPanel extends AppSettingsPanel {

	private readonly store;
	private readonly createButton: Button;

	constructor() {
		super();

		this.title = t("AI assistants");
		this.icon = "robot_2";

		const store = this.store = datasourcestore({
			dataSource: jmapds("McpKey"),
			sort: [{property: "createdAt", isAscending: false}]
		});

		const edit = async (id: string) => {
			const d = await KeyDialog.create();
			await d.load(id);
			d.show();
		};

		this.items.add(comp({cls: "fit"},
			tbar({},
				"->",
				this.createButton = btn({
					icon: "add",
					text: t("Create MCP key"),
					title: t("For scripts and apps that can't log in"),
					handler: async () => {
						(await KeyDialog.create()).show();
					}
				})
			),
			comp({cls: "pad flow"},
				textfield({
					label: t("Server address"),
					value: KeyDialog.serverUrl(),
					readOnly: true,
					buttons: [btn({
						icon: "content_copy",
						title: t("Copy"),
						handler: () => browser.copyTextToClipboard(KeyDialog.serverUrl())
					})]
				}),
				comp({html: t("Add this address as a custom connector in claude.ai, ChatGPT, Claude Desktop or Claude Code. You log in to GroupOffice and choose the items the assistant may use. Your connected assistants are listed below, where you can change their items or disconnect them.")}),
				comp({html: t("Scripts and apps that can't log in use an MCP key instead.")})
			),
			table({
				cls: "bg-lowest",
				store,
				columns: [
					column({id: "name", header: t("Name")}),
					column({
						id: "entities", header: t("Items"), width: 80,
						renderer: (v: any[]) => String(v ? v.length : 0)
					}),
					column({
						id: "expiresAt", header: t("Expires at"), width: 140,
						renderer: (v: string) => {
							const expired = DateTime.createFromFormat(v.substring(0, 19), "Y-m-dTH:i:s")! < new DateTime();
							return Format.date(v) + (expired ? " (" + t("expired") + ")" : "");
						}
					}),
					column({
						id: "lastUsedAt", header: t("Last used"), width: 140,
						renderer: (v: string | null) => v ? Format.date(v) : t("Never")
					}),
					menucolumn({
						menu: menu({},
							btn({
								icon: "edit", text: t("Edit"), handler: async (me) => {
									const key = store.get(me.parent!.dataSet.rowIndex)!;
									await edit(key.id);
								}
							}),
							hr(),
							btn({
								icon: "delete", text: t("Delete"), handler: async (me) => {
									const key = store.get(me.parent!.dataSet.rowIndex)!;
									await jmapds("McpKey").confirmDestroy([key.id]);
								}
							})
						)
					})
				],
				listeners: {
					rowdblclick: ({target, storeIndex}) => {
						void edit(target.store.get(storeIndex)!.id!);
					}
				}
			})
		));
	}

	async load(user: User): Promise<any> {
		this.createButton.hidden = user.id != client.user.id;
		this.store.setFilter("user", {user: user.id});
		return this.store.load();
	}
}
