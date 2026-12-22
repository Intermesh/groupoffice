import {EntityID} from "@intermesh/goui";

/**
 * What the message list shows: a mailbox, a search and the filters of the filter menu
 */
export interface ListState {
	/** The mailbox that the user opened */
	mailboxId?: EntityID,
	/** Its account */
	accountId?: EntityID,
	/** The text of the search field, or an address from "Messages from this sender" */
	search?: {text: string} | {from: string},
	/** Search all mailboxes of the account instead of the opened one */
	allMailboxes: boolean,
	/**
	 * The mail server of the account searches the bodies with a full-text index. Without one the bodies are only searched
	 * in one mailbox: in all of them the server would read every message.
	 */
	fullTextSearch?: boolean,
	/** A keyword of a label */
	label?: string,
	unread: boolean,
	flagged: boolean,
	hasAttachment: boolean
}

/**
 * The filters of the store of the list, by the key of {@link DataSourceStore.setFilter}
 *
 * The search text finds the subject and the addresses in the index, or the bodies, which the mail server searches in
 * one mailbox, or in all mailboxes of the account when it has a full-text index. With bodies false only the index is
 * searched, like after a body search failed.
 */
export function listFilters(state: ListState, bodies = true): Record<string, any> {
	const all = !!state.search && state.allMailboxes && state.accountId !== undefined;
	const scope = all ? {emailAccountId: state.accountId} : {inMailbox: state.mailboxId};

	let search: any = undefined;
	if (state.search && "from" in state.search) {
		search = {from: state.search.from};
	} else if (state.search) {
		const text = state.search.text;
		search = bodies && (!all || state.fullTextSearch) ? {operator: "OR", conditions: [{text}, {...scope, body: text}]} : {text};
	}

	return {
		mailbox: state.mailboxId === undefined ? undefined : scope,
		search,
		label: state.label ? {hasKeyword: state.label} : undefined,
		unread: state.unread ? {notKeyword: "$seen"} : undefined,
		flagged: state.flagged ? {hasKeyword: "$flagged"} : undefined,
		hasAttachment: state.hasAttachment ? {hasAttachment: true} : undefined
	};
}

