import {btn, comp, fieldset, Format, t, tbar, win, Window} from "@intermesh/goui";
import {
	client,
	countVObjects,
	fileExtension,
	FileHandlerItem,
	fileHandlers,
	fileHandlerStoredBlobId,
	fileHandlerText,
	jmapds
} from "@intermesh/groupoffice-core";
import {addressbookcombo} from "./AddressBookCombo.js";
import {ContactDialog} from "./ContactDialog.js";

const VCARD_TYPES = ["text/vcard", "text/x-vcard", "text/directory"];

/**
 * "Open with" for vCard files, like an attachment of an e-mail: a file with one contact is added to the default
 * address book and opens in the contact dialog, a file with more contacts is imported into an address book that the
 * user picks. The server checks the permission on the file and on the address book.
 */
export function registerVCardHandler() {
	fileHandlers.register({
		id: "community/addressbook",
		get name() {
			return t("vCard importer", "community", "addressbook");
		},
		icon: "contacts",
		supports: item => fileExtension(item.name) == "vcf" || VCARD_TYPES.includes((item.mediaType ?? "").toLowerCase()),
		isDefault: () => true,
		open: async (item, target) => {
			const text = await fileHandlerText(item, target),
				count = countVObjects(text, "VCARD");

			if (count > 1) {
				showVCardImport(item, await fileHandlerStoredBlobId(item, text, "text/vcard"), count);
				return;
			}

			if (count == 0) {
				throw t("This file has no contacts", "community", "addressbook");
			}

			if (!await Window.confirm(t("Are you sure that you would like to import this VCard?", "community", "addressbook"))) {
				return;
			}

			const result = await client.jmap("Contact/loadVCF", item.blobId ? {blobId: item.blobId} : {fileId: target!.fileId});
			// the dialog differs for an organisation
			const contact = await jmapds("Contact").single(result.contactId);
			const dlg = new ContactDialog(!!contact?.isOrganization);
			dlg.show();
			await dlg.load(result.contactId);
		}
	});
}

/**
 * Ask in which address book the contacts of a vCard file go, and import them in the background
 */
function showVCardImport(item: FileHandlerItem, blobId: string, count: number) {
	const addressBook = addressbookcombo({
		required: true,
		value: client.user.addressBookSettings?.defaultAddressBookId ?? null
	});

	const w = win({title: t("Import"), width: 500, modal: true},
		fieldset({cls: "pad flow"},
			comp({
				cls: "pad",
				text: t("Import {count} contacts from {name}", "community", "addressbook")
					.replace("{count}", String(count))
					.replace("{name}", item.name + (item.size ? " (" + Format.fileSize(item.size) + ")" : ""))
			}),
			addressBook
		),
		tbar({}, "->",
			btn({
				text: t("Import"),
				cls: "filled primary",
				handler: async () => {
					if (!addressBook.isValid()) {
						return;
					}
					w.mask();
					try {
						await client.jmap("Contact/import", {blobId, values: {addressBookId: addressBook.value}});
						w.close();
						void Window.alert(t("Importing is in progress in the background. You will be kept informed about progress via notifications."), t("Success"));
					} catch (e) {
						void Window.error(e);
					} finally {
						w.unmask();
					}
				}
			})
		)
	);
	w.show();
}
