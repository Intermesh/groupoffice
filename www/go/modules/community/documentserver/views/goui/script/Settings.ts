import {btn, checkbox, containerfield, DisplayField, displayfield, fieldset, Fieldset, numberfield, select, t, textfield} from "@intermesh/goui";
import {client} from "@intermesh/groupoffice-core";

interface Backend {
	product?: string | null,
	version?: string | null,
	edition?: string | null,
	connections?: number | null,
	automationApi?: boolean,
	error?: string
}

export class Settings extends Fieldset {
	private readonly backendField: DisplayField;

	constructor() {
		super();
		this.legend = t("Settings", "community", "documentserver");

		this.backendField = displayfield({
			label: t("Detected document server", "community", "documentserver")
		});

		this.items.add(fieldset({
				legend: t("Document server", "community", "documentserver")
			},
			this.backendField,
			btn({
				text: t("Detect again", "community", "documentserver"),
				handler: () => void this.loadBackend(true)
			})
		));
		void this.loadBackend(false);

		this.items.add(containerfield({name: "settings"},
			fieldset({
					legend: t("Connection Settings", "community", "documentserver")
				},
				textfield({
					label: t("Server URL", "community", "documentserver"),
					required: true,
					name: "documentServerUrl"
				}),
				numberfield({
					required: true,
					decimals: 0,
					label: t("Server Timeout", "community", "documentserver"),
					name: "documentServerTimeout"
				}),
				textfield({
					type: "password",
					name: "documentServerSecret",
					required: false,
					label: t("Server Secret", "community", "documentserver"),
					hint: t("At least 32 characters, the same as the secret of the document server", "community", "documentserver")
				}),
				textfield({
					label: t("Authorization header", "community", "documentserver"),
					value: "Authorization",
					required: true,
					name: "authorizationHeader"
				}),
			),
			fieldset({
				legend: t("Customization", "community", "documentserver")
			},

				checkbox({
					type: "switch",
					name: "customizationChat",
					label: t("Chat", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationCommentAuthorOnly",
					label: t("Comment Author Only'", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationComments",
					label: t("Comments", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationCompactHeader",
					label: t("Compact Header", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationCompactToolbar",
					label: t("Compact Toolbar", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationCompatibleFeatures",
					label: t("Compatible Features", "community", "documentserver")
				}),
				textfield({
					name: "customizationFeedback",
					label: t("Feedback URL", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationAutoSave",
					label: t("AutoSave", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationForceSave",
					label: t("Force Save", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationHelp",
					label: t("Help", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationHideRightMenu",
					label: t("Hide Right Menu", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationMacros",
					label: t("Macros", "community", "documentserver")
				}),
				textfield({
					name: "customizationMacrosMode",
					label: t("Macros Mode", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationMentionShare",
					label: t("Mention Share", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationPlugins",
					label: t("Plugins", "community", "documentserver")
				}),
				select({
					name: "customizationReviewDisplay",
					label: t("Review Display", "community", "documentserver"),
					options: [
						{value: 'markup', name: 'Markup'},
						{value: 'simple', name: 'Simple'},
						{value: 'final',name:  'Final'},
						{value: 'original',name: 'Original'}
					],
					value: "markup"
				}),
				checkbox({
					type: "switch",
					name: "customizationShowReviewChanges",
					label: t("Show Review Changes", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationSpellcheck",
					label: t("Spellcheck", "community", "documentserver")
				}),
				checkbox({
					type: "switch",
					name: "customizationToolbarNoTabs",
					label: t("Toolbar No Tabs", "community", "documentserver")
				}),
				select({
					name: "customizationUnit",
					label: t("Unit", "community", "documentserver"),
					options: [
						{value: "cm", name: "cm"},
						{value: "pt", name: "pt"},
						{value: "inch", name: "inch"}
					],
					value: "cm"
				}),
				numberfield({
					name: "customizationZoom",
					label: t("Zoom", "community", "documentserver"),
					decimals: 0,
					min: -2,
					value: 100,
					required: true,
					hint: t("Percentage, -1 to fit the page or -2 to fit the width", "community", "documentserver")
				}),
			)
		));
	}


	/**
	 * Show the document server that the backend detects, like Euro-Office or ONLYOFFICE
	 */
	private async loadBackend(refresh: boolean) {
		this.backendField.value = t("Detecting...", "community", "documentserver");
		try {
			const b: Backend = await client.jmap("community/documentserver/DocumentServer/backend", {refresh});
			this.backendField.value = b.error ? b.error : [
				(b.product ?? t("Unknown", "community", "documentserver")) + " " + (b.version ?? ""),
				b.edition ?? "",
				t("Simultaneous connections", "community", "documentserver") + ": " + (b.connections === null || b.connections === undefined ? t("Unlimited", "community", "documentserver") : b.connections)
			].filter(v => v.trim() !== "").join(" · ");
		} catch (e: any) {
			this.backendField.value = e.message ?? String(e);
		}
	}
}