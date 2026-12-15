import {Component} from "@intermesh/goui";
import {Bookmark, safeBookmarkUrl} from "./Index.js";

/**
 * Shows the site of a bookmark in an iframe
 */
export class BookmarkIFrame extends Component {
	constructor(bookmark: Bookmark) {
		super();
		this.cls = "fit bookmark-iframe";

		// Set as properties, so a name or URL with quotes can't add markup
		const iframe = document.createElement("iframe");
		iframe.title = bookmark.name;
		iframe.referrerPolicy = "origin-when-cross-origin";
		const url = safeBookmarkUrl(bookmark.content);
		if (url) {
			iframe.src = url;
		}
		this.el.append(iframe);
	}
}
