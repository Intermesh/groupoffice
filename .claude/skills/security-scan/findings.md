# Past findings

One line per finding: what was wrong (root cause), and how it was closed. Advisory IDs are GitHub security advisories of Intermesh/groupoffice; the version is the first release with the fix.

The lines marked "published" come from the summaries of the published advisories on GitHub (list: `https://api.github.com/repos/Intermesh/groupoffice/security-advisories?per_page=100`, drafts need a login). Read the advisory for the details before relying on a line.

## authorization

- GHSA-hq29-f9f5-c5h7 (26.0.72): the permission of task and calendar categories read `ownerId`/`calendarId` after the client's changes were applied. Closed for all entities in `EntityController::updateEntities()`: an update may not give write permission the user didn't have.
- GHSA-45rc-w86f-cm9j (26.0.72): a new task list accepted `aclId` and `acl` from the client. `TaskList::readOnlyProps()` didn't call its parent. Closed in `AclOwnerEntity::readOnlyProps()` and `EntityController::checkAclChange()` for new entities.
- Comments (26.0.71): `Comment/query` returned comments of items the user can't read.
- Workflow, lists, email2folder, exactonline, sieve, e-mail favorites, custom CSS (26.0.71): controller methods without a permission check on the item.
- Postfixadmin GHSA-fqf2-3jwr-f4r5 (26.0.72): any logged-in user could set mailbox passwords; the server client actions had no token check.
- Reminders (26.0.71): grid delete and multi-save worked on reminders of other users.
- GHSA-42qf-m3j9-837r (26.0.58, published): the report download of business/forms had no permission check: any user exported all form submissions.
- GHSA-2fw3-wx96-gr6f (26.0.58, published): the pdfeditor upload wrote over the stored file of another user without a check on the file.
- GHSA-gv7w-rmqr-5j36 (26.0.58, published): `Calendar/reload` emptied and imported the webcal calendar of another user: custom controller method with `findById()` and no permission check.
- GHSA-8v66-fpwj-qmc3 (26.0.57, published): `Entity/export` with `ids` exported records the user may not read.
- GHSA-jw98-fv37-5cp3 (26.0.58, published): install maintenance endpoints changed the installation without a login.
- GHSA-9w92-p32g-g99p (26.0.25, published): a user could write a setting of another user, which gave stored XSS for an administrator.
- History (26.0.72): `LogEntry/set` existed, and a log entry has the permissions of the item it logs, so a user who may change the item could change or delete its history. The method was removed: an entity that only the server writes should have no `set`.
- Projects2 (26.0.72): `TimeEntryEntity/set` only checked the project, while the rules for time entries are in the legacy model. The method was removed. `getTask()` returned the title of any task by `task_id`.

## writable-properties

- Calendar owner (26.0.72): `Calendar::setOwnerId()` is a setter, so `readOnlyProps()` doesn't apply. A user with write permission on a shared calendar made themselves its owner and saw the private events. The controller now requires manage permission to change the owner.
- GHSA-5pgr-9834-3ppg (26.0.72): `entityId` and `tag` of an alert were writable.
- GHSA-46g4-cp9q-x265 (26.0.72): legacy folder submit and batch edit accepted `acl_id` and `user_id`. Closed in `AbstractModelController::filterProtectedAttributes()`.
- GHSA-2w9w-45j9-cfqm (26.0.72): a file version accepted `file_id` of another file.
- Files (26.0.72): batch edit and submit set system properties of files and folders (download link, lock, read only flag, quota user). Closed with `systemAttributes()` on the models.
- Files folder (26.0.71): a client could give an item the `filesFolderId` of another item. Closed in `jmap\Entity::readOnlyProps()`.
- Legacy models (26.0.71): internal properties set from the request.

## legacy

- GHSA-h42p-9h3c-rf2m (26.0.72): move by submit checked no permission on the destination folder or delete permission on the source.
- GHSA-c2hr-fg6f-hc9c (26.0.72): compress and copy took everything on disk under a folder, also unreadable subfolders.
- GHSA-25x8-mx22-8q9r (26.0.58, published): `files/file/open` returned the properties of a file without an ACL check, with a path lookup that ignores the ACL.
- GHSA-6r88-rhr4-hm9x (26.0.58, published): e-mail "save attachment" wrote into a folder the user may only read.
- GHSA-qq36-rwfx-hwwq (published): the files module showed the name of every contact of all address books to any internal user.

## system-jobs

- GHSA-5pgr-9834-3ppg (26.0.72): the e-mail of an alert was built from the search record without a permission check for the user of the alert.
- Lost password and look-alike addresses #38532 (26.0.71): the recovery link went to the address from the request, which matched another address through the collation. Also in OIDC, OAuth2, LDAP, IMAP and S/MIME matching.
- Newsletters (26.0.72): the recipients of an address list are plain IDs. A user could add contacts they can't read, and `Newsletter/test` mailed the template filled with the first recipient to the user; the delivery report listed the addresses. Adding now requires read permission, and both skip unreadable recipients.

## templates

- GHSA-h6xw-h4g6-946h (26.0.72): `findEntity` and relations of legacy records ignored the ACL.
- GHSA-g5j3-v93r-95h9 (26.0.72): `links` returned unreadable items; a link could be made from an unreadable item.
- GHSA-4wfv-664w-mrmv (26.0.72): `dump` printed protected properties like the password hash.
- GHSA-r9hf-m78f-2h7c (26.0.72): the key of `findEntity` went into legacy SQL as a column name.
- 6.8.x (6.8.189): the `entity` filter had no permission check.
- GHSA-4m9w-3p93-6cwx (26.0.27, published): `TemplateParser` ran `eval()` on template expressions, reachable through `Contact/labels`: remote code execution.

## sql

- Import (26.0.72): `updateFindAttributes` column names in legacy `FindCriteria`. Closed with a backtick check in `FindCriteria` and a column whitelist.
- Filter grids, project and file search (26.0.72): selected ids and the temporary table name of `MultiSelectGrid`.
- Custom fields (26.0.72): maximum length and decimals in the column definition.
- Address book (26.0.71): columns of the duplicate filter.
- GHSA-3gc4-5993-c2qc (26.0.17, published): the `addressBookIds` filter of `Contact/query`.
- GHSA-vfgv-8w8v-qpxr (26.0.8, published): the comparator of `advancedQueryData` in the old framework.

## xss

- Stored XSS in ExtJS renderers, trees and tooltips across address book, e-mail, files, tasks, calendar, start page, notes, reminders, bookmarks (`javascript:` links), custom fields and authorized clients (26.0.72). Semgrep rules were added in `scripts/semgrep/`.
- Sanitizer: ExtJS tooltip attributes were kept; HTML after a stray `</div>` wasn't checked #38533.
- SVG and HTML served inline through `core/thumb` and WebDAV.
- Legacy JSON responses were served as HTML.
- GHSA-84jx-57pp-6f5f (26.0.63, published): HTML custom fields, `detectXSS()` bypass with a quoted `>` (incomplete earlier fix).
- GHSA-52gw-p4j3-v53c (26.0.58, published): e-mail viewer, `filterXSS` regex bypass with `<svg/onload>`.
- GHSA-jw34-6g49-r6cw (26.0.33, published): manual reminders.
- GHSA-3gj5-gvvr-g6hp (25.0.80, published), GHSA-p7w9-h6c3-wqpp (6.8.29, published): file names shown as HTML when opening and uploading.
- GHSA-6h2v-fxg7-jf48 (25.0.69, published): an uploaded SVG file in comments ran scripts.
- GHSA-j35g-q5mc-jwgp, GHSA-xv2x-v374-92gv (25.0.27, published), GHSA-phhq-3h8f-qxpx, GHSA-c49j-qvp9-vgg6, GHSA-45jj-r48j-75pp (25.0.20, published), GHSA-j7p3-v652-p3gf (6.8.100, published): names of users, phone numbers, date fields, task comments and the look and feel settings.
- GHSA-7p2f-c33m-rv5v, GHSA-hchr-32xh-x5rx (26.0.10, published): reflected XSS in a JavaScript context and in the license page of the installer.

## csrf

- Old framework requests without security token: sessions without access token, a route in a JSON body, the cron controller, maintenance and upgrade actions (26.0.72).
- File converter fetched a URL from the request.
- A link could launch any function of the web client.
- Request forgery from the server (published): GHSA-8cwm-q857-8cr5 WOPI service URLs (26.0.52), GHSA-jcf5-w92q-5mx2 RSS feed check bypassed with NAT64/6to4/Teredo addresses (26.0.42), GHSA-h7j5-m9r2-mw7j webcal subscription without IP check (26.0.38), GHSA-3cp5-q6fp-mqf5 `Bookmark/description` (26.0.37), GHSA-r9v4-jm2r-r9pm WOPI discovery, also read local files (26.0.5), GHSA-vw6c-h82w-mvfv `api/upload.php` (6.8.15).

## files

- The legacy autoloader could include scripts that are no classes.
- Billing: logo upload.
- GHSA-xq2r-2q84-5prx (26.0.59, published): path traversal in `files/folder/processUploadQueue`: write any file, remote code execution.
- GHSA-pf66-g36v-7698 (26.0.58, published): the `blobs` parameter of `processUploadQueue` read local files and files of other users.
- GHSA-v6xq-6vpq-j85j (26.0.58, published): e-mail "save to file" wrote anywhere in the file storage with a path from the client.

## authentication

- The current password check accepted the password of another account.
- An existing login link of an administrator (OIDC, OAuth2 client) needed no verified e-mail address; ExternalUserLink without `sub`.
- GHSA-h2g3-rmxg-hc43 (published): expired access tokens were validated again instead of refused in `api/auth.php`.
- GHSA-rxm8-pmhq-7jx7 (26.0.57, published): the LDAP authenticator didn't refuse an empty password before `ldap_bind()`, which is an anonymous bind that succeeds.

## code-execution

- GHSA-h22j-frrf-5vxq (26.0.12, published): `unserialize()` of user data in `AbstractSettingsCollection`.
- GHSA-2rwh-9qp7-f92x (26.0.9, published), GHSA-v39j-549w-8849 (26.0.5, published): argument injection into a command together with an upload.
- GHSA-579w-jvg7-frr4 (26.0.5, published): command injection in the TNEF attachment handler.
- GHSA-c5vw-gpq8-wq2q (26.0.57, published): the site module called any static method named in the request, without a login.
- GHSA-2jhf-9m54-6j7q (26.0.59, published): IMAP command injection through a line break in the e-mail search query.
- Licenses (26.0.72): shell command with input.

## secrets

- The stored password and the OAuth2 tokens of an e-mail account went to a changed mail server.
- OnlyOffice token in URLs.

## Not findings

- The `site` module is deprecated.
- The legacy `eval()` formats of grid columns and `remoteComboFields` stay; only call sites with injected input count.
- SQL in responses on a dev installation is debug mode.
- German source keys in customer modules are intentional.
