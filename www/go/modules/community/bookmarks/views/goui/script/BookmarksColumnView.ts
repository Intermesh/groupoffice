import {comp, Component, DataSourceStore} from "@intermesh/goui";
import {bookmarkUrl} from "./Url.js";
import {client, img} from "@intermesh/groupoffice-core";
import {BookmarkContextMenu} from "./BookmarkContextMenu.js";

export class BookmarksColumnView extends Component {
	public store: DataSourceStore;

	constructor(store: DataSourceStore) {
		super();

		this.cls = "scroll bookmark-column-view";

		this.store = store;

		this.store.on("load", ( {records, target}) => {
			this.items.clear();

			const container = comp({cls: "flow"});

			let lastCategoryId = 0;
			let lastCategoryComp: Component;

			records.forEach((bookmark) => {
				if (bookmark.category.id != lastCategoryId || typeof (lastCategoryComp) == undefined) {
					lastCategoryComp = comp({
							cls: "vbox bookmark-column"
						},
						comp({tagName: "h3", text: bookmark.category.name})
					)

					lastCategoryId = bookmark.category.id;
					container.items.add(lastCategoryComp);
				}

				const bookmarkComp = comp({
						cls: "hbox bookmark-in-column",
						listeners: {
							beforerender: ({target}) => {
								target.el.addEventListener("click", ev => {
									ev.preventDefault();

									if (bookmark.openExtern) {
										window.open(bookmarkUrl(bookmark.content));
									} else {
										window.open(bookmarkUrl(bookmark.content), "_self");
									}

								})
							},
							render: ({target}) => {
								target.el.addEventListener("contextmenu", ev => {
									ev.preventDefault();

									const contextMenu = new BookmarkContextMenu(bookmark);

									contextMenu.showAt(ev);
								})
							}
						}
					},
					img({
						cls: "bookmark-logo",
						blobId: bookmark.logo
					}),
					comp({
						cls: "bookmark-name",
						tagName: "h4",
						text: bookmark.name
					})
				);

				lastCategoryComp.items.add(bookmarkComp);
			});

			this.items.add(container);
		});
	}
}