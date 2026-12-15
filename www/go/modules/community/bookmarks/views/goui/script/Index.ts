import {client, JmapDataSource, main, modules} from "@intermesh/groupoffice-core";
import {BaseEntity, router, t} from "@intermesh/goui";
import {Main} from "./Main.js";
import {BookmarkIFrame} from "./BookmarkIFrame.js";

modules.register({
	package: "community",
	name: "bookmarks",
	panels: {
		bookmarks: {
			title: t("Bookmarks"),
			cmp: Main
		}
	},
	async init() {
		client.on("authenticated", async ({session}) => {
			if (!session.capabilities["go:community:bookmarks"]) {
				return;
			}

			const ids = (await bookmarkDS.query({
				filter: {behaveAsModule: true}
			})).ids;

			if (ids) {
				const bookmarkModules = await bookmarkDS.get(ids);

				const rules: string[] = [];

				bookmarkModules.list.forEach((b) => {
					const cls = "bookmark-launcher-" + b.id;
					if (b.logo) {
						rules.push(`.${cls} { background-image: url(${JSON.stringify(client.downloadUrl(b.logo))}); }`);
					}

					main.addPanel("community", "bookmarks", {
						// The id of the bookmark, so a name like "email" can't take over the panel of a module
						id: bookmarkPanelId(b),
						title: b.name,
						cls: b.logo ? cls : undefined,
						// Some sites don't allow to be shown in an iframe, then the launcher opens a new browser tab
						url: b.openExtern ? safeBookmarkUrl(b.content) : undefined,
						callback: () => {
							return new BookmarkIFrame(b);
						}
					});
				});

				if (rules.length) {
					const style = document.createElement("style");
					style.textContent = rules.join("\n");
					document.head.append(style);
				}
			}

		})
	},
	entities: ["Bookmark", "BookmarksCategory"]
});

export interface Bookmark extends BaseEntity {
	categoryId: string,
	createdBy: string,
	name: string,
	content: string,
	description: string,
	logo?: string,
	openExtern: boolean,
	behaveAsModule: boolean
}

/**
 * The id of the main panel of a bookmark that behaves as a module
 */
export function bookmarkPanelId(bookmark: Bookmark): string {
	return "bookmarks-" + bookmark.id;
}

/**
 * The URL of a bookmark when it's a web address, so a "javascript:" URL can't run
 */
export function safeBookmarkUrl(url: string): string | undefined {
	try {
		const u = new URL(url, window.location.href);
		return u.protocol === "http:" || u.protocol === "https:" ? u.href : undefined;
	} catch (e) {
		return undefined;
	}
}

/**
 * Open a bookmark in a new browser tab, or in its main panel when it behaves as a module without opening a new tab
 */
export function openBookmark(bookmark: Bookmark): void {
	const url = safeBookmarkUrl(bookmark.content);
	if (!url) {
		return;
	}

	if (bookmark.behaveAsModule && !bookmark.openExtern && main.hasPanel(bookmarkPanelId(bookmark))) {
		void router.goto(bookmarkPanelId(bookmark));
	} else {
		window.open(url, "_blank", "noopener");
	}
}

export interface BookmarksCategory extends BaseEntity {
	createdBy: string,
	name: string
}

export const bookmarkDS = new JmapDataSource<Bookmark>("Bookmark");
export const bookmarksCategoryDS = new JmapDataSource<BookmarksCategory>("BookmarksCategory");
