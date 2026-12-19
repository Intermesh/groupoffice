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

	// a link from the mailto handler of GroupOffice would come back from the program of the computer
	if(client === "desktop" && cfg && ((cfg.blobs && cfg.blobs.length) || cfg.mailtoHandler) && (email || legacy)) {
		client = email ? "email" : "legacy";
	}
	// only the old module loads the message of a "loadUrl": a module now writes the message itself, with "blobs"
	if(client === "email" && (!email || (cfg && cfg.loadUrl))) {
		client = "legacy";
	}
	if(client === "legacy" && !legacy) {
		client = email && !(cfg && cfg.loadUrl) ? "email" : "desktop";
	}
	return client;
};

/**
 * Send email using internal or dssktop email client
 * @param cfg
 * - to, cc, bcc: addresses
 * - name: of a single "to"
 * - subject
 * - body: text
 * - values: {to, cc, bcc, subject, body}, with the body in HTML
 * - blobs: files to attach, like an export: [{id, name, type, size}]
 * - entity, entityId: the item that the message is written from, which it's linked to
 * - links: more items to link it to: [{entity, entityId}]
 * - loadUrl, loadParams: only the old e-mail module loads the message from a module
 * - mailtoHandler: a mailto link that the browser handed to GroupOffice, which never goes to the program of the
 *   computer, as that hands it back
 */
go.showComposer = function(cfg) {

	var client = go.mailClient(cfg);

	if(client === "desktop" && cfg.mailtoHandler) {
		return;
	}

	if(client === "email") {
		go.composeMail(cfg);
		return;
	}

	if(client === "legacy") {
		// the old composer writes HTML, and "body" is text that can come from anyone, like a mailto link
		cfg.values = cfg.values || {
			name: cfg.name || '',
			to:cfg.to || '',
			cc: cfg.cc || '',
			bcc: cfg.bcc || '',
			body: Ext.util.Format.htmlEncode(cfg.body || '').replace(/\r?\n/g, '<br>'),
			subject: cfg.subject|| ''
		}
		var composer = GO.email.showComposer(cfg);
		// its show() clears the links of the window, which is reused, before it returns
		(cfg.links || []).forEach(function(link) {
			composer.createLinkButton.addLink(link.entity, link.entityId);
		});
		return;
	}

	// when the email module is not installed of we want to use the desktop composer.
	// dissect the cfg passed to email composer
	if(cfg.loadUrl) {
		go.loadComposerMessage(cfg, 'plain', function(data) {
			go.util.mailto({
				to: data.to,
				cc: data.cc,
				bcc: data.bcc,
				body: data.plainbody,
				subject: data.subject
			});
		});
	} else if(cfg.to || cfg.cc || cfg.bcc || cfg.subject || cfg.body || cfg.values) {
		// without recipients, mailto:?subject=... lets the user fill them in
		go.util.mailto({
			to: cfg.to || (cfg.values && cfg.values.to) || '',
			cc: cfg.cc || (cfg.values && cfg.values.cc) || '',
			bcc: cfg.bcc || (cfg.values && cfg.values.bcc) || '',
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
