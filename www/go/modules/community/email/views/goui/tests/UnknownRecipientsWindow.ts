import {expect} from "chai";
import {Button} from "@intermesh/goui";
import {addressMenuServices} from "@intermesh/groupoffice-core";
import {offerUnknownRecipients, unknownRecipientServices, UnknownRecipientsWindow} from "../script/UnknownRecipientsWindow.js";

describe("UnknownRecipientsWindow", () => {
	const saved: Record<string, any> = {};
	let ask: boolean;
	let hasAddressBook: boolean;
	let asked: string[][];
	let calls: any[];
	let shown: UnknownRecipientsWindow[];

	beforeEach(() => {
		ask = true;
		hasAddressBook = true;
		asked = [];
		calls = [];
		shown = [];
		Object.assign(saved, {...unknownRecipientServices, addressBook: addressMenuServices.addressBook, show: UnknownRecipientsWindow.prototype.show});
		Object.assign(unknownRecipientServices, {
			ask: () => ask,
			hasAddressBook: async () => hasAddressBook,
			knownAddresses: async (emails: string[]) => {
				asked.push(emails);
				return new Set(["known@example.com"]);
			},
			neverAsk: async () => calls.push(["neverAsk"])
		});
		addressMenuServices.addressBook = () => ({
			createContact: (name: string, email: string) => calls.push(["create", name, email]),
			selectContact: async (query: string) => (calls.push(["select", query]), "7"),
			addEmailToContact: async (id: string, email: string) => void calls.push(["add", id, email])
		});
		// jsdom can't place a window
		UnknownRecipientsWindow.prototype.show = function (this: UnknownRecipientsWindow) {
			shown.push(this);
			return true;
		} as any;
	});

	afterEach(() => {
		const {addressBook, show, ...services} = saved;
		Object.assign(unknownRecipientServices, services);
		addressMenuServices.addressBook = addressBook;
		UnknownRecipientsWindow.prototype.show = show;
	});

	const rows = (win: UnknownRecipientsWindow) => (win.items.get(1) as any).items.getArray();

	it("Offers the recipients that no contact has, once each, without the user's own addresses", async () => {
		const win = await offerUnknownRecipients([
			{name: "Known", email: "Known@example.com"},
			{name: "Piet", email: "piet@example.com"},
			{name: null, email: "PIET@example.com"},
			{name: null, email: "me@example.com"},
			{name: null, email: "info@example.com"}
		], ["Me@example.com"]);

		expect(asked).to.deep.equal([["known@example.com", "piet@example.com", "info@example.com"]]);
		expect(shown).to.deep.equal([win]);
		expect(rows(win!).map((r: any) => [r.items.get(0).items.get(0).text, r.items.get(0).items.get(1).text]))
			.to.deep.equal([["Piet", "piet@example.com"], ["info@example.com", ""]]);
	});

	it("Creates a contact or adds the address to one", async () => {
		const win = (await offerUnknownRecipients([{name: " Piet ", email: "piet@example.com"}]))!;
		const [create, add] = rows(win)[0].items.getArray().filter((i: any) => i instanceof Button) as Button[];
		// not rendered, so not clicked
		create.handler!(create);
		await add.handler!(add);
		expect(calls).to.deep.equal([["create", "Piet", "piet@example.com"], ["select", "Piet"], ["add", "7", "piet@example.com"]]);
	});

	it("Shows nothing when all are known, without the address book, or when the user doesn't want it", async () => {
		expect(await offerUnknownRecipients([{name: null, email: "known@example.com"}])).to.equal(undefined);
		hasAddressBook = false;
		expect(await offerUnknownRecipients([{name: null, email: "piet@example.com"}])).to.equal(undefined);
		hasAddressBook = true;
		ask = false;
		expect(await offerUnknownRecipients([{name: null, email: "piet@example.com"}])).to.equal(undefined);
		expect(asked).to.have.length(1);
		expect(shown).to.have.length(0);
	});

	it("Doesn't ask again when the box is ticked", async () => {
		const win = (await offerUnknownRecipients([{name: null, email: "piet@example.com"}]))!;
		(win as any).neverAskField.value = true;
		win.fire("close", {byUser: true} as any);
		expect(calls).to.deep.equal([["neverAsk"]]);
	});
});
