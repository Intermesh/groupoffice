import {
	AclLevel,
	addbutton,
	client,
	CustomFieldDetailFieldset,
	customFields,
	DetailPanel,
	filesbutton,
	img,
	linkbrowsebutton,
	AddressLinkData,
	modules,
	streetAddressLink,
	StreetAddressParts
} from "@intermesh/groupoffice-core";
import {addressBookDS, addressBookGroupDS, Contact, contactDS, ContactUrl} from "./Index.js";
import {
	a,
	arrayfield,
	avatar,
	btn,
	Button,
	collapsebtn,
	comp,
	Component,
	containerfield,
	DataSourceForm,
	datasourceform,
	DateField,
	datefield,
	displayfield,
	Format,
	h3,
	h4,
	hr,
	menu,
	Notifier,
	t,
	tbar,
	Window
} from "@intermesh/goui";
import {CommentsPanel} from "@intermesh/community-comments";
import {ContactDialog} from "./ContactDialog.js";
import {matchesFieldSetFilter} from "./CustomFieldSetFilter.js";

/**
 * Translated text of a gender value
 */
export function genderText(gender: string | null | undefined): string {
	switch (gender) {
		case 'M':
			return t("Male");
		case 'F':
			return t("Female");
		case 'N':
			return t("Non-binary");
		case 'P':
			return t("Won't say");
		default:
			return "";
	}
}

export class ContactDetail extends DetailPanel<Contact> {
	private readonly form: DataSourceForm;

	private photo!: Component;
	private emailSection!: Component;
	private phoneSection!: Component;
	private addressSeparator!: Component;
	private addressSection!: Component;
	private dateSeparator!: Component;
	private dateSection!: Component;
	private addressBookName!: Component;
	private genderLabel!: Component;
	private genderField!: Component;
	private companyHeader!: Component;
	private companySection!: Component;
	private notesCard!: Component;
	private actionAtField!: DateField;

	private starButton!: Button;
	private removeFromGroupButton!: Button;
	private editButton!: Button;
	private deleteButton!: Button;
	private sendButton!: Button;

	/**
	 * Incremented on every load, so the result of a request for a contact that is no longer shown is ignored
	 */
	private loadCount = 0;

	constructor() {
		super("Contact");

		this.form = datasourceform({
				dataSource: contactDS
			},
			this.createGeneralCard(),
			this.notesCard = comp({cls: "normalized card", hidden: true},
				tbar({}, h3({text: t("Notes")})),
				displayfield({
					name: "notes",
					cls: "pad",
					tagName: "div",
					flex: 1
				})
			)
		);

		this.scroller.items.add(this.form);

		this.on("load", ({entity}) => {
			void this.onEntityLoad(entity);
		});

		this.on("reset", () => {
			this.loadCount++;
			this.form.reset();
		});

		if (modules.isAvailable("community", "comments")) {
			this.scroller.items.add(new CommentsPanel(this.entityName));
		}

		this.addCustomFields();
		this.addLinks();
		this.addActionDate();

		this.addFiles();
		this.addHistory();

		this.toolbar.items.add(
			this.editButton = btn({
				icon: "edit",
				title: t("Edit"),
				handler: () => {
					const dlg = new ContactDialog(this.entity!.isOrganization);

					void dlg.load(this.entity!.id);
					dlg.show();
				}
			}),
			addbutton(),
			linkbrowsebutton(),
			btn({
				icon: "more_vert",
				menu: menu({},
					this.starButton = btn({
						icon: "star",
						handler: () => {
							contactDS.update(this.entity!.id, {
								starred: !this.entity!.starred
							})
								.then(() => this.reload())
								.catch((e) => Window.error(e));
						}
					}),
					hr(),
					this.removeFromGroupButton = btn({
						icon: "clear",
						text: t("Remove from group")
					}),
					hr(),
					btn({
						icon: "print",
						text: t("Print"),
						handler: () => {
							this.print();
						}
					}),
					btn({
						icon: "cloud_download",
						text: t("Export") + " (vCard)",
						handler: () => {
							void this.exportVCard();
						}
					}),
					this.sendButton = btn({
						icon: "attach_file",
						text: t("Send") + " (vCard)",
						hidden: !modules.isAvailable("legacy", "email"),
						handler: async () => {
							try {
								const result = await client.jmap("Contact/export", {extension: "vcf", ids: [this.entity!.id]});
								GO.email.showComposer({blobs: [result.blob]});
							} catch (e) {
								void Window.error(e);
							}
						}
					}),
					hr(),
					this.deleteButton = btn({
						icon: "delete",
						text: t("Delete"),
						handler: async () => {
							await contactDS.confirmDestroy([this.entity!.id]);
						}
					})
				)
			})
		)

		if (modules.isAvailable("legacy", "files")) {
			this.toolbar.items.insert(-1, filesbutton());
		}
	}

	private createGeneralCard() {
		return comp({cls: "normalized card pad"},
			comp({cls: "hbox addressbook-detail-header"},
				this.photo = comp({cls: "meta"}),
				comp({cls: "vbox gap", flex: 1},
					displayfield({
						tagName: "div",
						name: "name",
						renderer: () => {
							const entity = this.entity;
							if (!entity) {
								return "";
							}

							const fullName = comp({
								text: [entity.prefixes, entity.name, entity.suffixes].filter(Boolean).join(" ")
							});

							// the color is chosen per contact, so it can't be a class
							if (entity.color && /^[0-9a-f]{6}$/i.test(entity.color)) {
								fullName.el.style.color = "#" + entity.color;
							}

							return fullName;
						}
					}),
					displayfield({
						tagName: "div",
						name: "jobTitle",
						renderer: (v) => (v && this.entity?.department) ? `${v} - ${this.entity.department}` : v ?? ""
					})
				),
				displayfield({
					name: "urls",
					tagName: "div",
					flex: 1,
					renderer: (v) => comp({}, ...this.buildUrlLinks(v))
				})
			),

			this.emailSection = comp({cls: "hbox addressbook-detail-row", flex: 1, hidden: true},
				comp({tagName: "i", cls: "icon ic-email addressbook-detail-icon"}),
				arrayfield({
					flex: 1,
					name: "emailAddresses",
					buildField: (value) => containerfield({},
						// GroupOffice opens the menu of the address for it, which links a message to the contact
						a({
								cls: "vbox addressbook-detail-link",
								href: "mailto:" + value.email,
								dataSet: {name: this.entity!.name, entity: "Contact", entityId: this.entity!.id} satisfies AddressLinkData
							},
							comp({
								tagName: "h5",
								text: t("emailTypes", "community", "addressbook")[value.type] ?? value.type
							}),
							comp({text: value.email})
						)
					)
				})
			),

			this.phoneSection = comp({cls: "hbox addressbook-detail-row", flex: 1, hidden: true},
				comp({tagName: "i", cls: "icon ic-phone addressbook-detail-icon"}),
				arrayfield({
					flex: 1,
					name: "phoneNumbers",
					buildField: (value) => containerfield({},
						a({cls: "vbox addressbook-detail-link", href: "tel:" + value.number.replace(/[^0-9+]/g, "")},
							comp({
								tagName: "h5",
								text: t("phoneTypes", "community", "addressbook")[value.type] ?? value.type
							}),
							comp({text: value.number})
						)
					)
				})
			),

			this.addressSeparator = hr({hidden: true}),
			this.addressSection = comp({cls: "hbox addressbook-detail-row", flex: 1, hidden: true},
				comp({tagName: "i", cls: "icon ic-location-on addressbook-detail-icon"}),
				arrayfield({
					flex: 1,
					name: "addresses",
					buildField: (value) => containerfield({},
						a({cls: "vbox addressbook-detail-link", ...ContactDetail.mapLink(value)},
							comp({
								tagName: "h5",
								text: t("addressTypes", "community", "addressbook")[value.type] ?? value.type
							}),
							comp({cls: "addressbook-detail-address", text: value.formatted})
						)
					)
				})
			),

			this.dateSeparator = hr({hidden: true}),
			this.dateSection = comp({cls: "hbox addressbook-detail-row", flex: 1, hidden: true},
				comp({tagName: "i", cls: "icon ic-cake addressbook-detail-icon"}),
				arrayfield({
					flex: 1,
					name: "dates",
					buildField: (value) => containerfield({},
						comp({cls: "vbox"},
							comp({
								tagName: "h5",
								text: t("dateTypes", "community", "addressbook")[value.type] ?? value.type
							}),
							comp({text: Format.date(value.date)})
						)
					)
				})
			),

			hr(),
			comp({cls: "hbox addressbook-detail-row", flex: 1},
				comp({tagName: "i", cls: "icon ic-import-contacts addressbook-detail-icon"}),
				comp({cls: "vbox"},
					comp({tagName: "h5", text: t("Address book")}),
					this.addressBookName = comp(),
					this.genderLabel = comp({tagName: "h5", text: t("Gender"), hidden: true}),
					this.genderField = displayfield({
						name: "gender",
						tagName: "div",
						renderer: v => genderText(v)
					})
				)
			),

			this.companyHeader = tbar({cls: "border-top", hidden: true},
				h4({text: t("Company")}),
				'->',
				collapsebtn({target: btn => btn.parent!.nextSibling()!})
			),
			this.companySection = comp({cls: "vbox", hidden: true},
				displayfield({name: "IBAN", label: t("IBAN"), hideWhenEmpty: true}),
				displayfield({name: "vatNo", label: t("VAT number"), hideWhenEmpty: true}),
				displayfield({
					name: "vatReverseCharge",
					label: t("Reverse charge VAT"),
					renderer: (v) => v ? t("Yes") : "",
					hideWhenEmpty: true
				}),
				displayfield({
					name: "registrationNumber",
					label: t("Registration number"),
					hideWhenEmpty: true
				}),
				displayfield({name: "debtorNumber", label: t("Debtor number"), hideWhenEmpty: true}),
			)
		);
	}

	/**
	 * The href and target of a link that shows an address on a map
	 */
	private static mapLink(address: StreetAddressParts): {href: string, target?: string} {
		const {href, newWindow} = streetAddressLink(address);
		return newWindow ? {href, target: "_blank"} : {href};
	}

	/**
	 * Runs the handler when the component is clicked, unless the user selected text in it
	 */
	private clickable(cmp: Component, handler: (ev: MouseEvent) => void): Component {
		cmp.el.addEventListener("click", (ev) => {
			ev.preventDefault();
			if (window.getSelection()!.toString().length > 0) {
				return;
			}
			handler(ev);
		});
		return cmp;
	}

	/**
	 * The custom field sets, each in a component that is hidden when the field set isn't meant for the contact. The
	 * field set hides itself when it has no values.
	 */
	private customFieldSets: {fieldSet: CustomFieldDetailFieldset, cmp: Component}[] = [];

	protected addCustomFields() {
		this.customFieldSets = customFields.getFieldSets(this.entityName).map(fs => {
			const fieldSet = new CustomFieldDetailFieldset(fs);
			return {fieldSet, cmp: comp({}, fieldSet)};
		});

		this.form.items.add(...this.customFieldSets.map(fs => fs.cmp));
	}

	private async onEntityLoad(entity: Contact) {
		const loadCount = ++this.loadCount;

		this.customFieldSets.forEach(fs => {
			fs.cmp.hidden = !matchesFieldSetFilter(fs.fieldSet.fieldSet, entity);
		});

		this.photo.items.replace(
			entity.photoBlobId
				? this.clickable(img({
					cls: "goui-avatar addressbook-detail-link",
					blobId: entity.photoBlobId,
					title: entity.name
				}), () => {
					window.open(client.downloadUrl(entity.photoBlobId!) + "&inline=1");
				})
				: avatar(entity.isOrganization ? {displayName: entity.name, icon: "business"} : {displayName: entity.name})
		);

		this.emailSection.hidden = !entity.emailAddresses?.length;
		this.phoneSection.hidden = !entity.phoneNumbers?.length;
		this.addressSeparator.hidden = this.addressSection.hidden = !entity.addresses?.length;
		this.dateSeparator.hidden = this.dateSection.hidden = !entity.dates?.length;
		this.genderLabel.hidden = this.genderField.hidden = !genderText(entity.gender);
		this.companyHeader.hidden = this.companySection.hidden =
			!(entity.IBAN || entity.vatNo || entity.vatReverseCharge || entity.registrationNumber || entity.debtorNumber);
		this.notesCard.hidden = !entity.notes;

		this.form.value = entity;

		this.actionAtField.value = entity.actionAt ?? undefined;
		this.starButton.text = entity.starred ? t("Unstar") : t("Star");

		this.removeFromGroupButton.menu = undefined;
		this.removeFromGroupButton.disabled = true;

		// like the server: changing the contact needs write permission and deleting it delete permission
		const mayWrite = entity.permissionLevel >= AclLevel.WRITE;
		this.editButton.disabled = !mayWrite;
		this.deleteButton.disabled = entity.permissionLevel < AclLevel.DELETE;
		this.actionAtField.readOnly = !mayWrite;

		this.addressBookName.text = "";

		const [addressBook, groups] = await Promise.all([
			addressBookDS.single(entity.addressBookId!).catch(() => undefined),
			entity.groups?.length ? addressBookGroupDS.get(entity.groups) : undefined
		]);

		if (loadCount !== this.loadCount) {
			// another contact was loaded in the meantime
			return;
		}

		this.addressBookName.text = addressBook?.name ?? "";

		if (groups?.list.length && mayWrite) {
			this.removeFromGroupButton.menu = menu({},
				...groups.list.map((group) => btn({
					text: group.name,
					handler: () => {
						contactDS.update(entity.id, {
							groups: (entity.groups ?? []).filter(id => id != group.id)
						})
							.then(() => this.reload())
							.catch((e) => Window.error(e));
					}
				}))
			);
			this.removeFromGroupButton.disabled = false;
		}
	}

	private async exportVCard() {
		const entity = this.entity!;

		try {
			const result = await client.jmap("Contact/export", {extension: "vcf", ids: [entity.id]});
			await client.downloadBlobId(result.blob.id, (entity.name || t("Contact")) + ".vcf");
		} catch (e) {
			void Window.error(e);
		}
	}

	private buildUrlLinks(contactUrls: ContactUrl[] | undefined) {
		const links: Component[] = [];

		(contactUrls ?? []).forEach((contactUrl) => {
			const href = ContactDetail.urlToHref(contactUrl);
			if (!href) {
				return;
			}

			const link = comp({
				tagName: "a",
				cls: `addressbook-url ${contactUrl.type}`,
				title: contactUrl.url
			});
			link.attr = {href, target: "_blank", rel: "noopener noreferrer"};
			links.push(link);
		});

		return links;
	}

	/**
	 * Make a link of a URL of a contact. Social media types may hold just the user name. Only http and https are
	 * allowed, so a "javascript:" URL can't run.
	 */
	private static urlToHref(contactUrl: ContactUrl): string | undefined {
		let url = contactUrl.url.trim();

		if (!/^[a-z][a-z0-9+.-]*:/i.test(url)) {
			switch (contactUrl.type) {
				case "twitter":
					url = "https://x.com/" + url;
					break;
				case "facebook":
					url = "https://www.facebook.com/" + url;
					break;
				case "linkedin":
					url = "https://linkedin.com/in/" + url;
					break;
				default:
					url = "https://" + url;
					break;
			}
		}

		try {
			const parsed = new URL(url);
			return parsed.protocol === "http:" || parsed.protocol === "https:" ? parsed.href : undefined;
		} catch (e) {
			return undefined;
		}
	}

	private addActionDate() {
		this.scroller.items.add(
			comp(
				{
					cls: "normalized card pad"
				},
				this.actionAtField = datefield({
					flex: 1,
					label: t("Action date"),
					name: "actionAt",
					listeners: {
						change: ({newValue, oldValue}) => {
							if (newValue === oldValue) {
								return
							}

							contactDS.update(this.entity!.id, {
								actionAt: newValue
							}).catch((reason) => {
								Notifier.notify({category: "error", text: reason.message});
							});
						}
					}
				})
			)
		)
	}
}
