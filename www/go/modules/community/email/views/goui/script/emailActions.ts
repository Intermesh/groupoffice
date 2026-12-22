import {btn, Button, comp, Component, EntityID, t} from "@intermesh/goui";
import {Email, EmailLabel, emailDS, Mailbox, threadDS} from "./Index.js";

/**
 * The messages that an action on rows of the list applies to
 *
 * A row of a list grouped by conversation is the newest message of a thread: the action applies to the messages of
 * the thread in the mailbox of the list, like moving the whole conversation.
 *
 * @param rows The messages of the rows
 * @param mailboxId The mailbox of the list
 * @param collapseThreads Whether a row is a thread, see the user setting collapseThreads
 */
export async function emailsOfRows(rows: Email[], mailboxId: EntityID | undefined, collapseThreads: boolean): Promise<Email[]> {
	if (!collapseThreads || mailboxId === undefined) {
		return rows;
	}
	const threads = await Promise.all(rows.map(row => threadDS.single(row.threadId)));
	const ids = new Set<EntityID>();
	threads.forEach((thread, i) => (thread?.emailIds ?? [rows[i].id]).forEach(id => ids.add(id)));
	const emails = (await emailDS.get([...ids])).list;
	const inMailbox = emails.filter(e => e.mailboxIds[mailboxId]);
	// a row is always included, also when the index changed in the meantime
	for (const row of rows) {
		if (!inMailbox.some(e => e.id == row.id)) {
			inMailbox.push(row);
		}
	}
	return inMailbox;
}

/**
 * Set or remove a keyword, like $seen or $flagged, on messages
 */
export async function setKeyword(emails: Email[], keyword: string, value: boolean): Promise<void> {
	await Promise.all(emails
		.filter(e => !!e.keywords[keyword] !== value)
		.map(e => emailDS.update(e.id, {["keywords/" + keyword]: value ? true : null})));
}

/**
 * Move messages to a mailbox, out of all the mailboxes they're in
 */
export async function moveTo(emails: Email[], mailboxId: EntityID): Promise<void> {
	await Promise.all(emails
		.filter(e => !e.mailboxIds[mailboxId] || Object.keys(e.mailboxIds).length > 1)
		.map(e => emailDS.update(e.id, {mailboxIds: {[mailboxId]: true}})));
}

/**
 * Move messages to the trash of their account, or delete them for good when they're in the trash already or there is
 * no trash, after the user confirmed it
 *
 * @param emails The messages, of one account
 * @param mailboxes The mailboxes of the account, to find the trash
 * @return False when the user didn't confirm
 */
export async function deleteEmails(emails: Email[], mailboxes: Mailbox[]): Promise<boolean> {
	if (!emails.length) {
		return true;
	}
	const trash = mailboxes.find(m => m.role === "trash");
	const toTrash = trash ? emails.filter(e => !e.mailboxIds[trash.id]) : [];
	const forGood = emails.filter(e => !toTrash.includes(e));
	if (toTrash.length) {
		await moveTo(toTrash, trash!.id);
	}
	if (forGood.length) {
		return await emailDS.confirmDestroy(forGood.map(e => e.id)) !== false;
	}
	return true;
}

/**
 * Where "Move to spam" or "Not spam" moves messages: the spam mailbox, or the inbox for messages in the spam mailbox,
 * like the old module. Undefined when the account has no spam mailbox.
 *
 * @param emails The messages, of one account
 * @param mailboxes The mailboxes of the account
 */
export function spamTarget(emails: Email[], mailboxes: Mailbox[]): {mailbox: Mailbox, spam: boolean} | undefined {
	const junk = mailboxes.find(m => m.role === "junk");
	const inbox = mailboxes.find(m => m.role === "inbox");
	if (!junk || !inbox || !emails.length) {
		return undefined;
	}
	return emails.every(e => e.mailboxIds[junk.id]) ? {mailbox: inbox, spam: false} : {mailbox: junk, spam: true};
}

/**
 * A button that moves messages to the spam mailbox, or out of it to the inbox, see {@link spamTarget}
 */
export function spamButton(target: {mailbox: Mailbox, spam: boolean}, text: boolean, handler: () => void): Button {
	const label = target.spam ? t("Move to spam") : t("Not spam");
	return btn({
		icon: target.spam ? "report" : "report_off",
		...(text ? {text: label} : {title: label}),
		handler
	});
}

/**
 * The name of a mailbox with the names of its parents, eg. "Projects / 2026"
 *
 * @param mailbox The mailbox
 * @param mailboxes The mailboxes of its account
 */
export function mailboxPath(mailbox: Mailbox, mailboxes: Mailbox[]): string {
	const parent = mailbox.parentId ? mailboxes.find(m => m.id == mailbox.parentId) : undefined;
	return parent ? mailboxPath(parent, mailboxes) + " / " + mailboxName(mailbox) : mailboxName(mailbox);
}

/**
 * The names of the mailboxes with a role in the language of the user, like the old e-mail module shows them
 */
const ROLE_NAMES: Record<string, () => string> = {
	inbox: () => t("Inbox"),
	sent: () => t("Sent items"),
	drafts: () => t("Drafts"),
	trash: () => t("Trash"),
	junk: () => t("Spam")
};

/**
 * The name of a mailbox to show: translated for the inbox, sent items, drafts, trash and spam
 */
export function mailboxName(mailbox: Mailbox): string {
	const name = ROLE_NAMES[mailbox.role ?? ""];
	return name ? name() : mailbox.name;
}

/**
 * The colour of a label as a CSS colour, or undefined for a colour that isn't six hexadecimal digits
 */
export function labelColor(color: string | null | undefined): string | undefined {
	return color && /^[0-9a-f]{6}$/i.test(color) ? "#" + color : undefined;
}

/**
 * The labels that a message has, as chips in the colours of the labels
 *
 * @param labels The labels of the account
 * @param keywords The keywords of the message
 * @return Undefined when the message has none of the labels
 */
export function labelChips(labels: EmailLabel[], keywords: Record<string, boolean> | undefined): Component | undefined {
	const on = labels.filter(l => keywords?.[l.keyword]);
	if (!on.length) {
		return undefined;
	}
	return comp({cls: "email-labels"}, ...on.map(label => {
		const chip = comp({tagName: "span", cls: "email-label-chip", text: label.name});
		const color = labelColor(label.color);
		if (color) {
			// the colour comes from the data, it can't be a class
			chip.el.style.setProperty("--email-label-color", color);
		}
		return chip;
	}));
}

/**
 * An item of a menu for a label, in the colour of the label, with a check when it's on
 */
export function labelItem(label: EmailLabel, on: boolean, handler: () => void): Button {
	const button = btn({
		icon: on ? "check" : "label",
		cls: "email-label",
		text: label.name,
		handler
	});
	const color = labelColor(label.color);
	if (color) {
		// the colour comes from the data, it can't be a class
		button.el.style.setProperty("--email-label-color", color);
	}
	return button;
}
