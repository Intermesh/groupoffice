/* global Ext, go, GO */

go.modules.community.addressbook.ContactDetail = Ext.extend(go.detail.Panel, {
	entityStore: "Contact",
	stateId: 'addressbook-contact-detail',
	relations: ["addressbook"],
	initComponent: function () {
		
		this.tbar = this.initToolbar();

		const me = this;

		Ext.apply(this, {
			items: [{
				xtype: "panel",
				onLoad: function (detailView) {
					detailView.data.jobTitle = detailView.data.jobTitle || "";

					detailView.applyTemplateToItems(this.items);
					detailView.applyTemplateToItems(this.items.itemAt(0).items);

					var icon = detailView.data.isOrganization ? '<i class="icon">business</i>' : null;

					detailView.avatar.update(go.util.avatar(detailView.data.name, detailView.data.photoBlobId, icon))
				},
				items:[
				{
					xtype: 'container',
					layout: "hbox",
					cls: "go-addressbook-name-panel",
					items: [
						
						this.avatar = new Ext.BoxComponent({
							height: dp(48),
							xtype: "box",
							cls: "go-detail-view-avatar",
							style: "cursor: pointer",
							listeners: {
								render: function() {
									this.getEl().on("click", function() {
										if(me.data.photoBlobId) {
											window.open(go.Jmap.downloadUrl(me.data.photoBlobId, true));
										}
									});
								}
							}
						}),
					
						this.namePanel = new Ext.BoxComponent({
							style: "height:100%;",
							flex: 1,
							tpl: '<div class="go-addressbook-url-panel"><tpl for="urls">&nbsp;&nbsp;<a target="_blank" href="{[Ext.util.Format.htmlEncode(go.modules.community.addressbook.Utils.transformUrl(values.url, values.type))]}" class="go-addressbook-url {type}"></a></tpl></div>'+
								'<div style="vertical-align: middle;display:table-cell;">' +
								'<h3 <tpl if="color">style=\"color: #{color};\"</tpl>>' +
								'<tpl if="prefixes">{prefixes} </tpl>{name}<tpl if="suffixes"> {suffixes}</tpl>' +
								'</h3>' +
								'<h4>{jobTitle} <tpl if="values.department">- {department}</tpl></h4>' +
								'</div>'
						})

					]
					
				},

				this.emailAddresses = new Ext.BoxComponent({
					xtype: "box",
					listeners: {
						scope: this,
						afterrender: function(box) {
							box.getEl().on('click', function(e) {		
								
								//don't execute when user selects text
								if(window.getSelection().toString().length > 0) {
									return;
								}
								
								var container = box.getEl().dom.firstChild, 
								item = e.getTarget("a");

								if(!item) {
									return;
								}

								var	i = Array.prototype.indexOf.call(container.getElementsByTagName("a"), item);

								e.preventDefault();
								go.showComposer({
									to: this.data.emailAddresses[i].email,
									name: this.data.name,
									entity: "Contact",
									entityId: this.data.id
								});

							}, this);
						}
					},
					tpl: '<div class="icons">\
						<tpl for="emailAddresses">\
							<a href="mailto:{email}"><tpl if="xindex == 1"><i class="icon label">email</i></tpl>\
							<span>{email}</span>\
							<label>{[Ext.util.Format.htmlEncode(t("emailTypes")[values.type] || values.type)]}</label>\
							</a>\
						</tpl>\
					</div>'
				}), 


				this.phoneNumbers = new Ext.BoxComponent({
					xtype: "box",
					listeners: {
						scope: this,
						afterrender: function(box) {
							
							box.getEl().on('click', function(e){				
								
								//don't execute when user selects text
								if(window.getSelection().toString().length > 0) {
									return;
								}

								var container = box.getEl().dom.firstChild, 
								item = e.getTarget("a");

								if(!item) {
									return;
								}

								var i = Array.prototype.indexOf.call(container.getElementsByTagName("a"), item);
							
								go.util.callto({
									number: this.data.phoneNumbers[i].number.replace(/[^0-9+]/g, ""),
									name: this.data.name,
									entity: "Contact",
									entityId: this.data.id
								}, e);

							}, this);
						}
					},
					tpl: '<div class="icons">\
						<tpl for="phoneNumbers">\
							<a href="tel:{[values.number.replace(/[^0-9+]/g, \'\')]}"><tpl if="xindex == 1"><i class="icon label">phone</i></tpl>\
							<span>{number}</span>\
							<label>{[Ext.util.Format.htmlEncode(t("phoneTypes")[values.type] || values.type)]}</label>\
							</a>\
						</tpl>\
					</div>'
				}),
				
				{
					xtype: "box",
					listeners: {
						scope: this,
						afterrender: function(box) {
							box.getEl().on('click', function(e){

								//don't execute when user selects text
								if(window.getSelection().toString().length > 0) {
									return;
								}

								var container = box.getEl().dom.firstChild, 
								item = e.getTarget("a", box.getEl()),
								i = Array.prototype.indexOf.call(container.getElementsByTagName("a"), item);
								
								go.util.streetAddress(this.data.addresses[i]);
							}, this);
						}
					},
					tpl: '<div class="icons">\
					<tpl for="addresses">\
						<hr class="indent">\
						<a class="s6"><i class="icon label">location_on</i>\
							<span style="white-space:pre">{formatted}</span>\
							<label>{[Ext.util.Format.htmlEncode(t("addressTypes")[values.type] || values.type)]}</label>\
						</a>\
					</tpl>\
					</div>'
				}, {
					xtype: "box",
					listeners: {
						scope: this,
						afterrender: function(box) {
							
							box.getEl().on('click', function(e){

								//don't execute when user selects text
								if(window.getSelection().toString().length > 0) {
									return;
								}

								var container = box.getEl().dom.firstChild, 
								item = e.getTarget("a", box.getEl());

								if(!item) {
									return;
								}

								var i = Array.prototype.indexOf.call(container.getElementsByTagName("a"), item);
								
								go.util.showDate(new Date(this.data.dates[i].date));
							}, this);
						}
					},
					tpl: '<tpl if="dates.length"><div class="icons">\
					<hr class="indent">\
						<tpl for="dates"><a class="s6"><tpl if="xindex == 1"><i class="icon label">cake</i></tpl>\
							<span>{[go.util.Format.date(values.date)]}</span>\
							<label>{[Ext.util.Format.htmlEncode(t("dateTypes")[values.type] || values.type)]}</label>\
						</a></tpl>\
					</div>	</tpl>'
				},	{
					xtype: "box",
					tpl: '<div class="icons">' +
						'<hr class="indent">' +
						'<tpl for="addressbook">' +
							'<p class="s6">' +
								'<i class="icon label">import_contacts</i>' +
								'<span>{name}</span>	' +
								'<label>'+ t("Address book") + '</label>' +
							'</p>' +
						'</tpl>' +

						'<tpl if="gender == \'M\'">' +
							'<p class="s6">' +
								'<i class="label ic-gender-male"></i>' +
								'<span>' + t("Male") + '</span>' +
								'<label>'+ t("Gender") + '</label>' +
							'</p>' +
						'</tpl>'+

						'<tpl if="gender == \'F\'">' +
							'<p>' +
								'<i class="label ic-gender-female"></i>' +
								'<span>' + t("Female") + '</span>' +
								'<label>'+ t("Gender") + '</label>' +
							'</p>' +
						'</tpl>'+

						'</div>'
				},{

					title: t('Company'),
					onLoad: function (dv) {
						this.setVisible(dv.data.IBAN || dv.data.vatNo || dv.data.vatReverseCharge || dv.data.registrationNumber || dv.data.debtorNumber || dv.data.buyerReference);
					},
					collapsible:true,
					tpl: '<p class="s6 pad">\
						<tpl if="values.IBAN"><label>IBAN</label>\<span>{IBAN}</span><br><br></tpl>\
						<tpl if="values.vatNo"><label>{[t("VAT number")]}</label><span>{vatNo}</span><br><br></tpl>\
						<label>{[t("Reverse charge VAT")]}</label><span>{[values.vatReverseCharge? t("Yes") : t("No") ]}</span>\
					</p>\
					<p class="s6 pad">\
						<tpl if="values.registrationNumber"><label>{[t("Registration number")]}</label><span>{registrationNumber}</span><br><br></tpl>\
						<tpl if="values.debtorNumber"><label>{[t("Debtor number")]}</label><span>{debtorNumber}</span><br><br></tpl>\
						<tpl if="values.buyerReference"><label>{[t("Buyer reference")]}</label><span>{buyerReference}</span></tpl>\
					</p>'
				}]
			},{
				collapsible: true,
					xtype: 'panel',
					title: t("Notes"),
					autoHeight: true,
					items: [{
						xtype: 'readmore'
					}],
					onLoad: function (detailView) {						
						this.setVisible(!!detailView.data.notes);
						this.items.first().setText(go.util.textToHtml(detailView.data.notes) );
					}
				}
			]
		});


		go.modules.community.addressbook.ContactDetail.superclass.initComponent.call(this);

		this.addCustomFields();
		this.addCFRelationGrids();

		//Sort contact types to top
		this.addLinks(function(a, b) {

			if(a.link.entity == "Contact" && b.link.entity != "Contact") {
				return -1;
			}
			return 1;
		});
		this.addComments();
		this.addActionDate();
		this.addFiles();
		this.addHistory();

	},

	addActionDate: function() {
		const dateFld = new Ext.form.DateField({
			listeners: {
				change: (date, v) => {

					go.Db.store("Contact")
						.save({actionAt: date.getValue().format("Y-m-d")}, this.data.id)
						.catch((e) => GO.errorDialog.show(e))
						.then(() => {
							go.Notifier.flyout({title: t("Success"), description: t("Saved successfully")});
						});
				}
			}
		});
		this.items.add(new Ext.Panel({
			stateId: "contact-action-date",
			collapsible: true,
			onLoad: () => {
				dateFld.setValue(this.data.actionAt);
			},
			title: t("Action date"),
			items: [{
				xtype: 'fieldset',
				items:[dateFld]
			}]
		}));
	},

	onLoad: function () {
		this.getTopToolbar().getComponent("edit").setDisabled(this.data.permissionLevel < go.permissionLevels.write);
		go.modules.community.addressbook.ContactDetail.superclass.onLoad.call(this);
	},

	initToolbar: function () {

		let items = this.tbar || [];

		items = items.concat([
			'->',
			{
				itemId: "edit",
				iconCls: 'ic-edit',
				tooltip: t("Edit"),
				handler: function (btn, e) {
					var dlg = new go.modules.community.addressbook.ContactDialog();
					dlg.load(this.data.id).show();
				},
				scope: this
			},

			new go.detail.addButton({
				detailView: this
			}),

			{
				xtype: "linkbrowserbutton"
			},

			this.moreMenu = {
				iconCls: 'ic-more-vert',
				menu: new go.modules.community.addressbook.ContactContextMenu({listeners: {
					'beforeshow': (me) => {
						me.setRecords([{data:this.data,id:this.data.id}]).addPrintBody(this.body);
					}
				}})
			}]);

		if(go.Modules.isAvailable("legacy", "files")) {
			items.splice(items.length - 1, 0,{
				xtype: "detailfilebrowserbutton"
			});
		}

		var tbarCfg = {
			xtype: "toolbar",
			disabled: true,
			items: items
		};

		return tbarCfg;

	},


	getEmailComposerConfig: function() {

		return go.Db.store('Contact').single(this.currentId).then(contact => {
			const to = contact.emailAddresses.length ? '"' + contact.name.replace('/"/g', '\\"') + '" <' + contact.emailAddresses[0].email + ">" : "";

			return {
				entity: "Contact",
				entityId: contact.id,
				values: {
					to: to
				}
			};
		})


	},
});