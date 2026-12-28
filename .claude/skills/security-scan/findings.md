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
- Search (26.0.72): `Search/set` existed, and a search record has the permissions of its item, so a user who may change the item could change or delete the record. Removed, with the Semgrep rule `go-set-on-server-entity` for entities that only the server writes.
- Sync and subscription settings (develop, 26.1): the setters for the lists a user syncs or is subscribed to (`setSyncNoteBookIds()` and the like in four modules) saved in the setter, which runs before the permission check of `User/set`: any user changed them for another user. The setters now defer the write to save with `go\core\orm\DeferredSettersTrait`. Found by the Semgrep rule `go-setter-persists`, not by the readers of the code.
- Alerts (develop, 26.1): `Alert::getSearch()` returned the search record without the ACL of the alert's user, and `entityTypeId` could be changed on update.
- E-mail (develop, 26.1): template groups had no ACL and `checkPermissionLevel()` returns true for a model without `aclField()`; the "Change accounts" right wasn't enforced in batch edit and for aliases.
- Leave (develop, 26.1): changing the activity of an approved registration to leave kept the approval.
- File locks (develop, 26.1): WOPI lock, refresh and unlock, the lock action of the Assistant and the editing callback of the document server locked a file for a user with only read permission. A lock keeps others from writing, so it needs write permission.
- Document server (develop, 26.1): a user with only read permission got `comment`, `review` and `fillForms` and mode `edit` in the signed editor config. The mode and every permission that changes the document now follow write permission.
- E-mail and PDF templates (after 26.0.72): `internalGetPermissionLevel()` of `EmailTemplate` and `PdfTemplate` gave everybody with access to the module full permission, so a Finance user could change the invoice template of a book they can't open. Changing now needs manage permission on the module, and Finance gives its templates the permission of their book, business or debtor profile with `EVENT_PERMISSION_LEVEL`. `Listeners::fireEvent()` ignored a returned 0, so a listener couldn't refuse access; it now only ignores null.
- Private values of users (after 26.0.72): `User/get` returned the recovery address and the rates of every visible user, and templates and the history showed them too. Closed with `Property::privateProperties()` and `mayReadPrivateProperties()`; code that gives a value to a user in another way than `toArray()` must call `isPropertyHidden()`.

## writable-properties

- Calendar owner (26.0.72): `Calendar::setOwnerId()` is a setter, so `readOnlyProps()` doesn't apply. A user with write permission on a shared calendar made themselves its owner and saw the private events. The controller now requires manage permission to change the owner.
- Private events over CalDAV (found by the backport to 25.0.x, December 2026): a PUT with the UID of someone's private event linked the event to the user's own calendar, where its details are visible. `eventByVEvent()` only checked read permission on the calendar. It now uses `showAsPrivate()`. Read permission on the container is not enough when an item hides details.
- Events of others through an e-mail invitation (December 2026): `Scheduler::eventByVEvent()` added any event with the UID of the message to the calendar of the user, without a check. A user could mail an invitation to themselves. `isInvited()` now looks at the participants of the stored event, or for an organizer outside GroupOffice at the stored organizer. The attendees in a message prove nothing.
- Employee agreements (two-user test, December 2026): the controller checked who may change an agreement, but reading fell back to the default of `Entity`: everyone with access to the module. The permission is now in the model, with `applyAclToQuery()`. An entity that extends `Entity` directly is readable by everyone unless it overrides both.
- Calendar time zone (two-user test, December 2026): `getUserProperties()` returned all columns of a user table, also a column that isn't mapped and has the name of a shared property. So `onlyUserPropsModified()` let a user with read permission change it. Fixed in core.
- Form participants (two-user test, December 2026): a user with write permission on a form could change `userId` and `formId` of a participant and choose the `token` of the link.
- System settings (two-user test, December 2026): every user could read `OauthClient`, `AuthAllowGroup` and `CronJobSchedule`, because they extend `Entity` without permission rules. Use `AdminOnlyTrait` for such entities.
- Personal categories and export presets (two-user test, December 2026): the names were readable for all users. Lists now only have the user's own and shared ones. A personal category stays readable by ID when it's on a task or event the user may read, otherwise its name is missing there.
- GHSA-5pgr-9834-3ppg (26.0.72): `entityId` and `tag` of an alert were writable.
- GHSA-46g4-cp9q-x265 (26.0.72): legacy folder submit and batch edit accepted `acl_id` and `user_id`. Closed in `AbstractModelController::filterProtectedAttributes()`.
- GHSA-2w9w-45j9-cfqm (26.0.72): a file version accepted `file_id` of another file.
- Files (26.0.72): batch edit and submit set system properties of files and folders (download link, lock, read only flag, quota user). Closed with `systemAttributes()` on the models.
- Files folder (26.0.71): a client could give an item the `filesFolderId` of another item. Closed in `jmap\Entity::readOnlyProps()`.
- Legacy models (26.0.71): internal properties set from the request.
- Export presets (after 26.0.72): `SpreadSheetExport` controller overrode `canUpdate()` and `canDestroy()` with a comparison of the current user and `userId`, after the client's changes were applied. A user sent their own ID and took over the preset. The overrides are removed, so the permission level of the model counts.
- Newsletter recipients (after 26.0.72): a newsletter copies the recipients of its address list, and `Newsletter::$entities` was writable. That got around the check for unreadable recipients on the address list. Closed in `Newsletter::readOnlyProps()`. When a check is on a source, look for copies that the client can write.

## legacy

- GHSA-h42p-9h3c-rf2m (26.0.72): move by submit checked no permission on the destination folder or delete permission on the source.
- GHSA-c2hr-fg6f-hc9c (26.0.72): compress and copy took everything on disk under a folder, also unreadable subfolders.
- GHSA-25x8-mx22-8q9r (26.0.58, published): `files/file/open` returned the properties of a file without an ACL check, with a path lookup that ignores the ACL.
- GHSA-6r88-rhr4-hm9x (26.0.58, published): e-mail "save attachment" wrote into a folder the user may only read.
- GHSA-qq36-rwfx-hwwq (published): the files module showed the name of every contact of all address books to any internal user.
- Files service (develop, 26.1): `copyContents()` checked the top folder and then copied under `withoutAcl()`, where `Folder::getReadableSubFolders()` returns every subfolder. Same shape as GHSA-c2hr-fg6f-hc9c: a check on the top folder says nothing about subfolders with their own ACL.

## system-jobs

- GHSA-5pgr-9834-3ppg (26.0.72): the e-mail of an alert was built from the search record without a permission check for the user of the alert.
- Lost password and look-alike addresses #38532 (26.0.71): the recovery link went to the address from the request, which matched another address through the collation. Also in OIDC, OAuth2, LDAP, IMAP and S/MIME matching.
- Newsletters (26.0.72): the recipients of an address list are plain IDs. A user could add contacts they can't read, and `Newsletter/test` mailed the template filled with the first recipient to the user; the delivery report listed the addresses. Adding now requires read permission, and both skip unreadable recipients.
- Document server guests (develop, 26.1): an invite that expires doesn't end the connection the guest already has with the document server. Guests with an unusable invite are now dropped when the server reports who is connected, and by garbage collection.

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
- GOUI (develop, 26.1, some on master): `html:` and HTML field values filled with stored text: special day names in registration, employee e-mail, template group names, reasons of a failed ICS import, the decrypted text of an encrypted note in the editor (the server can't sanitize it), the body of an e-mail template.
- Editor plugin (develop, 26.1): the plugin page of AI assistants was served on the GroupOffice origin, and the stock plugin library of the editor `eval`s the code of a `plugin_init` message from any window. A macro in a document could use GroupOffice as the user. The page is now served with `Content-Security-Policy: sandbox allow-scripts`. A page that runs third-party code never gets the GroupOffice origin.

## csrf

- Old framework requests without security token: sessions without access token, a route in a JSON body, the cron controller, maintenance and upgrade actions (26.0.72).
- File converter fetched a URL from the request.
- A link could launch any function of the web client.
- Request forgery from the server (published): GHSA-8cwm-q857-8cr5 WOPI service URLs (26.0.52), GHSA-jcf5-w92q-5mx2 RSS feed check bypassed with NAT64/6to4/Teredo addresses (26.0.42), GHSA-h7j5-m9r2-mw7j webcal subscription without IP check (26.0.38), GHSA-3cp5-q6fp-mqf5 `Bookmark/description` (26.0.37), GHSA-r9v4-jm2r-r9pm WOPI discovery, also read local files (26.0.5), GHSA-vw6c-h82w-mvfv `api/upload.php` (6.8.15).
- Web push (develop, 26.1): the endpoint URL of a push subscription comes from the browser and was fetched by the server without a check. Now https only, checked with `go\core\http\Client::checkGlobalUri()` and pinned to the resolved address.

## files

- The legacy autoloader could include scripts that are no classes.
- Billing: logo upload.
- GHSA-xq2r-2q84-5prx (26.0.59, published): path traversal in `files/folder/processUploadQueue`: write any file, remote code execution.
- GHSA-pf66-g36v-7698 (26.0.58, published): the `blobs` parameter of `processUploadQueue` read local files and files of other users.
- GHSA-v6xq-6vpq-j85j (26.0.58, published): e-mail "save to file" wrote anywhere in the file storage with a path from the client.
- Blob IDs from the client without `Blob::findReadable()` (develop, 26.1): inline e-mail attachments, the `blobs` of the upload queue, `Foo/import` and the attachments of e-mail encryption.
- Prehash job (develop, 26.1): hashed the target of a symbolic link in the file storage into the blob of a file.

## authentication

- The current password check accepted the password of another account.
- An existing login link of an administrator (OIDC, OAuth2 client) needed no verified e-mail address; ExternalUserLink without `sub`.
- GHSA-h2g3-rmxg-hc43 (published): expired access tokens were validated again instead of refused in `api/auth.php`.
- GHSA-rxm8-pmhq-7jx7 (26.0.57, published): the LDAP authenticator didn't refuse an empty password before `ldap_bind()`, which is an anonymous bind that succeeds.
- Token for one purpose became a session (develop, 26.1, WOPI also on master): a request with a file token of the document server or a WOPI token ran `\GO::session()->setCurrentUser()` in a cookie session, so the holder of the token (document server, guest) got a session of the user. Such requests now call `GO\Base\Session::disableForRequest()`.
- Document server (develop, 26.1): the fallback for an access token in older URLs didn't check expiry.
- OTP (develop, 26.1): a leftover page printed the QR code with the secret.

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
- Adding a comment to an item with only read permission is intended.
- `ImportMapping` has no owner: all users choose from the same list.
- The creator of a contract or finance document can be changed: it's the "Owner" field.
- `files/file/createBlob` has no visible permission check, but `ActiveRecord::findByPk()` throws `AccessDenied` without read permission. Reported as a leak in December 2026, tested with two users: it isn't.
- PDF and e-mail templates show every entity they look up, also on the public link of a finance document, which runs as its creator. This is intended: only users with high permissions can change templates, and they must work as expected.
- The legacy `eval()` formats of grid columns and `remoteComboFields` stay; only call sites with injected input count.
- SQL in responses on a dev installation is debug mode.
- German source keys in customer modules are intentional.
