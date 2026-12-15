import {modules} from "@intermesh/groupoffice-core";
import {Settings} from "./Settings";

modules.register({
	package: "community",
	name: "dokuwiki",
	// In the module dialog, which users with manage permission on the module open too
	systemSettingsPanels: [Settings]
});
