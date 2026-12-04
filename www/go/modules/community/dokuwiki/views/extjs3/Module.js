go.Modules.register("community", 'dokuwiki', {

	// The GOUI script registers this module first, so only mainPanel and title of this registration are used
	mainPanel: "go.modules.community.dokuwiki.MainPanel",

	// Read when the panel is added, after the module settings are loaded
	get title() {
		const module = go.Modules.get('community', 'dokuwiki');
		const title = module && module.settings ? module.settings.title : null;

		return go.util.empty(title) ? t("title", 'dokuwiki', 'community') : title;
	}
});
