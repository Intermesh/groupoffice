import {t} from "@intermesh/goui";
import {client, fileExtension, fileHandlers, modules} from "@intermesh/groupoffice-core";

modules.register({
	package: "community",
	name: "pdfeditor",
	async init() {
		client.on("authenticated", ({session}) => {
			if (session.capabilities["go:community:pdfeditor"]) {
				registerFileHandler();
			}
		});
	}
});

/**
 * "Open with" the PDF editor: a file of the files module that the user may change is saved back to it, a blob and a
 * read-only file open without "Save". The server checks the permission again when it saves, see api/upload.php.
 */
function registerFileHandler() {
	fileHandlers.register({
		id: "community/pdfeditor",
		get name() {
			return t("PDF editor", "community", "pdfeditor");
		},
		icon: "picture_as_pdf",
		supports: item => fileExtension(item.name) == "pdf",
		isDefault: () => true,
		open: (item, target) => {
			// The viewer only takes a file of its own origin, as a complete URL
			const fileUrl = item.blobId
				? new URL(client.downloadUrl(item.blobId), document.baseURI).href
				: target && document.location.origin + GO.url("files/file/download", {id: target.fileId});

			if (!fileUrl) {
				return;
			}

			const params = new URLSearchParams();
			if (target?.mayWrite) {
				// with these the viewer shows "Save"
				params.set("fileId", String(target.fileId));
				params.set("CSRFToken", client.CSRFToken);
			}
			// last, as in the documentation of the viewer
			params.set("file", fileUrl);

			window.open("go/modules/community/pdfeditor/views/pdf.js/web/viewer.html?" + params.toString(), "_blank");
		}
	});
}
