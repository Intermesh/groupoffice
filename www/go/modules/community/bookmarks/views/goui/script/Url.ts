/**
 * The address of a bookmark to open. Only web addresses are opened: a "javascript:" link would run in GroupOffice.
 * Bookmarks saved before this was checked on save may still hold one.
 */
export function bookmarkUrl(url: string | undefined): string {
	url = (url ?? "").trim();
	return /^https?:\/\//i.test(url) ? url : "about:blank";
}
