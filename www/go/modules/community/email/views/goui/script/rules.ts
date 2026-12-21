/**
 * The filter rules of an account, as SieveScript/getRules gives them, and the conditions and actions of the rule
 * editor, without the user interface so they can be tested on their own
 *
 * The editor offers what the editor of the old sieve module offers, so the rules of either open in both. A rule with
 * something else, like an address test or a vacation action, can't be edited, only switched on and off, moved and
 * deleted. A rule that the server keeps as Sieve text ("raw") is edited as text.
 */

export interface SieveTest {
	test: string,
	not: boolean,
	type?: string,
	[property: string]: any
}

export interface SieveAction {
	type: string,
	[property: string]: any
}

export interface StructuredRule {
	name: string | null,
	disabled: boolean,
	/** true when all tests must match (allof), false when one is enough (anyof) */
	join: boolean,
	tests: SieveTest[],
	actions: SieveAction[]
}

export interface RawRule {
	name: string | null,
	/** The Sieve of a rule that the editor can't show */
	raw: string
}

export type SieveRule = StructuredRule | RawRule;

export function isRaw(rule: SieveRule): rule is RawRule {
	return "raw" in rule;
}

/**
 * The header fields that the editor offers by name, like the old module
 */
export const HEADER_FIELDS = ["Subject", "From", "To", "Cc", "X-Spam-Flag", "List-Unsubscribe"];

/**
 * A condition in the editor
 *
 * field: a name of {@link HEADER_FIELDS}, "header" for another header in "header", "size", "body", "currentdate" or
 * "all" for every message.
 *
 * op: for headers contains, notcontains, is, notis, matches, notmatches, exists and notexists; for the body the
 * contains and matches ones; for the size over and under; for the date value-le (before), is and value-ge (after).
 */
export interface Condition {
	field: string,
	header: string,
	op: string,
	value: string
}

/**
 * An action in the editor
 *
 * type: fileinto, copyto, redirect, redirectcopy, seen, flagged, reject, discard, keep or stop. target is the mailbox
 * (its IMAP name), the address or the reason of a reject.
 */
export interface Action {
	type: string,
	target: string
}

const MATCH_TYPES = ["contains", "is", "matches"];

/**
 * The single string of a value that may be a list of one
 */
function single(value: unknown): string | undefined {
	if (Array.isArray(value)) {
		return value.length === 1 && typeof value[0] === "string" ? value[0] : undefined;
	}
	return typeof value === "string" ? value : undefined;
}

/**
 * Whether the test has no other properties than these
 */
function only(test: Record<string, any>, properties: string[]): boolean {
	return Object.keys(test).every(key => properties.includes(key));
}

function headerField(name: string): Pick<Condition, "field" | "header"> {
	const preset = HEADER_FIELDS.find(f => f.toLowerCase() === name.toLowerCase());
	return preset ? {field: preset, header: ""} : {field: "header", header: name};
}

/**
 * The condition of a test, or undefined when the editor can't show it
 */
export function toCondition(test: SieveTest): Condition | undefined {
	const not = test.not ? "not" : "";
	switch (test.test) {
		case "true":
			return test.not ? undefined : {field: "all", header: "", op: "", value: ""};

		case "header": {
			const name = single(test.arg1), value = single(test.arg2);
			const type = test.type ?? "is";
			if (!only(test, ["test", "not", "type", "arg1", "arg2"]) || name === undefined || value === undefined || !MATCH_TYPES.includes(type)) {
				return undefined;
			}
			return {...headerField(name), op: not + type, value};
		}

		case "exists": {
			const name = single(test.arg);
			if (!only(test, ["test", "not", "arg"]) || name === undefined) {
				return undefined;
			}
			return {...headerField(name), op: not + "exists", value: ""};
		}

		case "size":
			if (!only(test, ["test", "not", "type", "arg"]) || test.not) {
				return undefined;
			}
			return {field: "size", header: "", op: test.type!, value: String(test.arg)};

		case "body": {
			const value = single(test.arg);
			const type = test.type ?? "is";
			if (!only(test, ["test", "not", "type", "arg", "part"]) || value === undefined || !["contains", "matches"].includes(type)
				|| (test.part !== undefined && test.part !== "text")) {
				return undefined;
			}
			return {field: "body", header: "", op: not + type, value};
		}

		case "currentdate": {
			const value = single(test.arg);
			if (!only(test, ["test", "not", "type", "arg", "part"]) || test.not || test.part !== "date" || value === undefined
				|| !["value-le", "is", "value-ge"].includes(test.type ?? "is")) {
				return undefined;
			}
			return {field: "currentdate", header: "", op: test.type ?? "is", value};
		}
	}
	return undefined;
}

/**
 * The test of a condition
 */
export function toTest(condition: Condition): SieveTest {
	const not = condition.op.startsWith("not");
	const op = not ? condition.op.substring(3) : condition.op;
	switch (condition.field) {
		case "all":
			return {test: "true", not: false};
		case "size":
			return {test: "size", not: false, type: condition.op, arg: condition.value.trim().toUpperCase()};
		case "body":
			// the old module adds :text too
			return {test: "body", not, type: op, part: "text", arg: condition.value};
		case "currentdate":
			return {test: "currentdate", not: false, type: condition.op, part: "date", arg: condition.value};
	}
	const name = condition.field === "header" ? condition.header.trim() : condition.field;
	if (op === "exists") {
		return {test: "exists", not, arg: name};
	}
	return {test: "header", not, type: op, arg1: name, arg2: condition.value};
}

/**
 * The action in the editor, or undefined when the editor can't show it
 */
export function toAction(action: SieveAction): Action | undefined {
	switch (action.type) {
		case "fileinto":
		case "redirect":
			if (!only(action, ["type", "target", "copy"]) || typeof action.target !== "string") {
				return undefined;
			}
			return {type: action.copy ? (action.type === "fileinto" ? "copyto" : "redirectcopy") : action.type, target: action.target};
		case "addflag":
		case "setflag": {
			// for a new message, adding the flag and setting it come to the same
			const flag = single(action.target);
			if (!only(action, ["type", "target"]) || (flag !== "\\Seen" && flag !== "\\Flagged")) {
				return undefined;
			}
			return {type: flag === "\\Seen" ? "seen" : "flagged", target: ""};
		}
		case "reject":
			return only(action, ["type", "target"]) && typeof action.target === "string" ? {type: "reject", target: action.target} : undefined;
		case "discard":
		case "keep":
		case "stop":
			return only(action, ["type"]) ? {type: action.type, target: ""} : undefined;
	}
	return undefined;
}

/**
 * The Sieve action of an action in the editor
 */
export function toSieveAction(action: Action): SieveAction {
	switch (action.type) {
		case "copyto":
			return {type: "fileinto", copy: true, target: action.target};
		case "redirectcopy":
			return {type: "redirect", copy: true, target: action.target.trim()};
		case "redirect":
			return {type: "redirect", target: action.target.trim()};
		case "seen":
			return {type: "addflag", target: "\\Seen"};
		case "flagged":
			return {type: "addflag", target: "\\Flagged"};
		case "fileinto":
		case "reject":
			return {type: action.type, target: action.target};
	}
	return {type: action.type};
}

/**
 * Whether the rule editor can show the rule
 */
export function isEditable(rule: SieveRule): rule is StructuredRule {
	return !isRaw(rule)
		&& rule.tests.every(test => toCondition(test) !== undefined)
		&& rule.actions.every(action => toAction(action) !== undefined);
}

/**
 * The conditions of a rule; a rule without tests applies to every message
 */
export function conditions(rule: StructuredRule): Condition[] {
	const list = rule.tests.map(test => toCondition(test)!);
	return list.length ? list : [{field: "all", header: "", op: "", value: ""}];
}

/**
 * The rule with these values of the editor
 */
export function ruleFromEditor(name: string, enabled: boolean, all: boolean, conditionList: Condition[], actionList: Action[]): StructuredRule {
	let tests = conditionList.map(toTest);
	// "every message" next to other conditions adds nothing
	if (tests.length > 1) {
		tests = tests.filter(test => test.test !== "true");
	}
	if (!tests.length) {
		tests = [{test: "true", not: false}];
	}
	return {
		name,
		disabled: !enabled,
		join: all && tests.length > 1,
		tests,
		actions: actionList.map(toSieveAction)
	};
}

/**
 * The rule switched on or off. A rule without tests gets the test "true", as only a rule with tests can be off.
 */
export function withEnabled(rule: SieveRule, enabled: boolean): SieveRule {
	if (isRaw(rule)) {
		return rule;
	}
	return {...rule, disabled: !enabled, tests: rule.tests.length ? rule.tests : [{test: "true", not: false}]};
}

/**
 * Whether the rule is on: a raw rule is on unless it starts with "if false #", as the old module disables a rule
 */
export function isEnabled(rule: SieveRule): boolean {
	return isRaw(rule) ? !/^if\s+false\s*#/i.test(rule.raw) : !rule.disabled;
}

/**
 * The rule of the automatic reply, which has its own window, see VacationRule on the server
 */
export const VACATION_RULE = "Out of office";

function pad(n: number): string {
	return String(n).padStart(2, "0");
}

/**
 * The day (Y-m-d) in the time zone of the browser of a UTCDate of the server, which gives the start or the end of the
 * day in the time zone of the user
 */
export function utcToDay(utc: string | null | undefined): string | undefined {
	if (!utc) {
		return undefined;
	}
	const date = new Date(utc);
	return date.getFullYear() + "-" + pad(date.getMonth() + 1) + "-" + pad(date.getDate());
}

/**
 * The UTCDate of the start or the end of a day (Y-m-d) in the time zone of the browser, or null for no day
 */
export function dayToUtc(day: string | null | undefined, endOfDay: boolean): string | null {
	const match = day ? /^(\d{4})-(\d{2})-(\d{2})/.exec(day) : null;
	if (!match) {
		return null;
	}
	const date = endOfDay
		? new Date(+match[1], +match[2] - 1, +match[3], 23, 59, 59)
		: new Date(+match[1], +match[2] - 1, +match[3]);
	return date.toISOString().replace(/\.\d{3}Z$/, "Z");
}
