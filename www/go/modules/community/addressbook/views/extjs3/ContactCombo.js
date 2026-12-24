/* global Ext, go, GO */

(function() {
var cfg = {
	fieldLabel: t("Contact"),
	hiddenName: 'contactId',
	anchor: '100%',
	// emptyText: t("Please select..."),
	pageSize: 50,
	valueField: 'id',
	displayField: 'name',
	triggerAction: 'all',
	editable: true,
	selectOnFocus: false,
	forceSelection: true,	
	/**
	 * Set to true to show organizations, set to null to show both.
	 */
	isOrganization : false,
	initComponent: function () {

		this.createDialog = go.modules.community.addressbook.ContactDialog;

		if(this.allowNew == undefined) {
			this.allowNew = {
				isOrganization: this.isOrganization,
				addressBookId: this.newAddressBookId || go.User.addressBookSettings.defaultAddressBookId
			};
		}

		var comboFilter = {
			addressBookId: this.addressBookId,
			permissionLevel: this.permissionLevel || go.permissionLevels.write
		};

		if(Ext.isDefined(this.isOrganization)) {
			comboFilter.isOrganization = this.isOrganization;
		}

		Ext.applyIf(this, {
			store: new go.data.Store({
				fields: [
					'id',
					{
						name: 'name',
						sortType: Ext.data.SortTypes.asUCString,
						type: 'string',
						convert: function(name, data) {
							return go.modules.community.addressbook.renderName(data);
						}
					},
					"isOrganization",
					"photoBlobId", {name: "addressbook", type: "relation"}, {name: 'organizations', type: "relation"}, 'goUserId', 'phoneNumbers','addresses','emailAddresses','firstName', 'middleName', 'lastName', 'gender', 'color'],
				entityStore: "Contact",
				sortInfo: {
					// organizations have no first or last name to sort on
					field: this.isOrganization === true ? 'name' : go.User.addressBookSettings.sortBy,
					direction: 'ASC' 
				},
				filters: {
					combo: comboFilter
				}
			})
		});
		
		this.tpl = new Ext.XTemplate(
				'<tpl for=".">',
				'<div class="x-combo-list-item"><div class="user">\
					 <div class="avatar" style="{[this.getStyle(values)]}">{[this.getHtml(values)]}</div>\
					 <div class="wrap">\
						 <div><tpl if="!values.id"><b>' + t("Create new") + ':</b> </tpl>{[Ext.util.Format.htmlEncode(values.name)]}</div>\
						 <tpl if="values.emailAddresses && values.emailAddresses[0]"><small>{[Ext.util.Format.htmlEncode(values.emailAddresses[0].email)]}</small></tpl>\\n\
						 {[this.getSmallPrint(values)]}\
					 </div>\
				 </div></div>',
				'</tpl>', {
				getHtml: function (v) {
					if(v.photoBlobId) {
						return "";
					}
					return v.isOrganization  ? '<i class="icon">business</i>' : go.util.initials(v.name);
				},
				getStyle: function (v) {
					return v.photoBlobId ? 'background-image: url(' + go.Jmap.thumbUrl(v.photoBlobId, {w: 40, h: 40, zc: 1})  + ')"' : "background-image:none;background-color: #" + Ext.util.Format.htmlEncode(v.color);
				},
				getSmallPrint: function (v) {
					let retstr = ""
					if(v.organizations && v.organizations.length) {
						retstr += v.organizations.column("name").join(", ");
						retstr += " - ";
					}
					if(v.addressbook && v.addressbook.name) {
						retstr += v.addressbook.name;
					}
					if(retstr.length) {
						retstr = "<small>"+Ext.util.Format.htmlEncode(retstr)+"</small>";
					}
					return retstr;
				}
			}
		 );

		this.supr().initComponent.call(this);

	},

	setIsOrganization: function(isOrganization) {
		this.isOrganization = isOrganization;
		this.getStore().setFilter("isOrganization", {isOrganization: isOrganization});
		this.allowNew.isOrganization = isOrganization;
	}

	// setValue : function(v) {
	// 	debugger;
	// 	return this.supr().setValue(v);
	// }
};

go.modules.community.addressbook.ContactCombo = Ext.extend(go.form.ComboBox, cfg);
go.modules.community.addressbook.ContactComboReset = Ext.extend(go.form.ComboBoxReset, cfg);

/**
 * Combo box for the organizations chips of a contact.
 *
 * Searches the organizations of all address books the user can read and shows the address book of each result,
 * so organizations with the same name in different (personal) address books can be told apart.
 *
 * Set newAddressBookId to the address book where new organizations are created.
 */
go.modules.community.addressbook.OrganizationCombo = Ext.extend(go.form.ComboBox, Ext.apply({}, {
	fieldLabel: t("Organizations"),
	hiddenName: null,
	submit: false,
	isOrganization: true,
	permissionLevel: go.permissionLevels.read,
	emptyText: t("Please select..."),
	selectOnFocus: true,
	collapseOnSelect: true,
	value: ""
}, cfg));

Ext.reg("contactcombo", go.modules.community.addressbook.ContactCombo);
Ext.reg("contactcomboreset", go.modules.community.addressbook.ContactComboReset);

})();
