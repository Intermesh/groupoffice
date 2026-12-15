import {
	btn,
	column,
	comp,
	datasourcestore,
	DataSourceStore,
	datecolumn,
	datefield,
	DateTime,
	fieldset,
	form,
	Form,
	Format,
	menu,
	menucolumn,
	passwordfield,
	select,
	t,
	Table,
	table,
	tbar,
	textfield,
	Window
} from "@intermesh/goui";
import {client, jmapds} from "@intermesh/groupoffice-core";

const pkg = "community", mod = "documentserver";

const permissions = () => [
	{value: "edit", name: t("Can edit", pkg, mod)},
	{value: "review", name: t("Can suggest changes", pkg, mod)},
	{value: "comment", name: t("Can comment", pkg, mod)},
	{value: "view", name: t("Can view", pkg, mod)}
];

const statuses = (): Record<string, string> => ({
	pending: t("Not opened yet", pkg, mod),
	active: t("Opened", pkg, mod),
	expired: t("Expired", pkg, mod),
	revoked: t("Revoked", pkg, mod)
});

/**
 * Invite people without an account to open a file in the editor, and see and revoke the invites of the file
 *
 * The server checks that the user may change the file, and never gives a guest more than the user can do.
 */
export class InviteDialog extends Window {
	private readonly form: Form;
	private readonly invites: Table<DataSourceStore>;

	constructor(private readonly fileId: number, fileName: string) {
		super();

		this.title = t("Invite guests", pkg, mod) + ": " + fileName;
		this.modal = true;
		this.width = 960;
		this.height = 640;
		this.resizable = true;
		this.stateId = "documentserver-invite-dialog";

		const ds = jmapds("DocumentInvite");

		this.form = form({
				cls: "flow pad",
				handler: async (f) => {
					const v = f.value;
					try {
						await ds.create({
							fileId: this.fileId,
							email: v.email,
							permission: v.permission,
							// The link works until the end of the chosen day
							expiresAt: v.expiresAt ? v.expiresAt + "T23:59:59" : null,
							password: v.password || null
						});
					} catch (e) {
						void Window.error(e);
						return;
					}
					f.reset();
					void Window.alert(t("The invitation was sent to {email}.", pkg, mod).replace("{email}", Format.escapeHTML(v.email)), t("Invite guests", pkg, mod));
					void this.invites.store.reload();
				}
			},
			comp({
				cls: "flow",
				flex: "1 1 100%",
				text: t("People you invite get an e-mail with a link to open this document in the browser. They don't need an account and can never do more than you can do with the file.", pkg, mod)
			}),
			fieldset({flex: "1 1 100%", cls: "flow"},
				textfield({
					name: "email",
					type: "email",
					label: t("E-mail"),
					required: true,
					flex: "1 1 100%"
				}),
				select({
					name: "permission",
					label: t("Permission", pkg, mod),
					options: permissions(),
					value: "edit",
					flex: 1
				}),
				datefield({
					name: "expiresAt",
					label: t("Link works until", pkg, mod),
					min: new DateTime(),
					flex: 1
				}),
				passwordfield({
					name: "password",
					autocomplete: "new-password",
					label: t("Password (optional)", pkg, mod),
					flex: 1
				}),
				comp({
					flex: "1 1 100%",
					cls: "hint",
					text: t("Tell the guest the password yourself. It isn't in the e-mail.", pkg, mod)
				})
			),
			tbar({flex: "1 1 100%"},
				"->",
				btn({
					type: "submit",
					cls: "filled primary",
					icon: "send",
					text: t("Invite", pkg, mod)
				})
			)
		);

		this.invites = table({
			cls: "bg-lowest",
			store: datasourcestore({
				dataSource: ds,
				queryParams: {filter: {fileId: this.fileId}},
				sort: [{property: "createdAt", isAscending: false}]
			}),
			emptyStateHtml: `<div class="goui-empty-state"><p>${t("Nobody is invited yet.", pkg, mod)}</p></div>`,
			columns: [
				column({id: "email", header: t("E-mail"), resizable: true, width: 220}),
				column({
					id: "guestName",
					header: t("Name"),
					resizable: true,
					width: 160
				}),
				column({
					id: "permission",
					header: t("Permission", pkg, mod),
					width: 160,
					renderer: (v: string) => permissions().find(p => p.value === v)?.name ?? v
				}),
				column({
					id: "status",
					header: t("Status"),
					width: 150,
					renderer: (v: string) => statuses()[v] ?? v
				}),
				datecolumn({id: "lastAccessAt", header: t("Last opened", pkg, mod), width: 120}),
				datecolumn({id: "expiresAt", header: t("Link works until", pkg, mod), width: 120}),
				menucolumn({
					menu: menu({},
						btn({
							icon: "send",
							text: t("Send the link again", pkg, mod),
							handler: async (b) => {
								const record = this.invites.store.get(b.parent!.dataSet.rowIndex)!;
								await this.resend(record.id, record.email);
							}
						}),
						btn({
							icon: "block",
							text: t("Revoke", pkg, mod),
							handler: async (b) => {
								const record = this.invites.store.get(b.parent!.dataSet.rowIndex)!;
								await this.revoke(record.id, record.email);
							}
						})
					)
				})
			]
		});

		this.items.add(
			this.form,
			comp({cls: "fit scroll", flex: 1}, this.invites)
		);

		void this.invites.store.load();
	}

	private async resend(id: string, email: string): Promise<void> {
		if (!await Window.confirm(t("Send a new link to {email}? The old link stops working.", pkg, mod).replace("{email}", Format.escapeHTML(email)))) {
			return;
		}
		try {
			const result = await client.jmap("DocumentInvite/resend", {id});
			if (!result.success) {
				void Window.error({type: "invalidProperties", validationErrors: result.errors});
				return;
			}
		} catch (e) {
			void Window.error(e);
			return;
		}
		void this.invites.store.reload();
	}

	private async revoke(id: string, email: string): Promise<void> {
		if (!await Window.confirm(t("Revoke the invite of {email}? The guest can't open the document anymore and is disconnected.", pkg, mod).replace("{email}", Format.escapeHTML(email)))) {
			return;
		}
		try {
			await jmapds("DocumentInvite").update(id, {revoked: true});
		} catch (e) {
			void Window.error(e);
			return;
		}
		void this.invites.store.reload();
	}
}
