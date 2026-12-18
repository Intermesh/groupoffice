import {btn, comp, t, win} from "@intermesh/goui";
import {CreateModifyPanel, modules} from "@intermesh/groupoffice-core";
import {LogEntryGrid} from "./LogEntryGrid.js";

/**
 * A button in the toolbar of CreateModifyPanel that opens the history of the item in a window
 */
CreateModifyPanel.addButton(panel => {
	if (!modules.isAvailable("community", "history")) {
		return undefined;
	}

	return btn({
		icon: "history",
		title: t("History", "community", "history"),
		handler: () => {
			if (!panel.entity) {
				return;
			}

			const grid = new LogEntryGrid(true);
			grid.store.setFilter("entity", {
				entity: panel.entityName,
				entityId: panel.entity.id
			});

			win({
					title: t("History", "community", "history"),
					width: 800,
					height: 600,
					resizable: true,
					maximizable: true
				},
				comp({cls: "scroll", flex: 1}, grid)
			).show();

			void grid.store.load();
		}
	});
});
