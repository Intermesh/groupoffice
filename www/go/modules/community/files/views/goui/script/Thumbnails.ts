import {client, isViewableImage} from "@intermesh/groupoffice-core";
import {FileNode, isDirectory} from "./Index.js";

/**
 * The server makes a thumbnail when it's requested the first time, which takes a lot of memory for a large photo. So
 * they're not all requested at once.
 */
const MAX_LOADING = 4;

/**
 * The server doesn't make thumbnails of larger files, see api/thumb.php
 */
const MAX_FILE_SIZE = 10 * 1024 * 1024;

/**
 * Twice the size in the stylesheet, for sharp images on high resolution screens
 */
const SIZE = 64;

let waiting: { img: HTMLImageElement, url: string }[] = [];
let loading = 0;
let scheduled = false;

/**
 * Whether to try a thumbnail for a file
 */
export function hasThumbnail(node: FileNode): boolean {
	return !isDirectory(node) && !!node.blobId && (node.size ?? 0) <= MAX_FILE_SIZE
		&& isViewableImage({name: node.name, mediaType: node.mediaType ?? undefined});
}

/**
 * Put a thumbnail over the icon in an element. The icon stays visible until the thumbnail is there, and when the server
 * can't make one.
 *
 * @param node The file, see {@link hasThumbnail}
 * @param el The element with the icon
 */
export function addThumbnail(node: FileNode, el: HTMLElement) {
	const img = document.createElement("img");
	img.className = "files-thumb";
	img.alt = "";
	img.hidden = true;
	img.draggable = false;
	el.append(img);

	waiting.push({img, url: client.thumbUrl(node.blobId!, SIZE, SIZE)});

	// after rendering, so the rows are in the page
	if (!scheduled) {
		scheduled = true;
		setTimeout(() => {
			scheduled = false;
			next();
		});
	}
}

function next() {
	while (loading < MAX_LOADING && waiting.length) {
		const {img, url} = waiting.shift()!;

		// the user has opened another folder in the meantime
		if (!img.isConnected) {
			continue;
		}

		loading++;
		const done = (success: boolean) => {
			loading--;
			if (success) {
				img.hidden = false;
				img.parentElement?.classList.add("files-has-thumb");
			} else {
				img.remove();
			}
			next();
		};
		img.onload = () => done(true);
		img.onerror = () => done(false);
		img.src = url;
	}
}
