/**
 * The program that writes an e-mail that a module starts: "legacy" for the old e-mail module, "email" for the new one
 * or "desktop" for the mail program of the computer, as the user chose in the setting mailSettings.mailClient of the
 * e-mail module. When the chosen module isn't available to the user, another one writes it.
 *
 * @param {Object} [cfg] The configuration of go.showComposer(): the desktop program can't attach the files of "blobs",
 *   so then a module writes it
 * @return {string}
 */
go.mailClient = function(cfg) {
	var legacy = !!(GO.email && GO.email.showComposer),
		email = typeof go.composeMail === "function",
		client = go.User.mailSettings
			? go.User.mailSettings.mailClient
			: (go.User.emailSettings && go.User.emailSettings.use_desktop_composer ? "desktop" : "legacy");

	if(client === "desktop" && cfg && cfg.blobs && cfg.blobs.length && (email || legacy)) {
		client = email ? "email" : "legacy";
	}
	if(client === "email" && !email) {
		client = "legacy";
	}
	if(client === "legacy" && !legacy) {
		client = email ? "email" : "desktop";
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
		if(cfg.loadUrl) {
			// the module makes the message as it did for the old composer, which the new one takes over
			go.loadComposerMessage(cfg, 'html', function(data) {
				var c = Ext.apply({}, cfg);
				delete c.loadUrl;
				delete c.loadParams;
				c.loaded = data;
				go.composeMail(c);
			});
		} else {
			go.composeMail(cfg);
		}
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
		go.loadComposerMessage(cfg, 'plain', function(data) {
			go.util.mailto({
				to: data.to,
				body: data.plainbody,
				subject: data.subject
			});
		});
	} else if(cfg.to || cfg.subject || cfg.body || cfg.values) {
		// without recipients, mailto:?subject=... lets the user fill them in
		go.util.mailto({
			to: cfg.to || (cfg.values && cfg.values.to) || '',
			name:cfg.name,
			body: cfg.body || '',
			subject: cfg.subject || (cfg.values && cfg.values.subject) || ''
		});
	} else {
		alert('incorrect showComposer config');
	}
}

/**
 * Load the message that a module makes for the composer from the "loadUrl" of a go.showComposer() config, as the old
 * composer did, but without its default template
 *
 * @param {Object} cfg With loadUrl and loadParams
 * @param {string} contentType "html" or "plain"
 * @param {function(Object)} fn Called with the message: to, cc, bcc and subject, htmlbody or plainbody, attachments
 */
go.loadComposerMessage = function(cfg, contentType, fn) {
	var params = Ext.apply({}, cfg.loadParams, {
		content_type: contentType,
		template_id: 0
	});
	if(cfg.account_id) {
		params.account_id = cfg.account_id;
	}
	if(cfg.values && cfg.values.body !== undefined) {
		params.body = cfg.values.body;
	}
	if(cfg.values && cfg.values.subject !== undefined) {
		params.subject = cfg.values.subject;
	}
	GO.request({
		url: cfg.loadUrl,
		params: params,
		// without "fail", GO.request() shows the error of the server
		success: function(response, options, result) {
			fn(result.data);
		}
	});
};
