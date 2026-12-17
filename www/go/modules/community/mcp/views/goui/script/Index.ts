import {client, modules, oauthConsent} from "@intermesh/groupoffice-core";
import {comp, t, translate, Window} from "@intermesh/goui";
import {KeysPanel} from "./KeysPanel.js";
import {entitypickerfield, KeyEntity, PickableEntity} from "./EntityPickerField.js";

modules.register({
	package: "community",
	name: "mcp",
	entities: ["McpKey"],
	userSettingsPanels: [KeysPanel],
	init() {
		client.on("authenticated", ({session}) => {
			if (!session.capabilities["go:community:mcp"]) {
				return; // The user may not connect AI assistants
			}

			translate.setDefaultModule("community", "mcp");

			// An AI assistant that connects with OAuth, like claude.ai: the user picks the items on the consent screen
			oauthConsent.registerPanel("mcp", async () => {
				const response = await client.jmap("McpKey/entities", {});
				const picker = entitypickerfield(response.list as PickableEntity[], {name: "entities"});
				return {
					component: comp({cls: "pad"},
						comp({html: t("Select the items the AI assistant may read, and which it may change:")}),
						picker
					),
					getData: () => ({entities: picker.value as KeyEntity[]}),
					validate: () => {
						if ((picker.value as KeyEntity[]).length === 0) {
							void Window.alert(t("Select at least one item."));
							return false;
						}
						return true;
					}
				};
			});
		});
	}
});
