/**
 * The program that writes an e-mail that a module starts: "legacy" for the old e-mail module, "email" for the new one
 * or "desktop" for the mail program of the computer, as the user chose in the setting mailSettings.mailClient of the
 * e-mail module. When the chosen module isn't available to the user, another one writes it.
 *
 * @param {Object} [cfg] The configuration of go.showComposer(): the new module can't write one with loadUrl or blobs
 *   yet, so the old one does, or else the desktop program
 * @return {string}
 */
go.mailClient = function(cfg) {
	var legacy = !!(GO.email && GO.email.showComposer),
		email = typeof go.composeMail === "function",
		client = go.User.mailSettings
			? go.User.mailSettings.mailClient
			: (go.User.emailSettings && go.User.emailSettings.use_desktop_composer ? "desktop" : "legacy");

	if(client === "email" && (!email || (cfg && (cfg.loadUrl || cfg.blobs)))) {
		client = "legacy";
	}
	if(client === "legacy" && !legacy) {
		client = email && !(cfg && (cfg.loadUrl || cfg.blobs)) ? "email" : "desktop";
	}
	return client;
};

/**
 * Send email using internal or dssktop email client
 * @param cfg
 * - loadUrl
 * - loadParams
 * - to
 * - name
 * - body
 * - subject
 */
go.showComposer = function(cfg) {

	var client = go.mailClient(cfg);

	if(client === "email") {
		go.composeMail(cfg);
		return;
	}

	if(client === "legacy") {
		cfg.values = cfg.values || {
			name: cfg.name || '',
			to:cfg.to || '',
			body: cfg.body || '',
			subject: cfg.subject|| ''
		}
		GO.email.showComposer(cfg);
		return;
	}

	// when the email module is not installed of we want to use the desktop composer.
	// dissect the cfg passed to email composer
	if(cfg.loadUrl) {
		Ext.apply(cfg.loadParams, {
			content_type: 'plain',
			template_id: 0
		});
		GO.request({
			url: cfg.loadUrl,
			params: cfg.loadParams,
			failure:function(response, options) {
				GO.errorDialog.show(response.result.feedback)
			},
			success: function(response, options, result) {
				//console.log(response, options, result);
				go.util.mailto({
					to: result.data.to,
					body: result.data.plainbody,
					subject: result.data.subject
				});
			}
		})
	} else if(cfg.to || (cfg.values && cfg.values.to)) {
		go.util.mailto({
			to: cfg.to || cfg.values.to,
			name:cfg.name,
			body: cfg.body || '',
			subject: cfg.subject || (cfg.values && cfg.values.subject) || ''
		});
	} else {
		alert('incorrect showComposer config');
	}
}