import {client, FormWindow} from "@intermesh/groupoffice-core";
import {browser, btn, comp, DateTime, datefield, fieldset, t, tbar, textarea, textfield, win} from "@intermesh/goui";
import {entitypickerfield, PickableEntity} from "./EntityPickerField.js";

/**
 * Create or edit an MCP key
 *
 * After creating a key its token is shown once, with how to connect a script or app with it.
 */
export class KeyDialog extends FormWindow {

	/**
	 * Create the dialog with the entities the user can pick
	 */
	public static async create(): Promise<KeyDialog> {
		const response = await client.jmap("McpKey/entities", {});
		return new KeyDialog(response.list as PickableEntity[]);
	}

	private constructor(entities: PickableEntity[]) {
		super("McpKey");

		this.title = t("AI assistant");
		this.stateId = "mcp-key-dialog";
		this.width = 560;
		this.height = 640;
		this.resizable = true;

		this.generalTab.items.add(
			fieldset({},
				textfield({
					name: "name",
					label: t("Name"),
					hint: t("For example the name of the AI assistant, like Claude or ChatGPT"),
					required: true
				}),
				datefield({
					name: "expiresAt",
					label: t("Expires at"),
					value: (new DateTime()).addDays(90).format("Y-m-d"),
					required: true
				}),
				comp({cls: "pad", html: t("The AI assistant acts as you and may only use the items you select. It can never see more than you can.")}),
				entitypickerfield(entities, {name: "entities"})
			)
		);

		// The token is only returned once by the server, when the key is created
		this.form.on("save", ({data, isNew}) => {
			if (isNew && data.token) {
				KeyDialog.showToken(data.token);
			}
		});
	}

	/**
	 * Show the new key once, with the server address and header to connect with it. Nothing is copied until the user asks.
	 */
	/**
	 * The address of the MCP server, for the connector of an AI assistant
	 */
	public static serverUrl(): string {
		return new URL(client.pageUrl("community/mcp/mcp"), location.href).href;
	}

	private static showToken(token: string): void {
		const url = KeyDialog.serverUrl();
		const header = "Authorization: Bearer " + token;
		const command = "claude mcp add --transport http groupoffice " + url + " --header \"" + header + "\"";

		const copyBtn = (text: string) => btn({
			icon: "content_copy",
			title: t("Copy"),
			handler: () => browser.copyTextToClipboard(text)
		});

		const w = win({
				title: t("MCP key"),
				modal: true,
				closable: false,
				width: 640
			},
			comp({cls: "pad flow"},
				comp({html: t("Copy the key now. It's not possible to view it again.")}),
				textfield({
					label: t("MCP key"),
					value: token,
					readOnly: true,
					buttons: [copyBtn(token)]
				}),
				comp({html: t("Connect your script or app to the server address with this header. Don't paste the key into a chat: anyone with the key can use your data.")}),
				textfield({
					label: t("Server address"),
					value: url,
					readOnly: true,
					buttons: [copyBtn(url)]
				}),
				textfield({
					label: t("Header"),
					value: header,
					readOnly: true,
					buttons: [copyBtn(header)]
				}),
				comp({html: t("For Claude Code on a computer without a browser, run:")}),
				textarea({
					label: t("Command"),
					value: command,
					readOnly: true,
					autoHeight: true,
					buttons: [copyBtn(command)]
				})
			),
			tbar({},
				"->",
				btn({
					text: t("Close"),
					cls: "filled primary",
					handler: () => w.close()
				})
			)
		);

		w.show();
	}
}
