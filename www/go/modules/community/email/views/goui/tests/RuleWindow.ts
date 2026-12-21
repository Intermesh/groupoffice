import {expect} from "chai";
import {RuleWindow} from "../script/RuleWindow.js";
import {StructuredRule} from "../script/rules.js";

// jsdom-global leaves out the constructor that the select field uses
(globalThis as any).Option ??= (window as any).Option;

describe("RuleWindow", () => {
	const extensions = ["fileinto", "copy", "imap4flags", "reject", "body", "date", "relational"];

	/**
	 * Edit the rule and save it without changes
	 */
	async function roundTrip(rule: StructuredRule): Promise<StructuredRule> {
		let saved: StructuredRule | undefined;
		const w = new RuleWindow(["INBOX", "INBOX/Invoices", "Spam"], extensions, async r => {
			saved = r;
			return true;
		});
		w.render(document.body);
		w.load(rule);
		await (w as any).save();
		return saved!;
	}

	it("saves a rule as it was loaded", async () => {
		const rule: StructuredRule = {
			name: "Mixed", disabled: true, join: true,
			tests: [
				{test: "header", not: true, type: "contains", arg1: "Subject", arg2: "invoice"},
				{test: "size", not: false, type: "over", arg: "10M"},
				{test: "currentdate", not: false, type: "value-ge", part: "date", arg: "2027-01-01"},
				{test: "exists", not: false, arg: "X-Custom"},
				{test: "body", not: false, type: "matches", part: "text", arg: "*unsubscribe*"}
			],
			actions: [
				{type: "fileinto", target: "INBOX/Invoices"},
				{type: "redirect", copy: true, target: "a@example.com"},
				{type: "addflag", target: "\\Seen"},
				{type: "reject", target: "No thanks"},
				{type: "stop"}
			]
		};
		expect(await roundTrip(rule)).to.deep.equal(rule);
	});

	it("saves a rule for every message", async () => {
		const rule: StructuredRule = {name: "All", disabled: false, join: false, tests: [{test: "true", not: false}], actions: [{type: "keep"}]};
		expect(await roundTrip(rule)).to.deep.equal(rule);
	});
});
