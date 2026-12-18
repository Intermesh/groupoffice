import {root, router} from "@intermesh/goui";
import {authManager, client, customFields, main, modules} from "@intermesh/groupoffice-core";

client.uri = BaseHref + "api/";

// Loads all panels in the main view
try {
	await main.boot();
} catch(e) {
	// Don't keep the loading spinner of the login over the error
	root.unmask();
	throw e;
}

// Add the Main view component holding all the module panels
root.items.add(main);

// fire off the router
void router.start().finally(() => {
	// The loading spinner since the login. Lists that still load show placeholder rows.
	root.unmask();

	// TEMPORARY: "?f=" links of GO::createExternalUrl()
	main.runExternalFunction();
});
