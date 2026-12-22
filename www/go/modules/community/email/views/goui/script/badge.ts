import {main} from "@intermesh/groupoffice-core";
import {mailboxDS} from "./Index.js";

/**
 * The number of unread messages in the inboxes of the accounts the user sees, like the old module counted them
 */
export async function unreadInInboxes(): Promise<number> {
	const ids = (await mailboxDS.query({filter: {role: "inbox"}} as any)).ids;
	if (!ids.length) {
		return 0;
	}
	return (await mailboxDS.get(ids)).list.reduce((total, mailbox) => total + (mailbox.unreadEmails ?? 0), 0);
}

let timeout: ReturnType<typeof setTimeout> | undefined;

/**
 * Show the unread messages of the inboxes on the launcher and menu item of the panel, now and when a mailbox changes
 */
export function showUnreadBadge(panelId: string) {
	const update = async () => {
		try {
			main.setPanelBadge(panelId, (await unreadInInboxes()) || undefined);
		} catch (e) {
			// like when the mail server can't be reached: the badge keeps its count
			console.warn("The unread messages could not be counted", e);
		}
	};
	// a change of messages changes several mailboxes at once
	mailboxDS.on("change", () => {
		clearTimeout(timeout);
		timeout = setTimeout(() => void update(), 500);
	});
	return update();
}
