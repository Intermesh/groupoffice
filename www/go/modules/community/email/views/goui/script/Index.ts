import {AclItemEntity, JmapDataSource, modules} from "@intermesh/groupoffice-core";
import {UserSettingsPanel} from "./UserSettingsPanel.js";
import {EntityID} from "@intermesh/goui";
import {t} from "./translate.js";
import {Main} from "./Main.js";
import {composeFromConfig} from "./composeActions.js";
import {MessagePanel, showMessageBlob} from "./MessageWindow.js";
import {showUnreadBadge} from "./badge.js";
import {alertNewMail, NewMailWatcher} from "./newMail.js";

modules.register({
	package: "community",
	name: "email",
	async init() {
		// go.showComposer() of the ExtJS code writes with this module when the user chose it, see the user setting
		// mailClient. Not when the bundle loads: the ExtJS code may not have made go yet.
		go.composeMail = composeFromConfig;
		// a message in a blob, like a linked e-mail, for the modules that keep messages, see MessageWindow
		go.showEmailBlob = showMessageBlob;
		// the same as a panel, like for the link windows of a linked e-mail
		go.createEmailBlobPanel = (blobOf?: (id: string) => Promise<string | undefined>) => new MessagePanel(blobOf);
		// the unread messages of the inboxes on the launcher, also before the panel is opened
		// and the sound and notification of new mail in them
		const watcher = new NewMailWatcher(alertNewMail);
		void showUnreadBadge("mail", inboxes => void watcher.check(inboxes).catch(e => console.warn("New mail could not be checked", e)));
	},
	panels: {
		// not "email": that is the panel of the old e-mail module, which runs next to this one
		mail: {
			cmp: Main,
			title: t("Mail"),
			routes: {
				// a message without its mailbox, like from a link
				"^mail/email/(\\d+)$"(emailId: EntityID) {
					this.show();
					this.showEmail(emailId);
				},
				// a mailbox, and a message in it, like the old module: mail/<accountId>/<mailboxId>/<emailId>. The old
				// module routes with the IMAP UID, which changes when a message is moved or the mailbox is rebuilt.
				"^mail/(\\d+)/(\\d+)(?:/(\\d+))?$"(_accountId: string, mailboxId: EntityID, emailId?: EntityID) {
					this.show();
					this.showMailbox(mailboxId);
					if (emailId) {
						this.showEmail(emailId);
					}
				}
			}
		}
	},
	userSettingsPanels: [UserSettingsPanel],
	entities: [
		{name: "EmailAccount", title: t("E-mail account")},
		{name: "Mailbox", title: t("Mailbox")},
		{name: "Email", title: t("E-mail")},
		{name: "Thread", title: t("Thread")},
		{name: "Identity", title: t("Identity")},
		{name: "EmailSubmission", title: t("Sent message")},
		{name: "SieveScript", title: t("Filters")},
		{name: "VacationResponse", title: t("Automatic reply")}
	]
});

export interface EmailAddress {
	name: string | null,
	email: string
}

/**
 * "ssl", "tls" for STARTTLS, or null for none
 */
export type MailEncryption = "ssl" | "tls" | null;

export interface EmailAccount extends AclItemEntity {
	/** The user the account belongs to */
	userId: EntityID,
	username: string,
	host: string,
	port: number,
	imapEncryption: MailEncryption,
	imapAllowSelfSigned: boolean,
	/** The IMAP namespace of the mailboxes, eg. "INBOX.", or empty */
	mailboxRoot: string,
	/** The IMAP names of the mailboxes with a role */
	sentMailbox: string | null,
	draftsMailbox: string | null,
	trashMailbox: string,
	spamMailbox: string,
	smtpHost: string | null,
	smtpPort: number,
	smtpEncryption: MailEncryption,
	smtpAllowSelfSigned: boolean,
	/** Null to send without a login */
	smtpUsername: string | null,
	/** Log in to the SMTP server with the IMAP username and password ("Use IMAP credentials" in the old module) */
	forceSmtpLogin: boolean,
	sievePort: number,
	sieveUseTls: boolean,
	doNotMarkAsRead: boolean,
	fullReplyHeaders: boolean,
	syncStatus: "ok" | "retrying" | "needsAttention" | null,
	syncError: string | null,
	/** Keep a copy of a sent message in the sent mailbox. Off for a server that keeps one itself, like Gmail. */
	saveSent: boolean,
	/** The copy of a sent reply goes to the mailbox of the message it replies to */
	ignoreSentFolder: boolean,
	/** The signature goes below the quoted message instead of above it */
	signatureBelowReply: boolean,
	/** The e-mail template of new messages: null for the default of the user, a null templateId for none */
	template: {templateId: EntityID | null} | null,
	/** The labels of the account, sorted by name: keywords of messages with a name and a colour. Set them all at once: one without a keyword is new, and the ones left out are deleted. */
	labels: EmailLabel[],
	/** The user may add and delete identities and change their addresses. Read-only. */
	mayChangeIdentities: boolean,
	/** The place of the account in the tree of the user, from 1, or null when the user didn't place it. Per user. */
	sortOrder: number | null,
	/** The mail server searches the bodies with a full-text index, so searching them in all mailboxes is fast. Read-only. */
	fullTextSearch: boolean
}

/**
 * A label of an account, see EmailAccount.labels
 */
export interface EmailLabel {
	/** The keyword on the messages, in lower case */
	keyword: string,
	name: string,
	/** Six hexadecimal digits, without # */
	color: string
}

export interface Identity extends AclItemEntity {
	emailAccountId: EntityID,
	name: string,
	email: string,
	textSignature: string,
	htmlSignature: string,
	/** The default identity of the account, which can't be deleted */
	isDefault: boolean,
	/** The user may delete it. Read-only. */
	mayDelete: boolean
}

export interface Mailbox extends AclItemEntity {
	emailAccountId: EntityID,
	parentId: EntityID | null,
	name: string,
	/** The full name on the IMAP server, which filters use */
	imapName: string,
	role: string | null,
	sortOrder: number,
	totalEmails: number,
	unreadEmails: number,
	totalThreads: number,
	unreadThreads: number,
	/** In the favourites of the user. GroupOffice extension, per user. */
	isFavorite: boolean,
	/** Who may manage the account may share the mailbox on the mail server, see ShareWindow. GroupOffice extension. */
	mayShare: boolean,
	/** The tree shows it. The subscriptions are on the mail server, for everyone who uses the account. */
	isSubscribed: boolean,
	/** The name in the favourites of the user, or null for the name */
	favoriteName: string | null,
	/** The start page shows its newest messages to the user. GroupOffice extension, per user. */
	showOnStartPage: boolean,
	myRights: {
		mayReadItems: boolean,
		mayAddItems: boolean,
		mayRemoveItems: boolean,
		maySetSeen: boolean,
		maySetKeywords: boolean,
		mayCreateChild: boolean,
		mayRename: boolean,
		mayDelete: boolean,
		maySubmit: boolean
	}
}

export interface Email extends AclItemEntity {
	emailAccountId: EntityID,
	threadId: EntityID,
	mailboxIds: Record<EntityID, true>,
	keywords: Record<string, true>,
	from: EmailAddress[] | null,
	to: EmailAddress[] | null,
	cc: EmailAddress[] | null,
	bcc: EmailAddress[] | null,
	replyTo: EmailAddress[] | null,
	messageId: string[] | null,
	inReplyTo: string[] | null,
	references: string[] | null,
	subject: string,
	receivedAt: string,
	sentAt: string | null,
	size: number,
	hasAttachment: boolean,
	preview: string | null,
	/** The whole message, see Module::downloadMessage() */
	blobId: string
}

export interface Thread extends AclItemEntity {
	emailIds: EntityID[]
}

export const emailAccountDS = new JmapDataSource<EmailAccount>("EmailAccount");
export const mailboxDS = new JmapDataSource<Mailbox>("Mailbox");
export const emailDS = new JmapDataSource<Email>("Email");
export const threadDS = new JmapDataSource<Thread>("Thread");

// Marking messages read, moving and deleting them change the counts of their mailboxes. Push or polling would bring
// the change later: ask for it right away.
let mailboxUpdate: ReturnType<typeof setTimeout> | undefined;
emailDS.on("change", () => {
	clearTimeout(mailboxUpdate);
	mailboxUpdate = setTimeout(() => void mailboxDS.updateFromServer(), 300);
});
export const identityDS = new JmapDataSource<Identity>("Identity");

/**
 * The automatic reply of an e-mail account (RFC 8621), with the id of the account. Only for accounts the user may
 * manage.
 */
export interface VacationResponse {
	id: EntityID,
	isEnabled: boolean,
	/** The start of the first day in UTC, or null */
	fromDate: string | null,
	/** The end of the last day in UTC, or null */
	toDate: string | null,
	subject: string | null,
	textBody: string | null,
	htmlBody: null
}

export const vacationResponseDS = new JmapDataSource<VacationResponse>("VacationResponse");

/**
 * "Name <email>", or the address alone
 */
export function formatAddress(address: EmailAddress): string {
	return address.name ? address.name + " <" + address.email + ">" : address.email;
}

/**
 * The names of the addresses, or the addresses when they have no name
 */
export function formatNames(addresses: EmailAddress[] | null): string {
	return (addresses ?? []).map(a => a.name || a.email).join(", ");
}
