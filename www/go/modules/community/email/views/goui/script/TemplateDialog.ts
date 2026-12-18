import {
	arrayfield,
	ArrayField,
	browser,
	btn,
	checkbox,
	comp,
	ContainerField,
	containerfield,
	fieldset,
	Format,
	htmlfield,
	Notifier,
	t,
	textfield,
	Window
} from "@intermesh/goui";
import {client, FormWindow, modules} from "@intermesh/groupoffice-core";

/**
 * The translations of this module: FormWindow makes core the default module, because EmailTemplate is a core entity
 */
function tr(text: string): string {
	return t(text, "community", "email");
}

/**
 * Creates and edits an e-mail template of this module, with its attachments and permissions
 *
 * The images in the text are blobs: the server saves them as inline attachments of the template. The tags of the old
 * e-mail module, like {contact:firstName}, and "{body}" for the text of the message are filled when the template is
 * used, see Email/fillTemplate.
 */
export class TemplateDialog extends FormWindow {
	private readonly attachments: ArrayField;

	constructor() {
		super("EmailTemplate");

		this.title = tr("E-mail template");
		this.stateId = "email-template-dialog";
		this.width = 900;
		this.height = 760;
		this.cls += " email-template-dialog";

		this.generalTab.items.add(
			fieldset({cls: "vbox gap fit"},
				textfield({name: "name", label: tr("Name"), required: true}),
				textfield({name: "subject", label: tr("Subject")}),
				htmlfield({
					name: "body",
					label: tr("Text"),
					hint: tr("Use {body} for the place of the text of the message, and tags like {contact:firstName} for the contact it's written to."),
					flex: 1,
					cls: "email-template-body",
					listeners: {
						insertimage: ({file, img}) => void this.uploadImage(file, img)
					}
				}),
				comp({cls: "hbox gap"},
					this.attachments = arrayfield({
						name: "attachments",
						flex: 1,
						cls: "email-attachments",
						buildField: (value: any) => containerfield({cls: "hbox"},
							btn({
								icon: "close",
								title: tr("Remove"),
								text: (value.name || tr("Unnamed")) + (value.size ? " (" + Format.fileSize(value.size) + ")" : ""),
								handler: (button) => button.findAncestorByType(ContainerField)!.remove()
							}),
							textfield({name: "blobId", hidden: true}),
							textfield({name: "name", hidden: true}),
							checkbox({name: "attachment", hidden: true})
						)
					}),
					btn({icon: "attach_file", title: tr("Attach files"), handler: () => void this.pickFiles()})
				),
				textfield({name: "moduleId", hidden: true})
			)
		);

		this.addSharePanel();

		this.form.on("load", ({data}) => {
			this.title = data.name;
		});
	}

	/**
	 * Start a new template of this module
	 */
	public create() {
		this.form.value = {moduleId: modules.get("community", "email")!.id, attachments: []};
	}

	private async uploadImage(file: File, img: HTMLImageElement) {
		this.mask();
		try {
			const blob = await client.upload(file);
			// a URL that stays, which the server finds the blob in, see EmailTemplate::parseImages()
			img.src = client.downloadUrl(blob.id);
			img.removeAttribute("id");
		} catch (e: any) {
			img.remove();
			Notifier.error(e.message ?? e);
		} finally {
			this.unmask();
		}
	}

	private async pickFiles() {
		const files = await browser.pickLocalFiles(true);
		this.mask();
		try {
			const blobs = await client.uploadMultiple(files);
			this.attachments.value = (this.attachments.value as any[]).concat(blobs.map((blob: any) => ({
				blobId: blob.id, name: blob.name, size: blob.size, attachment: true
			})));
		} catch (e: any) {
			void Window.error(e.message ?? e);
		} finally {
			this.unmask();
		}
	}
}
