import {btn, checkbox, CheckboxField, comp, EntityID, fieldset, tbar, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {client} from "@intermesh/groupoffice-core";
import {EmailAccount, Mailbox, mailboxDS} from "./Index.js";
import {mailboxPath} from "./emailActions.js";

/**
 * Whether a mailbox shows in the tree: when it's subscribed, has a role like the inbox, or has a child that shows
 *
 * @param mailbox The mailbox
 * @param mailboxes The mailboxes of its account
 */
export function isShown(mailbox: Mailbox, mailboxes: Mailbox[]): boolean {
	return mailbox.isSubscribed || !!mailbox.role || mailboxes.some(m => m.parentId == mailbox.id && isShown(m, mailboxes));
}

/**
 * Change the subscriptions of mailboxes, and show the errors
 *
 * @param subscriptions isSubscribed by mailbox
 * @return Whether all changed
 */
export async function setSubscriptions(subscriptions: Record<EntityID, boolean>): Promise<boolean> {
	const update: Record<EntityID, {isSubscribed: boolean}> = {};
	for (const id in subscriptions) {
		update[id] = {isSubscribed: subscriptions[id]};
	}
	if (!Object.keys(update).length) {
		return true;
	}
	let ok = true;
	try {
		// the errors of each mailbox, which the data source doesn't give
		const result = await client.jmap("Mailbox/set", {update});
		const errors = Object.values(result.notUpdated ?? {}) as {type: string, description?: string}[];
		if (errors.length) {
			ok = false;
			void Window.error(errors.map(e => e.description ?? e.type).join("\n"));
		}
	} catch (e: any) {
		ok = false;
		void Window.error(e.description ?? e.message ?? e);
	}
	await mailboxDS.updateFromServer();
	return ok;
}

/**
 * The mailboxes of an account that the tree shows: the subscriptions on the mail server, for everyone who uses the
 * account. A mailbox with a role always shows.
 */
export class SubscriptionsWindow extends Window {
	private readonly fields: {mailbox: Mailbox, field: CheckboxField}[];

	constructor(account: EmailAccount, mailboxes: Mailbox[]) {
		super();
		this.title = t("Subscriptions") + ": " + account.username;
		this.width = 500;
		this.height = 600;
		this.modal = true;
		this.resizable = true;

		const sorted = mailboxes
			.map(mailbox => ({mailbox, path: mailboxPath(mailbox, mailboxes)}))
			.sort((a, b) => a.path.localeCompare(b.path));
		this.fields = sorted.map(({mailbox, path}) => ({
			mailbox,
			field: checkbox({
				label: path,
				value: mailbox.isSubscribed || !!mailbox.role,
				// it always shows
				disabled: !!mailbox.role
			})
		}));

		this.items.add(
			comp({cls: "vbox fit"},
				fieldset({flex: 1, cls: "flow scroll"},
					comp({tagName: "p", text: t("The tree shows the subscribed mailboxes. The subscriptions are on the mail server, for everyone who uses the account.")}),
					...this.fields.map(f => f.field)
				),
				tbar({cls: "border-top"},
					"->",
					btn({cls: "filled primary", text: t("Save"), handler: () => void this.save()})
				)
			)
		);
	}

	/**
	 * The subscriptions that the user changed
	 */
	public changes(): Record<EntityID, boolean> {
		const changes: Record<EntityID, boolean> = {};
		for (const {mailbox, field} of this.fields) {
			if (!mailbox.role && !!field.value !== mailbox.isSubscribed) {
				changes[mailbox.id] = !!field.value;
			}
		}
		return changes;
	}

	private async save() {
		this.mask();
		try {
			if (await setSubscriptions(this.changes())) {
				this.close();
			}
		} finally {
			this.unmask();
		}
	}
}

/**
 * Show the subscriptions of the mailboxes of an account
 */
export function showSubscriptions(account: EmailAccount, mailboxes: Mailbox[]) {
	new SubscriptionsWindow(account, mailboxes).show();
}
