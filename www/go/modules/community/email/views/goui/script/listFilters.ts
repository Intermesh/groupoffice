import {EntityID} from "@intermesh/goui";

/**
 * What the message list shows: a mailbox, a search and the filters of the filter menu
 */
export interface ListState {
	/** The mailbox that the user opened */
	mailboxId?: EntityID,
	/** Its account */
	accountId?: EntityID,
	/** The text of the search field, an address from "Messages from this sender" or the advanced search */
	search?: {text: string} | {from: string} | {advanced: AdvancedSearch},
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
 * The fields of the advanced search, which all have to match. An empty or undefined field matches every message.
 */
export interface AdvancedSearch {
	subject?: string,
	from?: string,
	to?: string,
	cc?: string,
	/** Searched by the mail server, see {@link listFilters} */
	body?: string,
	/** Received from this UTCDate */
	after?: string,
	/** Received before this UTCDate */
	before?: string,
	/** True for read messages, false for unread ones */
	seen?: boolean,
	flagged?: boolean,
	answered?: boolean,
	/** A keyword of a label */
	label?: string,
	hasAttachment?: boolean
}

/**
 * The conditions of Email/query for an advanced search, undefined when it has none
 *
 * @param scope The mailbox or the account of the body search, see {@link listFilters}
 * @param bodies Whether the mail server searches the bodies
 */
export function advancedConditions(search: AdvancedSearch, scope: Record<string, any>, bodies: boolean): Record<string, any> | undefined {
	const conditions: Record<string, any>[] = [];
	for (const key of ["subject", "from", "to", "cc"] as const) {
		const value = search[key]?.trim();
		if (value) {
			conditions.push({[key]: value});
		}
	}
	const body = search.body?.trim();
	if (body && bodies) {
		conditions.push({...scope, body});
	}
	if (search.after) {
		conditions.push({after: search.after});
	}
	if (search.before) {
		conditions.push({before: search.before});
	}
	const keyword = (name: string, value: boolean | undefined) => {
		if (value !== undefined) {
			conditions.push(value ? {hasKeyword: name} : {notKeyword: name});
		}
	};
	keyword("$seen", search.seen);
	keyword("$flagged", search.flagged);
	keyword("$answered", search.answered);
	if (search.label) {
		conditions.push({hasKeyword: search.label});
	}
	if (search.hasAttachment) {
		conditions.push({hasAttachment: true});
	}
	switch (conditions.length) {
		case 0:
			return undefined;
		case 1:
			return conditions[0];
		default:
			return {operator: "AND", conditions};
	}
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
	const bodiesHere = bodies && (!all || !!state.fullTextSearch);
	if (state.search && "advanced" in state.search) {
		search = advancedConditions(state.search.advanced, scope, bodiesHere);
	} else if (state.search && "from" in state.search) {
		search = {from: state.search.from};
	} else if (state.search) {
		const text = state.search.text;
		search = bodiesHere ? {operator: "OR", conditions: [{text}, {...scope, body: text}]} : {text};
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

