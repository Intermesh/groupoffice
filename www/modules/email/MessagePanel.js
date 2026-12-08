/**
 * Copyright Intermesh
 *
 * This file is part of Group-Office. You should have received a copy of the
 * Group-Office license along with Group-Office. See the file /LICENSE.TXT
 *
 * If you have questions write an e-mail to info@intermesh.nl
 * @version $Id: MessagePanel.js 22346 2018-02-08 15:57:36Z mschering $
 * @copyright Copyright Intermesh
 * @author Merijn Schering <mschering@intermesh.nl>
 * @since Group-Office 1.0
 */


GO.email.MessagePanel = Ext.extend(Ext.Panel, {

	uid : 0,

	mailbox:  "",

	account_id: 0,

	initComponent : function(){

		GO.email.MessagePanel.superclass.initComponent.call(this);

		this.attachmentContextMenu = new GO.email.AttachmentContextMenu();
		this.allAttachmentContextMenu = new GO.email.AllAttachmentContextMenu();
		
		this.addEvents({
			attachmentClicked : true,
			linkClicked : true,
			emailClicked : true,
			load : true,
			reset : true
		});
		this.bodyId = Ext.id();
		this.attachmentsId = Ext.id();

		this.linkMessageId = Ext.id();
		this.downloadAllMenuId = Ext.id();

		let templateStr =
						
		'<div class="message-header">'+
			
			'<table class="message-header-table">'+
			'<tr>'+

			'<td style="width:70px"><b>'+t("From", "email")+'</b></td>'+

			'<td>: {from:htmlEncode} &lt;<a href="{[this.mailtoHref(values.from, values.sender)]}">{sender:htmlEncode}</a>&gt;</td>'+

			'</tr>'+
			'<tr><td><b>'+t("Subject", "email")+'</b></td><td>: {subject}</td></tr>'+
			'<tr><td><b>'+t("Date")+'</b></td><td>: {date}</td></tr>'+
			'<tr><td><b>'+t("To", "email")+'</b></td><td>: '+
			'<tpl for="to">'+
			'{personal:htmlEncode} <tpl if="email.length">&lt;<a href="{[this.mailtoHref(values.personal, values.email)]}">{email:htmlEncode}</a>&gt;; </tpl>'+
			'</tpl>'+
			'</td></tr>'+
			'<tpl if="cc.length">'+
			'<tr><td><b>'+t("CC", "email")+'</b></td><td>: '+
			'<tpl for="cc">'+
			'{personal:htmlEncode} <tpl if="email.length">&lt;<a href="{[this.mailtoHref(values.personal, values.email)]}">{email:htmlEncode}</a>&gt;; </tpl>'+
			'</tpl>'+
			'</td></tr>'+
			'</tpl>'+
			'<tpl if="bcc.length">'+
			'<tr><td><b>'+t("BCC", "email")+'</b></td><td>: '+
			'<tpl for="bcc">'+
			'{personal:htmlEncode} <tpl if="email.length">&lt;<a href="{[this.mailtoHref(values.personal, values.email)]}">{email:htmlEncode}</a>&gt;; </tpl>'+
			'</tpl>'+
			'</td></tr>'+
			'</tpl>'+
			'</table>'+
			'<div class="em-contact-link-container"><span id="'+this.linkMessageId+'" class="em-contact-link"></span></div>'+
			'<tpl if="attachments.length">'+
			'<div style="clear:both;"></div>'+
			'<table>'+
			'<tr><td><h5>'+t("Attachments", "email")+'</h5></td></tr><tr><td id="'+this.attachmentsId+'">'+
			'<tpl for="attachments">'+
				'<tpl if="extension==\'vcf\'">';
				templateStr += '<a class="filetype-link filetype-{extension:htmlEncode}" id="'+this.attachmentsId+'_{[xindex-1]}">{name:htmlEncode} ({human_size})</a> ';
				templateStr += '</tpl>'+
				'<tpl if="extension!=\'vcf\'">'+
				'<a class="filetype-link filetype-{extension:htmlEncode}" id="'+this.attachmentsId+'_{[xindex-1]}">{name:htmlEncode} ({human_size})</a> '+
				'</tpl>'+
			'</tpl>'+

			'<tpl if="attachments.length&gt;0">'+
				'<i class="icon ic-more-vert" id="downloadAllMenu-'+this.downloadAllMenuId +'"></i>'+
			'</tpl>'+
							
			'</td></tr>'+
			'</table>'+
			'</tpl>'+			
			'<div style="clear:both;"></div>'+
			
			'<tpl if="links.length">'+
				'<h5 class="em-links-header">'+t("Links")+'</h5>'+
				'<div class="em-links">'+
				'<tpl for="links">'+
					'<div class="go-icon-list"><p><i class="label entity {[this.linkIconCls(values)]}"></i> ' +
					'<a href="#email"  onclick="const win = new go.links.LinkDetailWindow({entity\:\'{entity}\'});win.load({model_id});">'+
					// '{name}</a> <label>{description}</label>' +
					'{name:htmlEncode}</a> <label>{[this.getLabel(values)]}</label>' +
					'{[this.addDeleteBtn(values)]}</p>' +
					'</div>' +
				'</tpl>'+
			'</div></tpl>'+
			
			
			'<tpl if="blocked_images&gt;0">'+
			'<div class="go-warning-msg em-blocked">'+t("{blocked_images} external images were blocked for your security.", "email")+' <a id="em-unblock-'+this.bodyId+'" class="normal-link">'+t("Click here to unblock them", "email")+'</a></div>'+
			'</tpl>'+
			'<tpl if="xssDetected">'+
			'<div class="go-warning-msg em-blocked"><a id="em-filterxss-'+this.bodyId+'" class="normal-link">'+t("This message may contain malicious content. Click here to view the filtered message anyway.", "email")+'</a></div>'+
			'</tpl>'+

			'<tpl if="labels.length">' +
				'<div class="em-message-labels-container">' +
				'<tpl for="labels">'+
					'<span style="background-color: #{color:htmlEncode}">{name:htmlEncode}</span>' +
				'</tpl>'+
				'</div>' +
				'<div style="clear: both"></div>' +
			'</tpl>' +
			
			'<a href="{[this.mailtoHref(values.from, values.sender)]}" class="avatar" style="{[this.getAvatarStyle(values.contact)]}">{[this.getAvatarHtml(values.contact)]}</a>'+

		'</div>';

		if(go.Modules.isAvailable("legacy", "calendar")){

			templateStr += '<tpl if="!GO.util.empty(values.iCalendar)">'+
				'<tpl if="iCalendar.feedback">'+
				'<div class="message-icalendar">'+

				'<tpl if="!iCalendar.invitation">' +
				'<div class="go-model-icon-GO_Calendar_Model_Event message-icalendar-icon ">'+
				'{[values.iCalendar.feedback]}</div>'+
				'</tpl>'+



				'<tpl if="iCalendar.invitation">'+

					'<tpl if="!GO.util.empty(iCalendar.invitation.is_processed)">'+
						'<a id="em-icalendar-open-'+this.bodyId+'" class="go-model-icon-GO_Calendar_Model_Event normal-link" style="padding-left:20px;background-repeat:no-repeat;background-size: 16px 16px" class="go-model-icon-GO\\Calendar\\Model\\Event message-icalendar-icon">'+t("This message contains an appointment invitation that was already processed.", "email")+'</a>'+
					'</tpl>'+
					'<tpl if="iCalendar.invitation.is_invitation">'+

								'<a id="em-icalendar-accept-invitation-'+this.bodyId+'" class="go-model-icon-GO_Calendar_Model_Event normal-link" style="padding-left:20px;background-repeat:no-repeat;background-size: 16px 16px" class="go-model-icon-GO\\Calendar\\Model\\Event message-icalendar-icon">'+t("Indicate whether you participate in this event", "calendar")+'</a>'+

					'</tpl>'+

					'<tpl if="iCalendar.invitation.is_cancellation">'+
						'<div class="go-model-icon-GO_Calendar_Model_Event message-icalendar-icon ">'+
						'{[values.iCalendar.feedback]}</div>'+
						'<tpl if="iCalendar.invitation.event_id">'+
							'<div class="message-icalendar-actions">'+
								'<a class="normal-link" id="em-icalendar-delete-event-'+this.bodyId+'" >'+t("Delete Event", "email")+'</a>'+
							'</div>'+
						'</tpl>'+
					'</tpl>'+

					'<tpl if="iCalendar.invitation.is_update">'+
						'<div class="go-model-icon-GO_Calendar_Model_Event message-icalendar-icon ">'+
						'{[values.iCalendar.feedback]}</div>'+
						'<tpl if="iCalendar.invitation.event_id">'+
							'<div class="message-icalendar-actions">'+
							'<a id="em-icalendar-open-'+this.bodyId+'" class="normal-link" style="padding-right:20px;" >'+t("Open Event", "email")+'</a>'+
								'<a class="normal-link" id="em-icalendar-update-event-'+this.bodyId+'" >'+t("Update Event", "email")+'</a>'+
								'</div>'+
							'</tpl>'+
					'</tpl>'+

				'</tpl>'+
				'<div style="clear:both"></div>'+
				'</div>'+
				'</tpl>'+
				'</tpl>';
		}

		templateStr += '<tpl if="values.isInSpamFolder==\'1\';">'+
				'<div class="message-move">'+
					t("This message has been identified as spam. Click", "email")+' <a id="em-move-mail-link-'+this.bodyId+'" class="normal-link" style="background-repeat:no-repeat;" onclick="GO.email.moveToInbox(\'{values.uid}\',\'{values.account_id}\');" >'+t("here", "email")+'</a> '+t("if you think this message is NOT spam.", "email")+
				'</div>'+
			'</tpl>'+
			'<tpl if="values.isInSpamFolder==\'0\';">'+
				'<div class="message-move">'+
					t("Click", "email")+' <a id="em-move-mail-link-'+this.bodyId+'" class="normal-link" style="background-repeat:no-repeat;" onclick="GO.email.moveToSpam(\'{values.uid}\',\'{[this.addSlashes(values.mailbox)]}\',\'{values.account_id}\');" >'+t("here", "email")+'</a> '+t("if you think this message is spam.", "email")+
				'</div>'+
			'</tpl>';

		// The message is shown in an iframe with a Content Security Policy, so scripts in it can't run, also when they get
		// past the sanitizer on the server. See renderBody() and frameDocumentStart(). It's not sandboxed, because Safari
		// then runs none of the event listeners of this panel on it.
		templateStr += '<div id="'+this.bodyId+'" class="message-body">' +
			'<iframe class="message-body-frame" title="'+t("Message", "email")+'"></iframe>'+
			'<tpl if="body_truncated">'+
			'<br /><a href="#" onclick="GO.email.showMessageDialog({uid},\'{[this.addSlashes(values.mailbox)]}\',{account_id},true);return false;" class="normal-link">'+t("The actual message is larger than can be shown here. Click here to see the entire message.", "email")+'</a>'+
			'</tpl>'+
			'</div>';

		this.template = new Ext.XTemplate(templateStr,{

			getAvatarHtml: function (v) {

				if(!v || v.photoBlobId) {
					return "";
				}
				return v.isOrganization ? '<i class="icon">business</i>' : go.util.initials(v.name);
			},
			getAvatarStyle: function (v) {
				if(!v) {
					return "cursor:pointer;";
				}
				return v.photoBlobId ? 'background-image: url(' + go.Jmap.thumbUrl(v.photoBlobId, {w: 40, h: 40, zc: 1})  + ')"' : "background-image:none;cursor:pointer;background-color: #" + Ext.util.Format.htmlEncode(v.color);
			},

			defaultFormatFunc : false,

			/**
			 * Build a mailto link for the href attribute. The name and address come from the message headers, so they
			 * are URL encoded and HTML encoded. EmailClient decodes them when the link is clicked.
			 */
			mailtoHref: function(personal, email) {
				personal = (personal || "").replace(/["\\]/g, "");
				const address = personal ? '"' + personal + '" <' + (email || "") + '>' : (email || "");
				return Ext.util.Format.htmlEncode("mailto:" + encodeURIComponent(address));
			},
            linkIconCls: function (link) {
                return go.Entities.getLinkIcon(link.entity, link.filter);

                // go.Db.store("Task").single(link.entityId).then(function* (t)  {
                //     if (t.progress === "Completed" || t.percentComplete === 100) {
                //         yield " green";
                //     }
                // });
			},
            getLabel: function (link) {
                // 2025-1513: make task list and assignee more visible if linked item is a task
                if(link.entity === "Task") {
                    const arDesc = link.description.split(":");
                    if(!arDesc.length) {
                        return Ext.util.Format.htmlEncode(link.description || ""); // We always return something
                    }
                    return "<strong>"+Ext.util.Format.htmlEncode(arDesc[0])+"</strong>:"+Ext.util.Format.htmlEncode(arDesc[1] || ""); // Let's not bother with more than one colon
                }
                return Ext.util.Format.htmlEncode(link.description);
            },
			addDeleteBtn: function(link) {
				return '<a class="simple-link" onclick="GO.email.unlink('+link.link_id+');">'+t('Delete') + '</a>';
			},
			/**
			 * Escape a value for a JavaScript string in an HTML attribute
			 */
			addSlashes : function(str)
			{
				str = GO.util.html_entity_decode(str, 'ENT_QUOTES');
				str = GO.util.add_slashes(str);
				return Ext.util.Format.htmlEncode(str);
			},

		});
		
		this.template.compile();
	},

	data: null,

	/**
	 * The start of an HTML document for an iframe, with the stylesheets and theme classes of this page, so the message
	 * looks the same as the rest of GroupOffice. It starts with a Content Security Policy, so scripts in the message
	 * can't run.
	 *
	 * @param {string} title
	 * @param {string} htmlCls Extra classes for the html element
	 * @param {string} [htmlStyle] Extra style for the html element
	 * @return {string}
	 */
	frameDocumentStart : function(title, htmlCls, htmlStyle) {
		const enc = Ext.util.Format.htmlEncode,
			links = Array.from(document.querySelectorAll('link[rel="stylesheet"]'))
				.filter(link => link.href)
				.map(link => '<link rel="stylesheet" href="' + enc(link.href) + '">')
				.join('');

		htmlStyle = [document.documentElement.getAttribute('style'), htmlStyle].filter(s => s).join(';');

		return '<!DOCTYPE html><html class="' + enc(document.documentElement.className + ' ' + htmlCls) + '"' +
			(htmlStyle ? ' style="' + enc(htmlStyle) + '"' : '') + '>' +
			'<head>' + GO.util.contentSecurityPolicyMeta() + '<meta charset="utf-8"><title>' + enc(title) + '</title>' +
			// Links open in a new window. Without this they would open in the frame.
			'<base target="_blank">' + links + '</head>' +
			'<body class="' + enc(document.body.className) + '">';
	},

	/**
	 * Show the message body in the iframe of the template
	 *
	 * @param {string} html Sanitized message body
	 */
	renderBody : function(html) {
		this.frameEl = this.body.dom.querySelector('iframe.message-body-frame');
		if(!this.frameEl) {
			return;
		}

		// Not once, because Firefox can first fire load for the empty document the frame starts with
		this.frameEl.addEventListener('load', () => this.onFrameLoad());

		// The theme has a rule for tables on small screens. A media query in the frame would check the width of the
		// frame instead of the screen, so the class is set here.
		const htmlCls = 'message-frame' + (window.innerWidth <= 1000 ? ' message-frame-narrow' : '');

		// Elements may be as wide as the screen, like before the message was in a frame. "100vw" in the frame would be
		// the width of the frame, which makes wide newsletters narrower.
		this.frameEl.srcdoc = this.frameDocumentStart(this.data.subject || "", htmlCls, '--message-max-width:' + window.innerWidth + 'px') +
			'<div class="message-frame-content go-html-formatted">' + html + '</div></body></html>';
	},

	onFrameLoad : function() {
		const frameEl = this.frameEl, doc = frameEl && frameEl.contentDocument;
		// Skip the empty document the frame starts with, and a document that was already set up
		if(!doc || !doc.querySelector('.message-frame-content') || doc === this.frameDoc) {
			return;
		}
		this.frameDoc = doc;

		if(this.frameResizeObserver) {
			this.frameResizeObserver.disconnect();
		}

		// The frame gets the height of the message, so the panel scrolls the header and message together
		const updateHeight = () => {
			const html = doc.documentElement;
			// The difference is the height of a horizontal scroll bar, when the message is too wide
			frameEl.style.height = (html.scrollHeight + Math.max(0, doc.defaultView.innerHeight - html.clientHeight)) + "px";
		};
		updateHeight();
		this.frameResizeObserver = new ResizeObserver(updateHeight);
		this.frameResizeObserver.observe(doc.body);

		if(go.ActivityWatcher) {
			go.ActivityWatcher.registerDocument(doc);
		}

		doc.addEventListener('click', ev => this.onFrameClick(ev));
		doc.addEventListener('contextmenu', ev => {
			if(ev.target.tagName === "IMG" && this.data.inlineAttachments.length) {
				this.onImageContextMenu(this.wrapFrameEvent(ev), ev.target);
			}
		});

		// Events in the frame don't reach this page. These close open menus and run keyboard shortcuts.
		doc.addEventListener('mousedown', ev => {
			const xy = this.frameToPageXY(ev);
			frameEl.dispatchEvent(new MouseEvent('mousedown', {bubbles: true, cancelable: true, clientX: xy[0], clientY: xy[1], button: ev.button}));
		});
		doc.addEventListener('keydown', ev => this.forwardKeyEvent(ev));

		// Don't open a dropped file in the frame
		['dragover', 'drop'].forEach(name => doc.addEventListener(name, ev => {
			if(ev.dataTransfer && ev.dataTransfer.types.indexOf('Files') > -1) {
				ev.preventDefault();
			}
		}));
	},

	/**
	 * Position of a mouse event in the frame on this page
	 *
	 * @param {MouseEvent} ev
	 * @return {number[]}
	 */
	frameToPageXY : function(ev) {
		const rect = this.frameEl.getBoundingClientRect();
		return [ev.clientX + rect.left, ev.clientY + rect.top];
	},

	/**
	 * Wrap an event of the frame like an Ext.EventObject, with the position on this page, for menus
	 *
	 * @param {Event} ev
	 */
	wrapFrameEvent : function(ev) {
		const xy = this.frameToPageXY(ev);
		return {
			browserEvent: ev,
			target: ev.target,
			getXY: () => xy,
			getTarget: () => ev.target,
			preventDefault: () => ev.preventDefault(),
			stopEvent: () => { ev.preventDefault(); ev.stopPropagation(); }
		};
	},

	onFrameClick : function(ev) {
		const a = ev.target.closest ? ev.target.closest('a[href], area[href]') : null;
		if(!a) {
			return;
		}

		const href = a.getAttribute('href');

		if(href.substr(0, 7).toLowerCase() === 'mailto:') {
			GO.email.showAddressContextMenu(this.wrapFrameEvent(ev), href);
			return;
		}

		// Jump to an anchor in the message instead of opening it in a new window
		if(href.charAt(0) === '#') {
			ev.preventDefault();
			const name = decodeURIComponent(href.substr(1)),
				doc = this.frameEl.contentDocument,
				target = doc.getElementById(name) || doc.getElementsByName(name)[0];
			if(target) {
				target.scrollIntoView();
			}
			return;
		}

		// Open other links in a new window without access to this page. The message could set target="_top" to open a
		// link in place of GroupOffice, which a sandbox used to prevent.
		a.target = '_blank';
		a.rel = 'noopener noreferrer';
	},

	/**
	 * Send a key event of the frame to this page, so global shortcuts like CTRL + P work when the message has focus
	 *
	 * @param {KeyboardEvent} ev
	 */
	forwardKeyEvent : function(ev) {
		const copy = new KeyboardEvent(ev.type, {
			bubbles: true, cancelable: true, key: ev.key, code: ev.code, location: ev.location,
			ctrlKey: ev.ctrlKey, shiftKey: ev.shiftKey, altKey: ev.altKey, metaKey: ev.metaKey, repeat: ev.repeat
		});
		// ExtJS reads keyCode, which can't be given to the constructor
		Object.defineProperty(copy, 'keyCode', {get: () => ev.keyCode});
		Object.defineProperty(copy, 'which', {get: () => ev.which});
		Object.defineProperty(copy, 'charCode', {get: () => ev.charCode});

		if(!this.frameEl.dispatchEvent(copy)) {
			ev.preventDefault();
		}
	},

	/**
	 * Print the message. The message body is printed in an iframe with a Content Security Policy too, so scripts in it
	 * can't run.
	 */
	print : function() {
		if(!this.data) {
			return;
		}

		const title = (this.data.date + " - " + this.data.sender + " - " + this.data.subject)
			// Replace characters not valid for file names, for saving to PDF
			.replace(':', '.').replace(/[/\\?%*|"<>]+/g, '-');

		// The header is made by the template, so it's safe to copy
		const header = this.body.dom.cloneNode(true),
			frame = header.querySelector('iframe.message-body-frame'),
			marker = 'go-message-body';
		if(frame) {
			frame.replaceWith(document.createComment(marker));
		}

		const body = '<div class="message-frame-content go-html-formatted">' + (this.data.htmlbody || "") + '</div>',
			// A function, because "$" in the message would have a special meaning in a replacement string
			content = header.innerHTML.replace('<!--' + marker + '-->', () => body);

		if(this.printFrame) {
			this.printFrame.remove();
		}
		const printFrame = this.printFrame = document.createElement('iframe');
		printFrame.className = 'message-print-frame';
		let printed = false;
		printFrame.addEventListener('load', () => {
			const win = printFrame.contentWindow, doc = printFrame.contentDocument;
			// Skip the empty document the frame can start with
			if(printed || !doc || !doc.getElementById('paper')) {
				return;
			}
			printed = true;
			Promise.all(Array.from(doc.images).filter(img => !img.complete).map(img => new Promise(resolve => {
				img.addEventListener('load', resolve);
				img.addEventListener('error', resolve);
			}))).then(() => {
				const oldTitle = document.title;
				document.title = title;
				win.addEventListener('afterprint', () => {
					document.title = oldTitle;
				}, {once: true});
				win.focus();
				win.print();
			});
		});

		printFrame.srcdoc = this.frameDocumentStart(title, 'message-frame-print') +
			'<div id="paper" class="' + Ext.util.Format.htmlEncode(this.body.dom.className) + '">' + content + '</div></body></html>';
		document.body.appendChild(printFrame);
	},

	popup : function(){

		if(this.loading){
			this.on('load', function(){this.popup()}, this, {single:true});
		} else{
			this.messageDialog = new GO.email.MessageDialog({
				 closeAction:"close"
			});
			this.messageDialog.messagePanel.on('attachmentClicked', GO.email.openAttachment, this);

			this.messageDialog.showData(this.data);
			this.messageDialog.messagePanel.uid=this.uid;
			this.messageDialog.messagePanel.account_id=this.account_id;
			this.messageDialog.messagePanel.mailbox=this.mailbox;
			this.messageDialog.messagePanel.params=this.params;
		}

	},

	loadMessage : function(uid, mailbox, account_id, password, no_max_body_size)
	{
		if(uid) {
			this.uid=uid;
			this.account_id=account_id;
			this.mailbox=mailbox;

			this.params = {
				uid: uid,
				mailbox: mailbox,
				account_id: account_id
			};
			if(password) {
				this.params.password=password;
			}
		}

		if(!this.params) {
			return;
		}

		this.params['no_max_body_size'] = GO.util.empty(no_max_body_size) ? false : true;


		this.loading=true;
		this.el.mask(t("Loading..."));
		GO.request({
			url: "email/message/view",
			params: this.params,
			scope: this,
			success: function(options, response, data)
			{
				this.setData(data);
				this.loading=false;
				this.fireEvent('load', options, true, response, data, password);
			},
			fail: function(response, options, result) {
				Ext.Msg.alert(t("Error"), result ? result.feedback : t('An error occurred. More details can be found in the console.'));
				this.loading=false;
				this.el.unmask();
			}
		});
	},
	
	reload : function() {
		this.loadMessage();
	},

	setData : function (data){

		if(data.htmlbody) {
			data.htmlbody = Autolinker.link(
				data.htmlbody,
				{stripPrefix: false, stripTrailingSlash: false, className: "normal-link", newWindow: true, phone: false}
			)
		}

		this.data=data;

		if(data.iCalendar && this.icalendarFeedback){
			data.iCalendar.feedback = this.icalendarFeedback;
			delete this.icalendarFeedback;
		}

		data.mailbox=this.mailbox;

		if(data.askPassword)
		{
			if(!this.passwordDialog)
			{
				this.passwordDialog = new GO.dialog.PasswordDialog({
					title: t("Please enter the password of your SMIME certificate.", "smime"),
					fn:function(button, password, passwordDialog){
						if(button=='cancel')
						{
							this.reset();
							this.el.unmask();
						}else
						{
							this.loadMessage(passwordDialog.data.uid, passwordDialog.data.mailbox, passwordDialog.data.account_id, password);
						}
					},
					scope:this
				});
			}
			this.passwordDialog.data={
				uid:this.uid,
				mailbox:this.mailbox,
				account_id:this.account_id
			};
			this.passwordDialog.show();
		}else
		{
			this.setMessage(data);
			this.el.unmask();
		}

		if(data.feedback)
		{
			GO.errorDialog.show(data.feedback);
		}
	},

	reset : function(){
		this.data=false;
		this.uid=0;

		if(this.contactImageEl)
		{
			this.contactImageEl.removeAllListeners();
		}

		if(this.messageBodyEl)
		{
			this.messageBodyEl.removeAllListeners();
		}
		if(this.attachmentsEl)
		{
			this.attachmentsEl.removeAllListeners();
		}

		if(this.unblockEl)
		{
			this.unblockEl.removeAllListeners();
		}

		if(this.frameResizeObserver) {
			this.frameResizeObserver.disconnect();
			this.frameResizeObserver = null;
		}
		this.frameEl = this.frameDoc = null;

		this.body.update('');

		this.fireEvent('reset', this);
	},

	setMessage : function(data)
	{
		this.data = data;

		//remove old listeners
		if(this.messageBodyEl)
		{
			this.messageBodyEl.removeAllListeners();
		}
		if(this.attachmentsEl)
		{
			this.attachmentsEl.removeAllListeners();
		}

		if(this.unblockEl)
		{
			this.unblockEl.removeAllListeners();
		}

		if(this.contactImageEl)
		{
			this.contactImageEl.removeAllListeners();
		}

		this.template.overwrite(this.body, data);
		this.renderBody(data.htmlbody || "");

		this.unblockEl = Ext.get('em-unblock-'+this.bodyId);
		if(this.unblockEl)
		{
			this.unblockEl.on('click', function(){
				this.params.unblock='true';
				this.loadMessage();
			}, this);
		}

		this.filterXssEl = Ext.get('em-filterxss-'+this.bodyId);
		if(this.filterXssEl)
		{
			this.filterXssEl.on('click', function(){
				this.params.filterXSS='true';
				this.params.unblock='true';
				this.loadMessage();
			}, this);
		}

		var acceptInvitationEl = Ext.get('em-icalendar-accept-invitation-'+this.bodyId);
		if(acceptInvitationEl)
		{
			acceptInvitationEl.on('click', function()
			{
				this.processInvitation();
			}, this);
		}

		var icalDeleteEventEl = Ext.get('em-icalendar-delete-event-'+this.bodyId);
		if(icalDeleteEventEl)
		{
			icalDeleteEventEl.on('click', function()
			{
				this.processInvitation();
			}, this);
		}
		var icalUpdateEventEl = Ext.get('em-icalendar-update-event-'+this.bodyId);
		if(icalUpdateEventEl)
		{
			icalUpdateEventEl.on('click', function()
			{
				//this.processResponse();
				this.processInvitation();
			}, this);
		}

		var icalUpdateOpenEl = Ext.get('em-icalendar-open-'+this.bodyId);
		if(icalUpdateOpenEl)
		{
			icalUpdateOpenEl.on('click', function()
			{
				if(this.data.iCalendar.invitation.is_organizer){
					GO.calendar.showEventDialog({event_id:this.data.iCalendar.invitation.event_id})
				}else
				{
					GO.email.showAttendanceWindow(this.data.iCalendar.invitation.event_id);
				}
			}, this);
		}

		if(data.attachments.length)
		{
			this.attachmentsEl = Ext.get(this.attachmentsId);
			this.attachmentsEl.on('click', this.openAttachment, this);
			if(this.attachmentContextMenu) {
				this.attachmentContextMenu.messagePanel = this;
				this.attachmentsEl.on('contextmenu', this.onAttachmentContextMenu, this);
			}
		}

		// Add 'Delete all attachmennts' option to allAttachment Context menu
		if(data.attachments.length && this.allAttachmentContextMenu) {
			this.allAttachmentsMenuEl = Ext.get('downloadAllMenu-'+this.downloadAllMenuId);
			const single = data.attachments.length === 1;
			this.allAttachmentContextMenu.downloadButton.setVisible(!single);
			if(go.Modules.isAvailable("legacy", "files")) {
				this.allAttachmentContextMenu.saveButton.setVisible(!single);
				this.allAttachmentContextMenu.saveToItemButton.setVisible(!single);
			}

			this.allAttachmentsMenuEl.on('click', this.onAllAttachmentContextMenu, this);
			this.allAttachmentContextMenu.messagePanel = this;
			this.allAttachmentsMenuEl.on('contextmenu', this.onAllAttachmentContextMenu, this);
		}

		// The context menu of inline images is opened in onFrameLoad()
		if(data.inlineAttachments.length) {
			this.attachmentContextMenu.messagePanel = this;
		}

		this.body.scrollTo('top',0);

		if(GO.savemailas && this.data.sender_contact_id){
			this.linkMessageCB = new Ext.form.Checkbox({
				name:'link',
				boxLabel:t("Link e-mail conversation to contact %s", "savemailas").replace('%s', this.data.contact_name),
				hideLabel:true,
				renderTo:this.linkMessageId,
				checked:this.data.contact_linked_message_id>0,
				listeners:{
					scope:this,
					check:function(cb, checked){
						if(checked){
							GO.request({
								url:'savemailas/linkedEmail/linkContact',
								params:{
									account_id:this.account_id,
									mailbox:this.mailbox,
									uid:this.uid,
									contact_id:this.data.sender_contact_id
								},
								maskEl:Ext.getBody(),
								success: function(options, response, result) {
									if (result.success) {
										this.data.contact_linked_message_id = result.linked_email_id;
									}
									this.getEl().unmask();
									this.reload();
								},
								scope:this
							});
						}else{
							var me = this;

							Ext.getBody().mask(t("Saving..."));
							go.Db.store("Link").set({
								destroy: [this.data.contact_link_id]
							}).finally(function() {
								Ext.getBody().unmask();
								me.reload();
							});
							
						}
							
					}
				}
			});
		}

		if(GO.savemailas && this.data.sender_company_id){
			this.linkCompanyMessageCB = new Ext.form.Checkbox({
				name:'link',
				boxLabel:t("Link e-mail conversation to company %s", "savemailas").replace('%s', this.data.company_name),
				hideLabel:true,
				renderTo:this.linkMessageId,
				checked:this.data.company_linked_message_id>0,
				listeners:{
					scope:this,
					check:function(cb, checked){
						if(checked){
							GO.request({
								url:'savemailas/linkedEmail/linkCompany',
								params:{
									account_id:this.account_id,
									mailbox:this.mailbox,
									uid:this.uid,
									company_id:this.data.sender_company_id
								},
								maskEl:Ext.getBody(),
								success: function(options, response, result) {									
									this.getEl().unmask();
									this.reload();
								},
								scope: this
							});
						}else{
							var me = this;
							Ext.getBody().mask(t("Saving..."));
							go.Db.store("Link").set({
								destroy: [this.data.company_link_id]
							}).finally(function() {
								Ext.getBody().unmask();
								me.reload();
							});
						}
					}
				}
			});
		}

	},
	onImageContextMenu : function (e, target) {

		if(target.tagName != "IMG") {
			return;
		}
		var token = this.getParameterByName("token",target.src), path = null;
		for(var i = 0; i < this.data.inlineAttachments.length;i++) {

			if(this.data.inlineAttachments[i].token == token) {
				var attachment = this.data.inlineAttachments[i];
			}
		}

		e.preventDefault();
		this.attachmentContextMenu.showAt(e.getXY(),attachment, target);


	},
	getParameterByName : function(name, url) {
		if (!url) url = window.location.href;
		name = name.replace(/[\[\]]/g, '\\$&');
		var regex = new RegExp('[?&]' + name + '(=([^&#]*)|&|#|$)'),
			results = regex.exec(url);
		if (!results) return false;
		if (!results[2]) return false;
		return decodeURIComponent(results[2].replace(/\+/g, ' '));
	},
	onAttachmentContextMenu : function (e, target){
		if(target.id.substr(0,this.attachmentsId.length)==this.attachmentsId)
		{
			var attachment_no = target.id.substr(this.attachmentsId.length+1);

			e.preventDefault();
			var attachment = this.data.attachments[attachment_no];
			this.attachmentContextMenu.showAt(e.getXY(), attachment);
		}

	},
	
	onAllAttachmentContextMenu : function (e, target){
		e.preventDefault();
		this.allAttachmentContextMenu.showAt(e.getXY());
	},

	openAttachment :  function(e, target)
	{

		if(e.browserEvent.detail > 1) {
			//prevent double clicking
			return;
		}
		if(target.id.substr(0,this.attachmentsId.length)==this.attachmentsId)
		{
			var attachment_no = target.id.substr(this.attachmentsId.length+1);

			var attachment = this.data.attachments[attachment_no];
			this.fireEvent('attachmentClicked', attachment, this);
		}
	},



	cal_id:0,
	status_id:0,
	created:false,
	updated:false,
	deleted:false,
	declined:false,
	processInvitation : function()
	{
//		this.status_id = status_id || 0;

		GO.request({
			url: 'calendar/event/acceptInvitation',
			params: {
//				status: this.status_id,
				account_id: this.account_id,
				mailbox: this.mailbox,
				uid: this.uid
			},
			scope: this,
			success: function(options, response, data)
			{
				this.icalendarFeedback = data.feedback;

				if(data.attendance_event_id){
					GO.email.showAttendanceWindow(data.attendance_event_id);
				}

				this.loadMessage();
			}
		});
	}
});


GO.email.readVCard = function(url) {
	if(go.Modules.isAvailable("legacy", "addressbook"))
		Ext.Ajax.request({
			url: url,
			callback: function(options, success, response)
			{
				var responseData = Ext.decode(response.responseText);
				if(!success || !responseData.success)
				{
					Ext.MessageBox.alert(t("Error"), responseData['feedback']);
				} else {
					if (!GO.util.empty(responseData.contacts[0])) {
						GO.addressbook.showContactDialog(0,{contactData : responseData.contacts[0]});
					}
				}
			},
			scope: this
		});
}
