import {main} from "@intermesh/groupoffice-core";
import {Mailbox, mailboxDS} from "./Index.js";

/**
 * The number of unread messages in the inboxes of the accounts the user sees, like the old module counted them
 */
export async function unreadInInboxes(): Promise<number> {
	return countUnread(await inboxes());
}

function countUnread(mailboxes: Mailbox[]): number {
	return mailboxes.reduce((total, mailbox) => total + (mailbox.unreadEmails ?? 0), 0);
}

async function inboxes(): Promise<Mailbox[]> {
	const ids = (await mailboxDS.query({filter: {role: "inbox"}} as any)).ids;
	return ids.length ? (await mailboxDS.get(ids)).list : [];
}

let timeout: ReturnType<typeof setTimeout> | undefined;

/**
 * Show the unread messages of the inboxes on the launcher and menu item of the panel, now and when a mailbox changes
 *
 * @param onInboxes Called with the inboxes after each count, like to notice new mail
 */
export function showUnreadBadge(panelId: string, onInboxes?: (inboxes: Mailbox[]) => void) {
	const update = async () => {
		try {
			const list = await inboxes();
			main.setPanelBadge(panelId, countUnread(list) || undefined);
			onInboxes?.(list);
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
