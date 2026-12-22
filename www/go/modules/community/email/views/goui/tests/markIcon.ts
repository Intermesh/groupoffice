import {expect} from "chai";
import {markIcon} from "../script/EmailGrid.js";

describe("markIcon", () => {
	it("Shows a dot for an unread message, also when it was answered", () => {
		expect(markIcon({keywords: {"$answered": true}})).to.contain("email-unread-dot");
	});

	it("Shows whether a read message was answered or forwarded", () => {
		expect(markIcon({keywords: {"$seen": true, "$answered": true}})).to.contain(">reply<");
		expect(markIcon({keywords: {"$seen": true, "$forwarded": true}})).to.contain(">forward<");
		expect(markIcon({keywords: {"$seen": true, "$answered": true, "$forwarded": true}})).to.contain("Answered and forwarded");
	});

	it("Shows nothing for a read message", () => {
		expect(markIcon({keywords: {"$seen": true, "$flagged": true}})).to.equal("");
	});
});
