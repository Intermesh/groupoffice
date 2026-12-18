import {FormWindow, jmapds, client, AclLevel} from "@intermesh/groupoffice-core";
import {
	browser,
	btn,
	Button,
	checkbox,
	CheckboxField,
	combobox,
	comp,
	fieldset,
	HiddenField,
	hiddenfield,
	t,
	TextAreaField,
	textarea,
	TextField,
	textfield
} from "@intermesh/goui";
import {bookmarksCategoryDS} from "./Index.js";

export class BookmarksDialog extends FormWindow {
	private readonly newTabCheckbox: CheckboxField
	private urlTextField: TextField
	private nameTextField: TextField
	private descriptionTextField: TextAreaField
	private logoButton: Button
	private logoHiddenField: HiddenField

	constructor() {
		super("Bookmark");

		this.title = t("Bookmark");

		this.stateId = "bookmark-dialog";
		this.maximizable = true;
		this.resizable = true;
		this.modal = true;

		this.height = 650;
		this.width = 500;

		this.form.on("load", ({data}) => this.syncNewTab(!!data.behaveAsModule));

		this.generalTab.items.add(
			fieldset({},
				this.urlTextField = textfield({
					name: "content",
					type: "url",
					label: "URL",
					placeholder: "https://example.com",
					required: true,
					listeners: {
						change: async ({newValue}) => {
							this.mask();

							await client.jmap("community/bookmarks/Bookmark/description", {
								url: newValue
							}).then(async (response) => {
								this.nameTextField.value = response.title;
								this.descriptionTextField.value = response.description;
								this.urlTextField.value = response.url;

								if (response.logo) {
									const blobURL = await client.getBlobURL(response.logo);

									this.logoButton.style = {
										backgroundImage: `url(${blobURL})`
									}

									this.logoHiddenField.value = response.logo;
								}

								this.unmask();
							})
						}
					}
				}),
				this.nameTextField = textfield({
					name: "name",
					label: t("Title"),
					required: true
				}),
				this.descriptionTextField = textarea({
					name: "description",
					label: t("Description")
				}),

				combobox({
					dataSource: bookmarksCategoryDS,
					storeConfig: {
						sort: [{property: "name"}]
					},
					filter: {permissionLevel: AclLevel.WRITE},
					label: t("Category"),
					name: "categoryId",
					required: true,
					selectFirst: true
				}),

				this.logoHiddenField = hiddenfield({
					name: "logo",
					listeners: {
						setvalue: async ({newValue}) => {
							const blobURL = await client.getBlobURL(newValue);

							this.logoButton.style = {
								backgroundImage: `url(${blobURL})`
							}
						}
					}
				}),
				comp({cls: "vbox"},
					comp({tagName: "h5", text: t("Logo"), style: {margin: "0 0.5rem"}}),
					this.logoButton = btn({
						cls: "outlined",
						style: {
							width: '32px',
							height: '32px',
							backgroundRepeat: 'no-repeat',
							backgroundSize: 'cover',
						},
						handler: async () => {
							const files = await browser.pickLocalFiles(false, false, "image/*");
							this.mask();
							const blob = await client.upload(files[0]);
							this.unmask();

							this.logoHiddenField.value = blob.id;
						}
					})
				),
				checkbox({
					name: "behaveAsModule",
					label: t("Behave as a module (Browser reload required)"),
					listeners: {
						change: ({newValue}) => this.syncNewTab(newValue)
					}
				}),
				this.newTabCheckbox = checkbox({
					value: true,
					disabled: true,
					name: "openExtern",
					label: t("Open in new browser tab"),
					hint: t("Turn off to open the site inside GroupOffice. Some sites don't allow that.", "community", "bookmarks")
				})
			)
		);
	}

	/**
	 * Only a bookmark that behaves as a module may open inside GroupOffice. Some sites don't allow that, so it may still
	 * open in a new browser tab.
	 */
	private syncNewTab(behaveAsModule: boolean) {
		this.newTabCheckbox.disabled = !behaveAsModule;
		if (!behaveAsModule) {
			this.newTabCheckbox.value = true;
		}
	}
}
