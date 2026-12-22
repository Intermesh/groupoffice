/**
 * The start page portlet of the e-mail module: a tab for each mailbox that the user chose with "Show on start page" in
 * the mailbox menu of Mail, with its newest messages. It's an ExtJS portlet because the start page is ExtJS.
 *
 * The strings name their module: t() runs after the scripts of the other modules are loaded.
 */
go.modules.community.email.PortletPanel = Ext.extend(Ext.TabPanel, {

	activeTab: 0,
	border: false,
	enableTabScroll: true,
	autoHeight: true,

	initComponent: function () {
		this.supr().initComponent.call(this);

		this.on("render", this.loadMailboxes, this);
		this.on("tabchange", function (tabPanel, tab) {
			if (tab && tab.store && !tab.store.loaded) {
				tab.store.load();
			}
		}, this);

		// a mailbox that the user added or removed in Mail
		this.onMailboxChanges = function () {
			if (this.rendered) {
				this.loadMailboxes();
			}
		};
		go.Db.store("Mailbox").on("changes", this.onMailboxChanges, this);
		this.on("destroy", function () {
			go.Db.store("Mailbox").un("changes", this.onMailboxChanges, this);
		}, this);
	},

	loadMailboxes: async function () {
		let mailboxes, accounts;
		try {
			const query = await go.Db.store("Mailbox").query({filter: {showOnStartPage: true}});
			mailboxes = (await go.Db.store("Mailbox").get(query.ids)).entities;
			const accountIds = mailboxes.map(m => m.emailAccountId).filter((id, i, ids) => ids.indexOf(id) === i);
			// EmailAccount isn't an entity of the ExtJS client
			accounts = (await go.Jmap.request({method: "EmailAccount/get", params: {ids: accountIds, properties: ["id", "username"]}})).list;
		} catch (e) {
			console.error(e);
			return;
		}

		const ids = mailboxes.map(m => String(m.id));
		if (this.mailboxIds && this.mailboxIds.join(",") === ids.join(",")) {
			return;
		}
		this.mailboxIds = ids;

		const active = this.getActiveTab();
		const activeId = active ? active.mailboxId : null;
		this.removeAll(true);

		if (!mailboxes.length) {
			this.add({
				xtype: "box",
				title: t("Mail", "email", "community"),
				cls: "go-email-portlet-empty",
				html: "<p>" + Ext.util.Format.htmlEncode(t("Choose \"Show on start page\" in the menu of a mailbox in Mail.", "email", "community")) + "</p>"
			});
		}

		for (const mailbox of mailboxes) {
			const account = accounts.find(a => a.id == mailbox.emailAccountId);
			this.add(this.createGrid(mailbox, account));
		}

		// the tabs are in the order of the mailboxes
		this.setActiveTab(Math.max(0, mailboxes.findIndex(m => String(m.id) === String(activeId))));
		this.doLayout();
	},

	/**
	 * The name of a mailbox: translated for the inbox, sent items, drafts, trash and spam, as in the GOUI client
	 */
	mailboxName: function (mailbox) {
		switch (mailbox.role) {
			case "inbox": return t("Inbox");
			case "sent": return t("Sent items");
			case "drafts": return t("Drafts");
			case "trash": return t("Trash");
			case "junk": return t("Spam");
			default: return mailbox.name;
		}
	},

	createGrid: function (mailbox, account) {
		const store = new go.data.Store({
			autoDestroy: true,
			entityStore: "Email",
			enableCustomFields: false,
			fields: ["id", "subject", "from", "keywords", {name: "receivedAt", type: "date"}],
			sortInfo: {field: "receivedAt", direction: "DESC"}
		});
		store.setFilter("mailbox", {inMailbox: mailbox.id});

		const grid = new go.grid.GridPanel({
			title: Ext.util.Format.htmlEncode(this.mailboxName(mailbox)),
			tabTip: account ? Ext.util.Format.htmlEncode(account.username) : undefined,
			mailboxId: mailbox.id,
			closable: true,
			store: store,
			paging: false,
			// the newest 10, and a button for more
			scrollLoader: false,
			showMoreLoader: true,
			loadMorePageSize: 10,
			enableColumnHide: false,
			enableColumnMove: false,
			autoExpandColumn: "subject",
			sm: new Ext.grid.RowSelectionModel({singleSelect: true}),
			viewConfig: {
				emptyText: "<i>email</i><p>" + t("No items to display") + "</p>",
				getRowClass: function (record) {
					return (record.data.keywords || {})["$seen"] ? "" : "go-email-portlet-unread";
				}
			},
			columns: [{
				header: t("From"),
				dataIndex: "from",
				width: dp(200),
				sortable: false,
				renderer: function (from) {
					const address = (from || [])[0];
					return address ? Ext.util.Format.htmlEncode(address.name || address.email) : "";
				}
			}, {
				id: "subject",
				header: t("Subject"),
				dataIndex: "subject",
				sortable: false,
				renderer: Ext.util.Format.htmlEncode
			}, {
				header: t("Date"),
				dataIndex: "receivedAt",
				width: dp(140),
				sortable: false,
				renderer: function (date) {
					return go.util.Format.userDateTime(date);
				}
			}]
		});

		grid.on("rowclick", function (g, index) {
			go.Router.goto("mail/email/" + g.store.getAt(index).id);
		});

		// a closed tab takes the mailbox off the start page
		grid.on("close", function () {
			go.Db.store("Mailbox").set({update: {[mailbox.id]: {showOnStartPage: false}}}).catch(function (e) {
				Ext.MessageBox.alert(t("Error"), e.message || e);
			});
		});

		return grid;
	}
});

GO.mainLayout.onReady(function () {
	if (go.Modules.isAvailable("legacy", "summary") && go.Modules.isAvailable("community", "email")) {
		const panel = new go.modules.community.email.PortletPanel();

		// not "portlet-email": that's the portlet of the old e-mail module
		GO.summary.portlets["portlet-community-email"] = new GO.summary.Portlet({
			id: "portlet-community-email",
			title: t("Mail", "email", "community"),
			layout: "fit",
			tools: [{
				id: "close",
				handler: function (e, target, portlet) {
					portlet.removePortlet();
				}
			}],
			items: panel,
			autoHeight: true
		});
	}
});
