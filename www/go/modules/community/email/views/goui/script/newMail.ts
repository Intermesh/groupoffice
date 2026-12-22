import {EntityID, Notifier, router} from "@intermesh/goui";
import {t} from "./translate.js";
import {client, main, modules} from "@intermesh/groupoffice-core";
import type {EmailAddress, Mailbox} from "./Index.js";
import {formatNames} from "./Index.js";

/**
 * A message that arrived in an inbox, as {@link NewMailWatcher} finds it
 */
export interface NewEmail {
	id: EntityID,
	from: EmailAddress[] | null,
	subject: string | null,
	receivedAt: string
}

/**
 * The most messages that one check looks up: the notification shows the newest and counts the others
 */
const MAX_NEW = 10;

/**
 * Notices new mail in the inboxes: when an inbox has more unread messages than at the last check, it looks up the
 * unread messages that arrived since, and tells {@link onNew} about the ones it didn't tell about before. The first
 * check only counts, so the mail that was there before isn't news.
 */
export class NewMailWatcher {
	/** The unread messages by inbox at the last check, undefined before the first */
	private unread?: Record<string, number>;
	/** Messages that arrived at this time or later are new */
	private since = new Date().toISOString();
	private readonly told = new Set<EntityID>();

	/**
	 * @param onNew Called with the new messages, newest first
	 * @param find Finds the unread messages of an inbox that arrived at a time or later, newest first
	 */
	constructor(
		private readonly onNew: (emails: NewEmail[]) => void,
		private readonly find: (mailboxId: EntityID, since: string) => Promise<NewEmail[]> = findUnread
	) {
	}

	/**
	 * Check the inboxes after their counts changed
	 */
	public async check(inboxes: Pick<Mailbox, "id" | "unreadEmails">[]) {
		const previous = this.unread;
		this.unread = Object.fromEntries(inboxes.map(m => [m.id, m.unreadEmails ?? 0]));
		if (!previous) {
			return;
		}
		// an inbox that wasn't there, like of an account that was just added, has no news
		const grown = inboxes.filter(m => m.id in previous && (m.unreadEmails ?? 0) > previous[m.id]);
		if (!grown.length) {
			return;
		}

		const since = this.since;
		const found = (await Promise.all(grown.map(m => this.find(m.id, since)))).flat();
		const emails = found.filter(e => !this.told.has(e.id))
			.sort((a, b) => b.receivedAt.localeCompare(a.receivedAt));
		for (const email of found) {
			this.told.add(email.id);
			if (email.receivedAt > this.since) {
				this.since = email.receivedAt;
			}
		}
		// the "after" filter includes the time itself, so the last ones are found again: only those are kept
		if (this.told.size > 200) {
			for (const id of [...this.told].slice(0, this.told.size - MAX_NEW)) {
				this.told.delete(id);
			}
		}
		if (emails.length) {
			this.onNew(emails);
		}
	}
}

async function findUnread(mailboxId: EntityID, since: string): Promise<NewEmail[]> {
	const response = await client.jmap("Email/query", {
		filter: {inMailbox: mailboxId, notKeyword: "$seen", after: since},
		sort: [{property: "receivedAt", isAscending: false}],
		limit: MAX_NEW
	});
	if (!response.ids.length) {
		return [];
	}
	return (await client.jmap("Email/get", {ids: response.ids, properties: ["from", "subject", "receivedAt"]})).list;
}

/**
 * Whether the user uses this module: they chose it, or don't have the old e-mail module. Only then the server syncs their
 * accounts, see SyncedAccounts in PHP.
 */
export function usesModule(): boolean {
	return (client.user as any).mailSettings?.mailClient === "email" || !modules.isAvailable("legacy", "email");
}

/**
 * The sound of new mail, which the user can mute, and a notification when the user chose it in the settings
 */
export function alertNewMail(emails: NewEmail[]) {
	// otherwise the old module tells, so it isn't told twice
	if (!usesModule()) {
		return;
	}
	main.notifier.playSound("email");
	if (!(client.user as any).mailSettings?.notifyNewMail) {
		return;
	}
	const newest = emails[0];
	const single = emails.length === 1;
	Notifier.notify({
		category: "message",
		variant: "info",
		// a newer notification replaces the one before
		tag: "email-new-mail",
		icon: {name: "mail"},
		title: single ? formatNames(newest.from) || t("New mail") : t("{count} new messages").replace("{count}", String(emails.length)),
		text: single ? newest.subject || t("No subject") : emails.slice(0, 3)
			.map(e => (formatNames(e.from) || t("Unknown sender")) + ": " + (e.subject || t("No subject"))).join("\n"),
		onClick: () => void router.goto(single ? "mail/email/" + newest.id : "mail")
	});
}
