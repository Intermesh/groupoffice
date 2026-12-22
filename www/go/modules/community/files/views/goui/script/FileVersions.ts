import {btn, comp, Component, EntityID, Format, h4, t, Window} from "@intermesh/goui";
import {JmapDataSource, principalDS} from "@intermesh/groupoffice-core";
import {downloadUrl, FileNode, fileNodeDS} from "./Index.js";
import {showError} from "./Errors.js";

/**
 * An earlier content of a file, see the FileVersion entity
 */
export interface FileVersion {
	id: EntityID,
	nodeId: EntityID,
	version: number,
	blobId: string,
	size: number,
	mediaType: string | null,
	createdAt: string,
	createdBy: string | null
}

export const fileVersionDS = new JmapDataSource<FileVersion>("FileVersion");

/**
 * The earlier versions of a file, the newest first, to download or to restore. Hidden when there are none.
 */
export class FileVersions extends Component {
	private node?: FileNode;
	private readonly rows: Component;

	constructor() {
		super();
		this.cls = "files-versions pad";
		this.hidden = true;
		this.items.add(
			h4(t("Versions")),
			this.rows = comp()
		);
	}

	/**
	 * @param node The file, or undefined to show nothing
	 * @param mayRestore Whether the user may change the content of the file
	 */
	public async load(node: FileNode | undefined, mayRestore: boolean) {
		if (this.node?.id !== node?.id) {
			this.hidden = true;
		}
		this.node = node;
		if (!node) {
			return;
		}

		let rows: Component[] = [];
		try {
			const {ids} = await fileVersionDS.query({filter: {nodeId: node.id}, sort: [{property: "version", isAscending: false}]});
			const versions = (await fileVersionDS.get(ids)).list;
			rows = await Promise.all(versions.map(version => this.createRow(node, version, mayRestore)));
		} catch (e) {
			// the file itself still shows
			console.error(e);
		}
		// another file was opened, or this one changed, in the meantime
		if (this.node === node) {
			this.rows.items.replace(...rows);
			this.hidden = !rows.length;
		}
	}

	private async createRow(node: FileNode, version: FileVersion, mayRestore: boolean): Promise<Component> {
		const author = version.createdBy ? await principalDS.single(version.createdBy).catch(() => undefined) : undefined;
		return comp({cls: "hbox gap files-row"},
			comp({flex: 1},
				comp({text: Format.dateTime(version.createdAt)}),
				comp({cls: "files-row-info", text: [author?.name, Format.fileSize(version.size)].filter(Boolean).join(" · ")})
			),
			btn({
				icon: "download",
				title: t("Download"),
				handler: () => {
					window.open(downloadUrl(node) + "&version=" + version.version);
				}
			}),
			btn({
				icon: "history",
				title: t("Restore"),
				hidden: !mayRestore,
				handler: () => void this.restore(node, version)
			})
		);
	}

	/**
	 * Give the file the content of the version. The content it has now becomes a version, so nothing is lost.
	 */
	private async restore(node: FileNode, version: FileVersion) {
		if (!await Window.confirm(t("Do you want to restore this version? The current content is kept as a version."))) {
			return;
		}
		try {
			await fileNodeDS.update(node.id, {blobId: version.blobId, mediaType: version.mediaType});
		} catch (e) {
			void showError(e);
		}
	}
}
