import {btn, Button, comp, Component, form, Form, tbar, textarea, textfield, Window} from "@intermesh/goui";
import {t} from "./translate.js";
import {client} from "@intermesh/groupoffice-core";
import {EmailAccount, Identity, identityDS} from "./Index.js";

/**
 * The identities of an account: the addresses and names it sends from, with their signatures. The default one comes
 * first and can't be deleted.
 *
 * Adding and deleting identities and changing their addresses needs EmailAccount.mayChangeIdentities; the name and
 * signature need write permission on the account.
 */
export class IdentitiesPanel extends Component {
	private readonly list: Component;
	private readonly addButton: Button;
	private mayChange = false;

	constructor(private readonly account: EmailAccount) {
		super();
		this.title = t("Identities");
		this.cls = "vbox fit";

		this.items.add(
			tbar({},
				comp({tagName: "p", flex: 1, text: t("The addresses and names this account sends from.")}),
				this.addButton = btn({icon: "add", text: t("Add identity"), hidden: true, handler: () => this.edit(undefined)})
			),
			this.list = comp({flex: 1, cls: "scroll email-identities"})
		);

		// changed here, in the composer or in another tab
		const onChange = () => void this.load();
		identityDS.on("change", onChange);
		this.on("remove", () => identityDS.un("change", onChange));
	}

	/**
	 * Read the identities and whether the user may add and delete them
	 */
	public async load() {
		try {
			// from the server: a cached account may be older than the property, which depends on the configuration too
			const account = await client.jmap("EmailAccount/get", {ids: [this.account.id], properties: ["mayChangeIdentities"]});
			this.mayChange = !!account.list[0]?.mayChangeIdentities;
			this.addButton.hidden = !this.mayChange;

			const ids = (await identityDS.query({filter: {emailAccountId: this.account.id}} as any)).ids;
			const identities = (await identityDS.get(ids)).list
				.sort((a, b) => Number(b.isDefault) - Number(a.isDefault) || a.email.localeCompare(b.email));
			this.list.items.replace(...identities.map(identity => this.row(identity)));
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		}
	}

	private row(identity: Identity): Component {
		return comp({cls: "hbox gap email-identity", listeners: {render: ({target}) => target.el.addEventListener("click", () => this.edit(identity))}},
			comp({flex: 1},
				comp({tagName: "h3", text: identity.name || identity.email}),
				comp({tagName: "h4", text: identity.email})
			),
			identity.isDefault ? comp({cls: "email-identity-default", text: t("Default")}) : comp(),
			btn({
				icon: "delete",
				title: t("Delete"),
				hidden: !identity.mayDelete,
				handler: (_btn, ev) => {
					// not the click of the row
					ev?.stopPropagation();
					void this.delete(identity);
				}
			})
		);
	}

	private edit(identity: Identity | undefined) {
		const win = new IdentityWindow(this.account, identity, this.mayChange);
		win.show();
	}

	private async delete(identity: Identity) {
		if (!await Window.confirm(t("Delete the identity {email}?").replace("{email}", identity.email))) {
			return;
		}
		try {
			await identityDS.destroy(identity.id);
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		}
	}
}

/**
 * The name, address and signature of an identity, or a new identity of an account
 */
export class IdentityWindow extends Window {
	public readonly form: Form;

	/**
	 * @param mayChangeAddress Whether the user may change the address, see EmailAccount.mayChangeIdentities
	 */
	constructor(private readonly account: EmailAccount, private readonly identity: Identity | undefined, mayChangeAddress: boolean) {
		super();
		this.title = identity ? t("Identity") + ": " + identity.email : t("Add identity");
		this.width = 560;
		this.modal = true;
		this.resizable = true;

		this.items.add(
			this.form = form({
					cls: "vbox fit",
					handler: () => this.save()
				},
				comp({flex: 1, cls: "flow scroll pad"},
					textfield({name: "name", label: t("Name"), required: true}),
					textfield({name: "email", type: "email", label: t("E-mail"), required: true, readOnly: !mayChangeAddress}),
					textarea({name: "textSignature", label: t("Signature"), autoHeight: true, cls: "email-identity-signature"})
				),
				tbar({},
					"->",
					btn({type: "submit", cls: "filled primary", text: t("Save")})
				)
			)
		);

		if (identity) {
			this.form.value = {name: identity.name, email: identity.email, textSignature: identity.textSignature};
			this.form.trackReset();
		}
	}

	private async save() {
		const value = this.form.value as {name: string, email: string, textSignature: string};
		const values = {name: value.name.trim(), email: value.email.trim(), textSignature: value.textSignature};
		try {
			this.mask();
			if (this.identity) {
				const changes: Partial<Identity> = {};
				for (const name of ["name", "email", "textSignature"] as const) {
					if (values[name] !== this.identity[name]) {
						changes[name] = values[name];
					}
				}
				await identityDS.update(this.identity.id, changes);
			} else {
				await identityDS.create({emailAccountId: this.account.id, ...values});
			}
			this.close();
		} catch (e: any) {
			void Window.error(e.description ?? e.message ?? e);
		} finally {
			this.unmask();
		}
	}
}
