/* global go, Ext, GO, mcrypt */

go.modules.community.tasks.TaskDetail = Ext.extend(go.detail.Panel, {

	entityStore: "Task",
	stateId: 'ta-tasks-detail',
	relations: ["tasklist", "responsible", 'categories', 'project'],
	cls: "go-detail-view tasks-task",

	support: false,

	initComponent: function () {

		if (this.support) {
			this.relations = [...this.relations, "customer"];
		}


		this.tbar = this.initToolbar();

		this.progressMenu = new Ext.menu.Menu({
			cls: "x-menu-no-icons",
			items: [
				{
					text: t("Needs action"),
					handler: () => {
						this.changeProgress("needs-action");
					}
				}, {
					text: t("In progress"),
					handler: () => {
						this.changeProgress("in-progress");
					}
				}, {
					text: t("Completed"),
					handler: () => {
						this.changeProgress("completed");
					}
				}, {
					text: t("Failed"),
					handler: () => {
						this.changeProgress("failed");
					}
				}, {
					text: t("Cancelled"),
					handler: () => {
						this.changeProgress("cancelled");
					}
				}
			]
		});

		const title = this.support ? "#{id}: {title}" : "{title}";

		Ext.apply(this, {
			items: [{
				tpl: new Ext.XTemplate('<h3 class="title s8" style="{[values.color ? \'color:#\'+values.color : \'\']}">' + title + '</h3>\
					<h4 class="status {[this.progressColor(values.progress)]}-fill">{[go.modules.community.tasks.progress[values.progress]]}</h4>\
				<p class="s6 pad">\
					<label>' + t("Start at") + '</label><span>{[go.util.Format.date(values.start) || "-"]}</span><br><br>\
					<label>' + t("Tasklist") + '</label><span><tpl for="tasklist">{name}</tpl></span><br><br>\
					<tpl if="values.project"><label>' + t("Project") + '</label><span><tpl for="project"><a class="normal-link" href="#project3/{id}">{number}: {name}</a></tpl></span><br><br></tpl>\
					<tpl if="values.recurrenceRule"><label>' + t('Recurrence') + '</label><span>{[this.rruleToText(values.recurrenceRule)]}</span><br><br></tpl>\
				</p>\
				<p class="s6">\
					<label>' + t("Due at") + '</label><span>{[go.util.Format.date(values.due) || "-"]}</span><br><br>\
					<tpl if="values.responsible"><label>' + t("Responsible") + '</label><a onclick="go.lookupPrincipal(\'{[values.responsible.id]}\')">{[go.util.avatar(values.responsible.name, values.responsible.avatarId)]} {[Ext.util.Format.htmlEncode(values.responsible.name)]}</a><br><br></tpl>\
					<tpl if="values.customer"><label>' + t("Customer") + '</label><a onclick="go.lookupPrincipal(\'{[values.customer.id]}\')">{[go.util.avatar(values.customer.name, values.customer.avatarId)]} {[Ext.util.Format.htmlEncode(values.customer.name)]}</a><br><br></tpl>\
				</p>\
				<tpl if="values.percentComplete">\
				<div class="s12 pad">\
					<label>' + t("Percent complete") + '</label>\
					<div class="go-progressbar" style="clear:both"><div style="width:{[Math.ceil(values.percentComplete)]}%"></div></div>\
				</div>\
				</tpl>\
				<tpl if="!GO.util.empty(description)"><p class="s12 pad">\
					<label>' + t('Description') + '</label>\
					<span>{[go.util.textToHtml(values.description)]}</span>\
				</p></tpl>\
				<tpl if="!GO.util.empty(location)"><p class="s12 pad">\
					<label>' + t('Location') + '</label>\
					<span>{[go.util.textToHtml(values.location)]}</span>\
				</p></tpl>\
				<tpl if="categories.length">\
					<p class="s12 pad">\
					<label>' + t('Categories') + '</label>\
					<span>\
						<tpl for="categories"><span class="tasks-category">{name}</span></tpl>\
					</span>\
					</p>\
				</tpl>', {
					rruleToText: function (rrule) {
						const fieldDummy = new go.form.RecurrenceField();
						return fieldDummy.parseRule(rrule);
					},
					progressColor: function (p) {
						return {
							'needs-action': 'yellow',
							'in-progress': 'blue',
							'completed': 'green',
							'failed': 'red',
							'cancelled': 'bluegrey'
						}[p] || 'cyan';
					}
				}),
				listeners: {
					afterrender: (item) => {
						item.getEl().on("click", (e) => {
							if (e.target.tagName != 'H4') {
								return;
							}


							this.progressMenu.showAt(e.xy);

						});
					}
				}
			}]


		});


		if (!this.support) {
			this.buttons = [{
				iconCls: 'ic-forward',
				text: t("Continue task", "tasks", "community"),
				handler: () => {
					const continueTaskDialog = new go.modules.community.tasks.ContinueTaskDialog();
					continueTaskDialog.load(this.currentId).show();
				}
			}];
		}


		go.modules.community.tasks.TaskDetail.superclass.initComponent.call(this);
		this.addCustomFields();
		this.addComments(this.support);
		if (this.support && this.comments) {
			this.comments.commentList.stripQuotes = true;
		}

		if (this.support) {

			if (go.Modules.isAvailable("community", "comments")) {
				const wrapper = new go.GOUIWrapper({
					cls: ""
				});

				this.add(wrapper);
				this.privateComments = new GO.comments.CommentsPanel(this.entityStore.entity.name);
				this.privateComments.title = t("Private notes");
				this.privateComments.section = "private";

				wrapper.comp = this.privateComments;

				// Replies that are written, for example by an AI assistant, but not sent to the customer yet
				const draftsWrapper = new go.GOUIWrapper({
					cls: ""
				});
				this.insert(this.items.indexOf(wrapper), draftsWrapper);
				this.draftComments = new GO.comments.CommentsPanel(this.entityStore.entity.name);
				this.draftComments.title = t("Drafts");
				this.draftComments.section = "draft";
				this.draftComments.hideWhenEmpty = true;
				this.draftComments.hidden = true;

				draftsWrapper.comp = this.draftComments;
			}

			this.addContracts();
		}
		this.addLinks();
		this.addFiles();
		this.addHistory();

		// Testing GOUI in ext
		// const container = new Ext.BoxComponent({
		// 	listeners: {
		// 		scope: this,
		// 		render: () => {
		//
		//
		// 			const c = goui.chips({
		// 				name: "test",
		// 				label: "Test",
		// 				value: []
		// 			});
		//
		// 			c.render(container.el.dom);
		// 		}
		//
		// 	}
		// });
		//
		// this.add(container);
		//


		this.on("destroy", () => {
			this.progressMenu.destroy();
		})
	},

	addContracts: function () {
		if (go.Modules.isInstalled("business", "contracts")) {
			this.contractGrid = new go.modules.business.contracts.ContractGrid({
				title: t("Contracts", "contracts", "business"),
				autoHeight: true,
				maxHeight: dp(400),
				listeners: {
					scope: this,
					rowdblclick: function (grid, rowIndex, e) {
						var record = grid.getStore().getAt(rowIndex);
						if (record.get('permissionLevel') < go.permissionLevels.write) {
							return;
						}

						go.Entities.get("Contract").goto(record.id);

						// var dlg = new go.modules.business.contracts.ContractDialog();
						// dlg.load(record.id).show();
					}
				}
			});

			this.add(this.contractGrid);

			this.insert(0, this.noContractWarning = new Ext.Panel({
				hidden: true,
				cls: "go-message-panel",
				html: "<i class='icon danger'>warning</i> " + t("This customer doesn't have an active contract", "support", "business")
			}));

			this.on("load", async () => {

				if (!this.data.createdBy) {
					this.noContractWarning.show();
					return;
				}
				this.noContractWarning.hide();
				this.contractGrid.store.setFilter("def", {createdBy: this.data.createdBy, active: true});

				const records = await this.contractGrid.store.load();
				if (!records.length) {
					this.noContractWarning.show();
				}
			});
		}
	},

	changeProgress: function (progress) {
		this.getEl().mask(t("Saving..."));
		go.Db.store(this.support ? "SupportTicket" : "Task").save({
			progress: progress
		}, this.data.id).finally(() => {
				this.getEl().unmask();
			}
		)
	},


	onLoad: function () {
		this.getTopToolbar().getComponent("edit").setDisabled(this.data.permissionLevel < go.permissionLevels.write);
		// this.deleteItem.setDisabled(this.data.permissionLevel < go.permissionLevels.writeAndDelete);
		this.deleteItem.setVisible(this.data.permissionLevel >= go.permissionLevels.writeAndDelete);

		// Also offer it when someone else is responsible, so a ticket or task can be taken over
		this.assignMeBtn.setVisible(this.data.responsibleUserId != go.User.id);
		this.assignMeBtn.setText(this.data.responsibleUserId ? t("Take over") : t("Assign me"));

		if (this.privateComments) {
			this.privateComments.load(this.data.id);
		}

		if (this.draftComments) {
			this.draftComments.load(this.data.id);
		}



		go.modules.community.tasks.TaskDetail.superclass.onLoad.call(this);
	},

	initToolbar: function () {

		let items = this.tbar || [];

		items = items.concat([
			// new go.detail.ScrollToToButton(),

			this.assignMeBtn = new Ext.Button({
				text: t("Assign me"),
				scope: this,
				handler: function () {
					this.getEl().mask(t("Saving..."));
					go.Db.store(this.support ? "SupportTicket" : "Task").save({
						responsibleUserId: go.User.id,
						// progress: "in-progress"
					}, this.data.id).finally(() => {
						this.getEl().unmask();
					})
				}
			}),
			'->',
			this.editTaskBtn = new Ext.Button({
				itemId: "edit",
				iconCls: 'ic-edit',
				tooltip: t("Edit"),
				handler: function (btn, e) {
					const taskEdit = new go.modules.community.tasks.TaskDialog({
						entityStore: this.support ? "SupportTicket" : "Task",
						role: this.support ? "support" : "list"
					});
					taskEdit.load(this.data.id).show();
				},
				scope: this
			}),

			new go.detail.addButton({
				detailView: this
			}),


			this.moreMenu = {
				iconCls: 'ic-more-vert',
				menu: [
					{
						xtype: "linkbrowsermenuitem"
					},
					'-',
					{
						iconCls: "ic-print",
						text: t("Print"),
						handler: function () {
							this.el.print({title: "#" + this.data.id + ": " + this.data.title});
						},
						scope: this
					}, "-",
					this.deleteItem = new Ext.menu.Item({
						itemId: "delete",
						iconCls: 'ic-delete',
						text: t("Delete"),
						handler: function () {
							Ext.MessageBox.confirm(t("Confirm delete"), t("Are you sure you want to delete this item?"), function (btn) {
								if (btn !== "yes") {
									return;
								}
								this.entityStore.set({destroy: [this.currentId]});
							}, this);
						},
						scope: this
					})
				]
			}


		]);

		if (go.Modules.isAvailable("legacy", "files")) {
			this.moreMenu.menu.splice(1, 0, {
				xtype: "filebrowsermenuitem"
			});
		}

		var tbarCfg = {
			disabled: true,
			items: items
		};

		return new Ext.Toolbar(tbarCfg);
	}
});
