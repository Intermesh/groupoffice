import {expect} from "chai";
import {
	Action,
	Condition,
	conditions,
	isEditable,
	isEnabled,
	ruleFromEditor,
	SieveAction,
	SieveTest,
	toAction,
	toCondition,
	toSieveAction,
	toTest,
	withEnabled
} from "../script/rules.js";

describe("rules", () => {

	describe("conditions", () => {
		// what the editor of the old sieve module writes, see CriteriumCreatorDialog.js
		const cases: [string, SieveTest, Condition][] = [
			["subject contains", {test: "header", not: false, type: "contains", arg1: "Subject", arg2: "invoice"}, {field: "Subject", header: "", op: "contains", value: "invoice"}],
			["from is not", {test: "header", not: true, type: "is", arg1: "From", arg2: "a@example.com"}, {field: "From", header: "", op: "notis", value: "a@example.com"}],
			["custom header matches", {test: "header", not: false, type: "matches", arg1: "X-Mailer", arg2: "*Outlook*"}, {field: "header", header: "X-Mailer", op: "matches", value: "*Outlook*"}],
			["header exists", {test: "exists", not: false, arg: "List-Unsubscribe"}, {field: "List-Unsubscribe", header: "", op: "exists", value: ""}],
			["custom header doesn't exist", {test: "exists", not: true, arg: "X-Seen"}, {field: "header", header: "X-Seen", op: "notexists", value: ""}],
			["size", {test: "size", not: false, type: "over", arg: "10M"}, {field: "size", header: "", op: "over", value: "10M"}],
			["body", {test: "body", not: true, type: "contains", part: "text", arg: "unsubscribe"}, {field: "body", header: "", op: "notcontains", value: "unsubscribe"}],
			["date", {test: "currentdate", not: false, type: "value-ge", part: "date", arg: "2027-01-01"}, {field: "currentdate", header: "", op: "value-ge", value: "2027-01-01"}],
			["every message", {test: "true", not: false}, {field: "all", header: "", op: "", value: ""}],
		];

		for (const [name, test, condition] of cases) {
			it(name, () => {
				expect(toCondition(test)).to.deep.equal(condition);
				expect(toTest(condition)).to.deep.equal(test);
			});
		}

		it("knows the header fields by name in any case", () => {
			expect(toCondition({test: "header", not: false, type: "contains", arg1: "subject", arg2: "x"})!.field).to.equal("Subject");
			expect(toCondition({test: "header", not: false, type: "contains", arg1: ["X-Spam-Flag"], arg2: ["YES"]})).to.deep.equal({field: "X-Spam-Flag", header: "", op: "contains", value: "YES"});
		});

		it("leaves out what it can't show", () => {
			const others: SieveTest[] = [
				{test: "address", not: false, type: "is", part: "domain", arg1: "From", arg2: "example.com"},
				{test: "header", not: false, type: "contains", arg1: ["To", "Cc"], arg2: "me"},
				{test: "header", not: false, type: "regex", arg1: "Subject", arg2: "a.*"},
				{test: "header", not: false, type: "contains", comparator: "i;octet", arg1: "Subject", arg2: "x"},
				{test: "size", not: true, type: "over", arg: "1M"},
				{test: "currentdate", not: false, type: "value-ge", part: "date", zone: "+0100", arg: "2027-01-01"},
				{test: "true", not: true},
				{test: "envelope", not: false, type: "is", arg1: "to", arg2: "x"},
			];
			for (const test of others) {
				expect(toCondition(test), JSON.stringify(test)).to.equal(undefined);
			}
		});
	});

	describe("actions", () => {
		const cases: [SieveAction, Action][] = [
			[{type: "fileinto", target: "INBOX/Invoices"}, {type: "fileinto", target: "INBOX/Invoices"}],
			[{type: "fileinto", copy: true, target: "Archive"}, {type: "copyto", target: "Archive"}],
			[{type: "redirect", target: "a@example.com"}, {type: "redirect", target: "a@example.com"}],
			[{type: "redirect", copy: true, target: "a@example.com"}, {type: "redirectcopy", target: "a@example.com"}],
			[{type: "addflag", target: "\\Seen"}, {type: "seen", target: ""}],
			[{type: "addflag", target: "\\Flagged"}, {type: "flagged", target: ""}],
			[{type: "reject", target: "No thanks"}, {type: "reject", target: "No thanks"}],
			[{type: "discard"}, {type: "discard", target: ""}],
			[{type: "stop"}, {type: "stop", target: ""}],
		];
		for (const [sieve, action] of cases) {
			it(sieve.type + " " + action.type, () => {
				expect(toAction(sieve)).to.deep.equal(action);
				expect(toSieveAction(action)).to.deep.equal(sieve);
			});
		}

		it("reads setflag as marking", () => {
			expect(toAction({type: "setflag", target: "\\Seen"})).to.deep.equal({type: "seen", target: ""});
		});

		it("leaves out what it can't show", () => {
			expect(toAction({type: "vacation", reason: "Away"})).to.equal(undefined);
			expect(toAction({type: "fileinto", create: true, target: "x"})).to.equal(undefined);
			expect(toAction({type: "addflag", target: ["\\Seen", "\\Flagged"]})).to.equal(undefined);
			expect(toAction({type: "include", target: "x"})).to.equal(undefined);
		});
	});

	describe("rules", () => {
		const spam = {
			name: "Spam", disabled: false, join: false,
			tests: [{test: "header", not: false, type: "contains", arg1: "X-Spam-Flag", arg2: "YES"}],
			actions: [{type: "setflag", target: "\\Seen"}, {type: "fileinto", target: "Spam"}, {type: "stop"}]
		};

		it("can edit the rules of the old module, not the automatic reply or raw ones", () => {
			expect(isEditable(spam)).to.equal(true);
			expect(isEditable({...spam, actions: [{type: "vacation", reason: "x"}]})).to.equal(false);
			expect(isEditable({name: "Odd", raw: "if true { addheader \"X\" \"y\"; }"})).to.equal(false);
		});

		it("builds a rule from the editor", () => {
			const rule = ruleFromEditor("Big", true, true,
				[{field: "size", header: "", op: "over", value: " 5m "}, {field: "all", header: "", op: "", value: ""}],
				[{type: "copyto", target: "Big"}, {type: "stop", target: ""}]);
			expect(rule).to.deep.equal({
				name: "Big", disabled: false, join: false,
				tests: [{test: "size", not: false, type: "over", arg: "5M"}],
				actions: [{type: "fileinto", copy: true, target: "Big"}, {type: "stop"}]
			});

			expect(ruleFromEditor("All", false, false, [], [{type: "keep", target: ""}]).tests).to.deep.equal([{test: "true", not: false}]);
		});

		it("gives a rule without tests a condition for every message", () => {
			expect(conditions({name: null, disabled: false, join: false, tests: [], actions: [{type: "keep"}]}))
				.to.deep.equal([{field: "all", header: "", op: "", value: ""}]);
		});

		it("switches rules on and off", () => {
			const off = withEnabled({name: null, disabled: false, join: false, tests: [], actions: [{type: "keep"}]}, false);
			expect(off).to.deep.equal({name: null, disabled: true, join: false, tests: [{test: "true", not: false}], actions: [{type: "keep"}]});
			expect(isEnabled(off)).to.equal(false);
			expect(isEnabled({name: "x", raw: "if false # true\n{\n\tkeep;\n}"})).to.equal(false);
			expect(isEnabled({name: "x", raw: "if true { keep; }"})).to.equal(true);
		});
	});
});
