28-12-2026: 6.8.189
- Core: Security: We ran a security audit of the whole code base, including the business and pro modules, and fixed the problems it found. Upgrading is recommended. You don't have to change any settings, but some things work differently:
  - When you have "Allow registration" enabled (it's off by default), check the users and the members of the administrators group for accounts you don't expect. Somebody could choose their own groups when registering
  - Changing e-mail and PDF templates requires manage permission on the module, or in Finance on the book or business (write permission on a debtor profile). Newsletter templates can still be changed by every user of Newsletters. Check your invoice templates for changes you don't expect
  - Changing the groups of e-mail templates requires manage permission on the e-mail module
  - WebDAV and CalDAV check all permissions now. Deleting files, events and tasks requires delete permission, so check the permissions when somebody can't delete them anymore
  - Moving files and folders requires create permission on the destination and delete permission on the source, also with WebDAV
  - Creating a file from a template requires create permission on the folder
  - Merging items requires write permission on all items, and delete permission when the merged items are deleted
  - The password of an e-mail account must be entered again, or OAuth2 authorized again, when its host changes
  - A login with OAuth2 is only linked to an existing account when the provider says the e-mail address is verified
  - Changing a workflow process requires write permission on it, and action types are for administrators only
  - An Email2folder attachment folder requires manage permission on the account. Check the existing attachment folders if you use this module
  - The history and the search index can't be changed through the API anymore (LogEntry/set and Search/set)
- Core: Security: Somebody without an account could take over the account of a user with the "lost password" form, because the link was sent to a look-alike of the user's address, like john@exämple.com for john@example.com. Reported by Zackary Loevseth #38532
- Core: Security: A script in an HTML e-mail with a textarea or title element, or in other HTML like custom fields, could run in the session of the person who previewed it. Reported by Ozgun Kultekin (wakefield.co)
- Core: Security: A script in an HTML custom field could get past the HTML sanitizer and run in the browser of another user who edits the item. Reported by Ugur Celik #38533
- Comments: Security: Any user with access to the comments module could see that an item they have no access to has comments, how many and their ID's. Reported by kta1kri (GHSA-7r39-pfj2-g9x7)
- Custom CSS: Security: Any user with access to the module could save JavaScript that runs in the browser of every user. Saving now requires manage permission on the module. Check these permissions if other users than administrators maintain the CSS. Reported by Michal Charvat (GHSA-p5pg-xpr3-c2p3)
- Core: Security: A user could read the title and first part of the text of items of other users through the e-mail of an alert (GHSA-5pgr-9834-3ppg)
- Core: Security: Any user could rename and take over the task and calendar categories of other users and the global ones (GHSA-hq29-f9f5-c5h7)
- Core: Security: A user could read the password hash and recovery code of other users with the template filter "dump" in an address book label, and take over the account. When you can't upgrade right away, check the web server log for requests of "Contact/labels" you don't expect (GHSA-4wfv-664w-mrmv)
- Core: Security: A user could read items of other users with the template filter "links" in an address book label. Linking now requires read permission on both items (GHSA-g5j3-v93r-95h9)
- Core: Security: SQL injection through the template filter "findEntity" in an address book label (GHSA-r9hf-m78f-2h7c)
- Core: Security: A user could list and download the files of other users with the template filter "findEntity" in an address book label (GHSA-h6xw-h4g6-946h)
- Core: Security: A user who may add items to a shared address book, notebook or other shared item could become its manager (GHSA-45rc-w86f-cm9j)
- Core: Security: With batch edit a user with write permission could give a record the permissions or owner of another record (GHSA-46g4-cp9q-x265)
- Files: Security: A user could take away a file of somebody else by using its ID for a file version (GHSA-2w9w-45j9-cfqm)
- Postfixadmin: Security: Any logged in user could set the password of every mailbox and add mailboxes and aliases. Setting a password and reading the usage now require the "serverclient_token" of config.php. Saving a mailbox requires that token, or permission for the module and write permission for the domain (GHSA-fqf2-3jwr-f4r5)
- Projects: When a user who may not see the rates of an employee adds that employee to a project, the server fills in the rates
- Files: Fixed: Moving a folder to the trash, or to another folder under a new name, could swap or rename a folder with the same name in the destination
- Files: Fixed: Since the security update of 11 November, a file or folder was still moved on disk when moving it to the trash failed, and couldn't be opened anymore. Files that are affected already are in the trash folder of the file storage path, like /home/groupoffice/trash, and must be moved back by hand #38368
- Filesearch: Fixed: Since the security update of 6 November, deleting an indexed file and opening e-mail attachments failed with "Access denied"
- Newsletters: Fixed: A test message for an empty address list gave an error instead of the message to add a recipient

24-12-2026: 6.8.188
- Reminders: Security: A user with access to the Reminders module could still delete or change the reminders of events and tasks of other users, and then read them, through the grid delete and the save of several reminders at once. Only reminders made in the Reminders module can be deleted there now, and saving several at once was removed because it was not used
- Core: Security: Somebody without an account could take over the account of a user, also of an administrator, with the "lost password" form. The link was sent to a look-alike of the user's address, like john@exämple.com for john@example.com, which can be a domain of somebody else. The link is now only sent to the address of the user itself. You don't have to change any settings #38532
- Core: Security: A login with OAuth2 could be linked to an existing user whose e-mail address only differs in accents. This is now refused #38532
- LDAP Authenticator: Security: An LDAP account could take over a user whose e-mail address only differs in accents. The account is now skipped with a message that names both addresses #38532
- IMAP Authenticator: Security: Somebody with a mailbox on the IMAP server could log in as a user whose username only differs in accents, like jöhn@example.com as john@example.com. This is now refused #38532
- S/MIME: Security: The public certificate of a contact could be replaced by, or a message encrypted with, the certificate of an address that only differs in accents. Each address now has its own certificate #38532
- LDAP Authenticator: Security: The group sync could add a user to a group whose username or e-mail address only differs in accents from the LDAP member. Only an exact match becomes a member now #38532
- S/MIME: Security: Verifying a signed message could make the server send requests to internal addresses named in the certificate, and users could use the public certificates of other users. Only public addresses are requested now, and only the owner and administrators can use a public certificate
- Address book: Security: Any user with access to the address book could read data from the whole database, such as password hashes, through the search for duplicates. It only accepts existing fields now. Reported by Michal Charvat (GHSA-46hm-q6g5-9jv7)
- Custom CSS: Security: Any user with access to the module could save JavaScript that runs in the browser of every user. Saving now needs the manage permission of the module. Check these permissions if other users than administrators maintain the CSS. Reported by Michal Charvat (GHSA-p5pg-xpr3-c2p3)
- Sieve: Security: Users could read the e-mail aliases of accounts of other users, and an error returned internal details of the server. Listing aliases now needs manage permission on the account. Reported by Michal Charvat (GHSA-pp6m-8mv7-pqm3)
- Site: Security: Users with access to the module could read, change and delete the content and menus of every website, and visitors of a website with a search page could delete content. The permissions of the website are now checked: read to view, write to change and delete to remove content. Check the permissions of your websites if users can't edit them anymore. Reported by Michal Charvat (GHSA-q89m-ff7r-6qcf)
- Core: Security: A user who may only read an item, like a shared e-mail account or folder, could change it by adding an internal property to the request, and a user with write permission could make themselves the owner. This applied to all modules that use the old framework. These properties are now ignored
- Site: Security: The multi file field listed and added every file, also when the user had no permission to read it. It now only lists and adds files the user may read
- Core: Security: A user who may change an item with its own permissions, like a shared e-mail account, could make themselves the owner or give it the permissions of another item. This applied to all modules that use the old framework. Only administrators can change the owner and the permissions this way now

01-12-2026: 6.8.187
- Security: since 6.8.181, an HTML e-mail with a textarea or title element could run a script in the session of the person who previewed the message, which an attacker could use to read their mail or, with an administrator, to create an administrator account. This also applied to other HTML that is cleaned, like HTML custom fields. Reported by Ozgun Kultekin (wakefield.co)

30-11-2026: 6.8.186
- Security: a plain-text e-mail could contain text that turned into active HTML when the message was shown, so a script could run in the session of the person reading it. This also applied to other plain text shown as HTML. Reported by Dickson Wu (SEAL & CertiK) #38406

23-11-2026: 6.8.185
- Core: the global search and the links panel could hang for many minutes on large installations, filling up the database server with slow queries.
- Core: the global search, the link search and the search fields of the modules start searching automatically from 3 characters. Press enter to search for shorter text.

13-11-2026: 6.8.184
- Security: this release fixes a large number of security issues that were found in an extensive security review. Some were critical. We advise everyone to update. Please check the points below after updating.
- Projects2: Fixed invalid access denied message for expenses, income and budgets

12-11-2026: 6.8.183
- Files: fix error at file upload
- - Files: Security: after Group-Office looked up a folder path that doesn't exist, it ignored all permissions for the rest of that request. A request that first named a non-existing path could then read or change items the user has no access to, if the same request checked permissions afterwards. Permissions are now always checked again after the lookup. No configuration changes are needed.
- Files: Security: a user with write access to a folder could decompress a tar archive with symbolic links to folders or files elsewhere on the server. Through such a link the user could read, overwrite and delete any file the web server user may access, outside the file storage too, for example config.php. If a directory served by the web server was writable, this could be used to run arbitrary PHP code on the server. Links, hard links and other special files are no longer extracted from archives (a tar archive that contains them is refused), and links in the file storage are no longer added to Group-Office or followed when downloading, writing, copying, moving, compressing or deleting files. Links that were added earlier disappear from Group-Office at the next folder sync, together with the sharing settings of linked folders. Before upgrading, run "find <file_storage_path> -type l" to list the links. Delete links that you don't know, because they may have been planted through this issue. If you placed links in file_storage_path on purpose, for example to share a folder from another disk, they no longer work: move the data into file_storage_path or mount it there instead before upgrading, otherwise the sharing settings of those folders are lost. We also recommend making sure the web server user can't write to the Group-Office program files, config.php or any directory the web server executes PHP from.
- Email: Security: a user with access to the e-mail module who knew the path of another user's saved e-mail message (.eml) in the file storage could read its subject, body and attachments by opening it as a draft, replying to it, forwarding it or saving its attachments. Read permission on the file is now required, or for a linked e-mail ("Save mail as" module) read permission on an item it's linked to. The same applies to opening saved messages in the "Save mail as" module. No configuration changes are needed.
- Core: Security: a logged in user could find out if a file exists in the file storage and get its name, size and type, also for files of other users, by adding its path to the upload queue. Only files the user may read can be added now. No configuration changes are needed.
- Core: Security: a user with the "Change users" permission, who is not an administrator, could create a new user in the Admins group, or in any other group, with a password of their choice and then log in as an administrator. These user managers can now only put new users in the default groups for new users (System settings > Users > User defaults). Only administrators can add users to other groups. If your user managers create users in other groups, an administrator must now add them to those groups, or make those groups default groups.
- Files: Security: when decompressing archives, read permission on the archive was not checked. A user who knew the path of another user's zip or tar file could extract it into a folder of their own and read its contents. Every archive must now be readable by the user. No configuration changes are needed.
- Core: Security: the RSS feed proxy of the start page could be used to make the server request any URL, including internal addresses such as localhost, the local network or a cloud metadata service, and return the response when it looked like an RSS feed. RSS feeds, bookmark descriptions and webcal calendars also followed redirects from a public address to an internal one. These requests are now refused, also after a redirect, and RSS and bookmark responses are limited in size. No configuration changes are needed.

09-11-2026: 6.8.182
- Fixed: Security: Expired access tokens are re-validated instead of rejected
- Files: Security: any logged in user could upload a file to any path the web server can write to, outside their own folder and outside file_storage_path, by putting "../" in the file name or sub folder name of an upload. If a directory served by the web server was writable, this could be used to run arbitrary PHP code on the server.
- Email: Security: a logged-in user with read-only access to a shared email account could run any IMAP command on that account, for example to delete messages or folders, by putting a line break in the message search query. No configuration changes are needed.
- Core: Security: language overrides are no longer loaded. These were PHP files in the admin's home folder (<file_storage_path>/users/admin/language/<package>/<module>/<lang>.php) that the server executed, so anyone who could write to that folder, for example through a share or WebDAV, could run code on the server. If you used them to change texts, those changes are no longer applied and the files can be deleted.

03-11-2026: 6.8.181
- Email: Security: a logged in user with access to the e-mail module could write an e-mail message to any path in the data directory (file_storage_path, usually /var/lib/groupoffice), overwriting files of other users. This came from an old, unused "save to file" function in the e-mail composer, which has been removed. No configuration changes are needed.
- Email: Security: Check write permission when saving file to folder. Only read permission was checked.
- Files: Security: Check read permission when reading file meta data
- File: Security: Check write permission in replace() method before overwriting data on disk
- Email: Security: Check write permission when saving file to folder. Only read permission was checked.
- Files: Security: Check read permission when reading file meta data
- Calendar: Security: Check write permissions before reloading an external calendar
- File: Security: Check write permission in replace() method before overwriting data on disk
- Forms: Security: Missing ACL check on download spreadsheet.
- Email: Security: Stored XSS fixed

03-11-2026: 6.8.180
- Files: Fixed security issue where logged in user could read any contact name
- Core: permissionLevel filter: the admin-only guard on permissionLevelUserId / permissionLevelGroups never fires #1593
- API keys: mask the key in the history log
- Core: Fixed security issue where static methods could be called from the web
- Core: fix Entity/export with ids exports records the user may not read
- Core: Security: on installations that log in users with LDAP, anyone who knew a username could log in as that user over CalDAV, CardDAV and WebDAV with an empty password if the LDAP server allows "unauthenticated binds". This gave access to the user's calendars, address books and files, also when the user has two-factor authentication. Active Directory may allow these binds by default; OpenLDAP doesn't unless configured to. The web login and ActiveSync were not affected. Empty passwords are now always rejected. We also recommend disabling unauthenticated binds on your LDAP server. If you can't update right away, enable "Force app passwords" in System settings > Authentication to block this.
- Core: Don't use eval() in export columns
- Core: Security: a logged-in user could use batch edit, merge and link requests, to change records that have no permissions of their own. Batch edit is now limited to records that are protected by permissions, except for admins.
- Site: Security: a user with access to the site module could run PHP code on the server by giving site content a crafted title.
- Pr2analyzer: Security: a user with access to the project time report could run PHP code on the server.
- Billing: Security: a user with access to billing could run PHP code on the server when adding products as items.
- Legacy calendar time tracking: Security: a user who can name projects or tasks could run PHP code on the server when time tracking of an event was opened.
- Savemailas: Security: a logged-in user could download any folder on the server as a zip file, including other users' files, through the "zip of attachments" link of a saved e-mail. Attachment names starting with "-" could also be passed to the zip command as options.
- Core: Security: file names starting with "-", like e-mail attachment names, could be passed to the zip command as options when PHP's ZipArchive is not installed.
- Core: Security: templates (labels, e-mail, PDF and newsletter templates) could read any database table, including password hashes, and could show items the user has no permission to see. The "selectTable", "select" and "where" template filters have been removed, so templates that use them must be changed. "find", "entity" and "findEntity" now only return items the user may read.
- Core: Security: exports and saved exports accepted any PHP class name from the client, so a logged-in user could make the server create objects of any class.
- Core: Security: legacy forms accepted an unused "importController" option that a logged-in user could use to run other controllers, for example to start a projects migration.
- Site: Security: removed file uploads on the website ticket pages. The upload address was open to anyone without logging in.
- Core: Security: legacy imports could read and change any file on the server that the web server may write, for example other users' files. Over the web only uploaded files can be imported now.
- Core: Security: the JMAP API could call constructors and classes that are not API controllers, in some cases without logging in.
- Documenttemplates: Security: file names inside an uploaded template could be passed to the zip command as options.
- Core: zipping a folder left out hidden files in subfolders when PHP's ZipArchive was used.
- Core: Security: files and folders created by GroupOffice in the data directory (/var/lib/groupoffice), such as ActiveSync state, cached scripts and user files, could be world-writable (0666/0777) because Group-Office set the umask to 0. Other local accounts on the server could modify them. Group-Office now uses the umask of the web server or PHP-FPM (usually 0022). file_create_mode and folder_create_mode in config.php still apply to the files module. Existing files keep their permissions; fix them with: find /var/lib/groupoffice -xdev -perm -o+w ! -type l -exec chmod o-w {} +

28-09-2026: 6.8.179
- Email: fixed backtrack limit exhausted error in emails external resource blocker
- Core: unset token if CSRF check fails (cherry pick from 26.0)

24-08-2026: 6.8.178
- Core: reorganize password validation checks in `validatePasswordChange` method to prevent module mayChangeUser check if password not modified
- LdapAuth: do not put all ldap users that are sync in the history log

17-08-2026: 6.8.177
- Core: Update FPDI to the latest version in order to work with the commercial PDF parser #1545

10-08-2026: 6.8.176
- PR/Fix: Tree EntityLoader crashes when a node is destroyed during async load #1536
- PR/Fix: Custom fields broken for any entity whose clientName differs from its short class name #1534

06-07-2026: 6.8.175
- LDAP authenticator: hide secondary email field in account settings when logged in via LDAP
- Calendar: morkaround for event store when no calendars in search paramaeters

29-06-2026: 6.8.174
- Core: fix import in APCu cache class
29-06-2026: 6.8.173
- Core: APCu cache only clears entries prefixed for the groupoffice instance
- projects2: sort on manager possible
- core: CTRL + A to select all in GOUI
- Core: CTRL + A in search fields sometimes selected all grid rows instead of the search text

15-06-2026: 6.8.172
- Core: prevent ACL exception on saving tasklist that inherits ACL from another entity
- reminders: Sanitize reminder input (Fixes XSS security issue)
 
08-06-2026: 6.8.171
- Tasks / support: sort by priority

01-06-2026: 6.8.170
- Files: do not display portlets if a user has no main_access permission (cherry-pick from 26.0.x)

- Calendar: fix rounding issue in LocalEvent.php

21-05-2026: 6.8.169
- Core: Fixed template parser failing to handle some if statements with variables containing math operators
- Filesearch: Fixed results not being filtered when using it as an admin_

12-05-2026: 6.8.168
- Core: TemplateExpressionEvaluator in wrong place leading to incorrect PDF templates

11-05-2026: 6.8.167
- Savemailas: disable 'save to GO' option when user has no main access to files module 
- Core: Replace eval() with an expression evalutator. Fixes RCE - GroupOffice TemplateParser eval() via Contact/labels

04-05-2026: 6.8.166
- Core: Fixed infinite loop when installation is disabled

20-04-2026: 6.8.165
- ActiveSync: Missing MSTZ function
- Email: Remove old code which had an authenticated stored XSS vulnerability
- Core: Validate user ID param when saving settings
- OTP: explicitly log username and IP upon wrong authentication
- Files: do not display attachment save to personal folder if files module not available

13-04-2026: 6.8.164
- Files: Move to trash could accidentally remove selected tree folder instead of selection in the thumbnail view
- Files: Better validator for folder names for Windows compatibility

07-04-2026: 6.8.163
- Workflow: make permissions depend on mayManage
- Core: log error in apache log when token invalid
- Files: fix 'Move to trash' in tree context menu

02-04-2026: 6.8.162
- imapauth: Fixed login problem for new users

31-03-2026: 6.8.161
- Core: Fixed login problem with history and permission check on acl ownerr

30-03-2026: 6.8.160
- Savemailas: Tasks in email list function always queried all linked e-mails
- Core: Reset entity store when opening account settings to avoid lots of changes requests
- LDAP: Fixed duplicate personal group creation via LDAP sync
- Core: When changing tasklist owner changes change ACL ownership and add owner with manage permissions

23-03-2026: 6.8.159
- Tasks / Address book: add some missing FR translations (#1464)

16-03-2026: 6.8.158
- Files: fix error when removing item from trash (cherry-pick from 26.x)
- Core: Fixed bug where SSE and z-push would constantly clear the cached database scheme
- Core: Fixed client garbage collection causing api keys foreign key error
- Files: allow folders with same name in trash (cherry-pick from 25.0)
- Addressbook: Fixed SQL Injection vulnerability in contact filters

09-03-2026: 6.8.157
- Core: fix odd casting problem in imap class 
- Core / Sync: fix db exception when saving new user with sync enabled

06-03-2026: 6.8.156
- Core: Fixed encoding issue after moving grid columns
- Core: Fixed Authorization bypass: IDOR in SmtpAccount/test, Calendar downloadIcs, DavAccount/sync + missing admin checks #1447
- Core: Fixed Authenticated Remote Code Execution via PHP Insecure Deserialization in `AbstractSettingsCollection`
- Core: Fixed Self XSS in GroupOffice Installer License Page (install/license.php)

02-03-2026: 6.8.155
- Email: stay on same page when moving messages to spam
- Core: Fixed xss vulnerability in external function handling
- Core: Fixed xss in installer
- Core: add apple-touch-icon to compact theme

25-02-2026: 6.8.154
- Core: Fixed RCE vulnerability.

24-02-2026: 6.8.153
- Tasks: Allow admins to change tasklist owner
- Core: Fixed SQL injection vulnerability in deprecated code that's removed now

23-02-2026: 6.8.152
- Oauth2: Correct username if it doesn't match oauth user

10-02-2026: 6.8.151
- LDAPauthenticator: enable and optionally enforce TOTP workflow 

02-02-2026: 6.8.150
- Email: fix sort error when searching
- Core: Cron jobs no output buffering and debug memory
- Core: Exit with error immediately when config file can't be loaded. It hung endlessly on require.
- Core: New config options for mail debugging (mailerDebugHost and mailerDebugPort)
- Business: cascade managers when user is deleted
- Core: fixed Security vulnerability Remote Code Execution (RCE)
- Core: Only allow http(s) protocols in httpclient for security reasons. Fixes SSRF and File Read in WOPI service discovery.
- Core: Remove debug and info from client with ctrl+f7 for security reasons
- Leavedays: manage leave requests of 'own' employees without manage permissions to the module
- Email: Fixed  RCE - Command Injection via TNEF Attachment Handler
- Core: Fixed inserting links with Safari in email composer

19-01-2026: 6.8.149
- Core: Fixed deleting old unused browser client data
- Leavedays: display past hours of non-budgetable, non-expiring credit types 
- Files: Stored XSS via Filename during File Open
- Files: allow file uploads through drag&drop when folder has create permission

09-01-2025: 6.8.148
- Leavedays: fix leaveday status rendering problem in very specific case 
- Leavedays: timing problem in user panel (cherry-pick from 25.0)
- Email: Do not ask for oauth consent every time
- Core: Admins may change groups in user dialog

15-12-2025: 6.8.147 
- Email: fixed reading email with a large base64 encoded resource while blocking external images
- Files: Make sure log files folder is protected
- Projects2: add set method to entity controller in order to edit custom fieldstets.

04-12-2025: 6.8.146
- Files: Don't put folders with visible=false in the search results and correct root folders with invalid acl's in the db check
- Email: get correct mime type for blobs. Not text/plain for text/csv for example.

01-12-2025: 6.8.145
- Leavedays: prevent approved leave budgets and budgets with registrations from being deleted
- Finance: fix shoddy NL translation

24-11-2025: 6.8.144
- More DE translations. Danke Daniel!
- #1365 Add phone scope, extend user's attributes Thanks @michalcharvat
- #1368 set default editTB container width Thanks @michalcharvat
- More DE translations. Danke Daniel!

17-11-2025: 6.8.143
- Core: Revert search cache fix as it's too heavy on large db's.
- Updated DE translations. Danke Daniel!
 
14-11-2025: 6.8.142
- Apikeys: bugfix - delete access token upon key deletion
 
11-11-2025: 6.8.141
- Core: Don't unset auth token cache on garbage collection because they are expired anyway
- Support: Fixed security issue where users could add comments to other people's tickets
- Email: Auto disable list-extended when command fails (Happens on strato recently).
- Core: Update material icons
- Email: add optional icon for linked email to message grid
- Core: allow users/groups with "Change users" permissions to update passwords
- Core: Harden API with relation to user updates
- Email: New API endpoint to automatically update account passwords

20-10-2025: 6.8.140
- Email: Corrected save as filename
- Core: Enable users/groups with "Change users" permissions to add new users 
 
13-10-2025: 6.8.139
- E-mail: Missing "None" label for in email composer templates menu. Related to issue #1343
- Email: Save messages to computer in this format: YYYY-MM-DD_HHMM_MAILADDRESS_SUBJECT.eml so you can sort them easily
- Support: grid column name title => subject and created by => customer
- Ldapauthenticator: Push entity changes while deleting users and groups in LDAP sync
- Core: Limit garbage collection operations and push changes between actions
- Files: when opening a folder through routing, open the actual folder instead of its parent.

15-09-2025: 6.8.138 
- Support: more helpful error mail when imap import fails

09-09-2025: 6.8.137
- Caldav: Sort personal calendar on top as Sabredav picks the first in the list for invites.
- Caldav: When scheduling via caldav the event could end up in the wrong calendar if the invited
  e-mail matched another e-mail address using wild cards. eg. "bar@foo.com" could find 
  "foobar@foo.com" because it searched using %bar@foo.com%.
- Core: fix deprecation in Xls import / Export

01-09-2025: 6.8.136
- Core: Safer way to execute custom field functions

25-08-2025: 6.8.135
- Email: Don't match <link@domain.com> as xss threat
- Serverclient: Fixed creating mailbox if first attempt of creating user failed with validation error
- DAV: Don't list all principals for privacy reasons

18-08-2025: 6.8.134
- Core: Convert mail addresses too in html editor
- Newsletters / Core: Speed up newsletter sending and saving of models with large "map" properties

11-08-2025: 6.8.133
- Studio: several fixes in custom field code

07-08-2025: 6.8.132
- Calendar: Fixed JVN#63567545
- Leavedays: Fixed number turning into -8784 on focus

14-07-2025: 6.8.131
- Files: Fixed invalid deletion of file acl's in garbage collection
- Core: Fixed bug in garbage collection stopping on api keys
- Studio: Fix error in generated ACL module mainpanel without detailpanel

07-07-2025: 6.8.130 
- CardDAV: not possible to create vCards in addressbooks without write permission.
- Projects2: Fixed sub project internal fees calculation
- Tasks / support: make location field available in grid.
- Leavedays: fix several minor errors

30-06-2025: 6.8.129
- Files: fix external link to folder in folder panel
- Core / email: Improved converting url to anchors so text cursor won't jump to last line

20-06-2025: 6.8.128
- Core: Fixed cursor jump in Firefox

16-06-2025: 6.8.127 
- Files: only display 'Share' menu if sharing options are available.
- Core: better label for 'allowRegistration' option in system settings.

13-06-2025: 6.8.126
- Tasks/Core: Fixed invalid change event in tasklist combo where the tasklist name would be the value in the change event
- Leavedays: allow employees to request negative hours
- Core: SSE Push was broken
- Core: Polling omits Search and User like SSE for performance

12-06-2025: 6.8.125
- Leavedays: Manager of logged in user got notification if you added a holiday on behalf of someone else
- Updated German translations. Danke, Daniel!
- Leavedays: fully refactor notification
- Files: Use load() instead of reload() otherwise it might retrash the files as it will send the last load params
- Newsletters: When setting max messages per minute to 0 it will send as fast as possible and doesn't default to 120 messages per minute
- Newsletters: When a sending limit is applied the sending time is now taken in to account too.


04-06-2025: 6.8.124
- Leavedays: do not show notification if no open leave days (again)

02-06-2025: 6.8.123
- Leavedays: fix status loop when disapproving leave day requests
- Freebusy: Fix non editable free busy permissions after user creation
- Supportclient: Fixed grouping in support lists
- Core: XSS error fixed in my account -> sync
- Core: Reflected XSS in Look and feel section of the application
- Leavedays: add counter for open leave day requests

27-05-2025: 6.8.122
- ActiveSync: z-push sync for notes and tasks #1289

26-05-2025: 6.8.121
- Workflow: prevent sorting by virtual column
- Files: prevent permission error when restoring trashed file

19-05-2025: 6.8.120
- Files: Fixed opening file from link or search result
- Core: Z-Push upgraded to 2.7.5 (With some patches from us).
- Finance: Work around missing VAT rate ID
- Leavedays: force manager to select existing special leave budget when applicable

12-05-2025: 6.8.119
- OAuth2 client: minor tweak project_id label
- Core: Fixed: Blind Stored XSS in Phone Number Field Enables Forced Redirect and Unauthorized Actions
- Core: Fixed:  DOM-Based XSS in all Date Input Fields Allow Arbitrary JavaScript Execution
- Core: fixed Stored XSS in Tasks Comment Section
- Files: Fixed: Group-Office vulnerable to path traversal Vulnerability ID: JVN#23673287
- History: Fixed cross site scripting vulnerability JVN#30520482, JVN#87138325 and JVN#72111431
- Email: fix deprecation error
- Support: bugfix saving default task list
- SUpportclient: make support list combo single select in 'new request' window

25-04-2025: 6.8.118
- ActiveSync: Fix broken utf-8 when recreating MIME for Z-push
- Comments: use translations for tasks feedback
- Core: Reset create link button on close so it won't fail when dialogs perform an async task before opening. This happened with documents in finance.
- Finance: Add payment due date to Zugferd invoice
- Addressbook: Filter ICD combo by selected country from address

15-04-2025: 6.8.117
- Files: fix ACL issues when restoring files or folders to their original position
- Files: Disable new webdav locking by default to test it more. can be enabled with $config['webdavEnableLocks'] = true;
 
14-04-2025: 6.8.116
- sync: workaround for Z-push error SyncObject->Check(): object from type SyncMail: parameter 'to' contains an invalid email address 'undisclosed-recipients:'. Address is removed.
- tasks: correct invalid state where due is before start date
- Files: do not show "Properties" menu when folder-id is not numeric
- Files: Dragging folders in tree was not possible
- Files: Merge folders if exist
- Files: pressing delete-key will not continue trashing a file with insufficient permissions
- Files: hide trash folders for non-admins
- Files: fix ACL issues when restoring files or folders to their original position
- Core: Shorten long filenames in the file button fields so the trash button is visible
- 
09-04-2025: 6.8.115
- Files: fix update script in the rare case that the fs_trash table was not initially created.

08-04-2025: 6.8.114
- Files: If you had files module installed but disabled the upgrade failed

07-04-2025: 6.8.113
- Files: Deleted files go to trash
- Assistant: Locks file and asks to unlock files
- Webdav: Creating new files was broken
- E-mail: Fixed hanging of email when password decryption failed
- Core: Make sure empty p tags uses horizonal space so we don't get much empty space in tcpdf.
  <p></p><p></p> would take up zero space in GO html editor but two empty lines in tcpdf

31-03-2025: 6.8.112
- Finance: Add second catalog item failed
- Files: add 'Copy direct link' button to context menu, preselect file in grid when called directly
- Webdav: File will be locked in Group-Office when locked via WebDAV
- OnlyOffice: Editing will lock file in Group-Office
- OnlyOffice: Open in read only mode from temporary files like in an e-mail
- wopi: Open file in read only mode when it's a temp file
- wopi: Editing will lock file in Group-Office
- Email: fix display of name with apostrophe 
- Tasks: displays categories with ampersands correctly in grid
- Core: expand warning when archiving users
- Calendar: fix 'Add event' dialog when user has no access to files module

24-03-2025: 6.8.111 
- Core: Catch database exception in legacy session handler to catch the case where a session exists but the 
  database is not installed yet. Reported in issue #1242.
- Supportclient: add 'select all lists' checkbox to sidebar
- Finance: When duplicating quotes or invoices etc. default to the same book
- Finance: Optimized database index
- Core: Optimized database indexes for core_change, search.
- ActiveSync: Optimized notification queries
- Core: Updated German translation thanks to University of Greifswald
- DAV: Remove obsolete DavTask model
- Core: update cache on setting default user groups
- Calendar: only display and enable 'Add download link' button if end user has 'access_main' permission
- Core: fix disabling 'ActiveSync devices can connect' setting

17-03-2025: 6.8.110
- Finance: Try to sanitize HTML to avoid too much vertical space between text on the PDF
- Addressbook: Empty address appeared when city not filled
- Contracts: Decimals for contract items
- Finance: Link not created to document when creating from another item using the + menu.
- Core: fix preventing deleting system groups
- Leavedays: fix calculation for spent special budget hours

10-03-2024 6.8.109
- Finance:fix handler 'add from catalog' button when switching invoices
- Core: Updated German language (thanks University of Greifswald!)

28-02-2024: 6.8.108
- Calender: new button to add external download link for a file to a calendar event

25-02-2024: 6.8.107
- Files: add file sharing menu to file detail panel
- Files: add button 'copy link to entity' to file sharing menu

25-02-2024: 6.8.106
- Mail: prevent error when history module not installed

24-02-2025: 6.8.105
- Core: HTML editor sends links to blank page automatically
- Core: Log outgoing e-mail messages
- Core: if no primary authenticator was found then also allow password recovery to create a password
- Business / Finance: Sortable VAT rates
- Support: Delete from detail view routed to tasks instead of support
 
20-02-2025: 6.8.104
- Addressbook: Translate phone types to nl
- Core: Updated Spanish translation with special thanks to Diputación de Huelva
- Email: Fixed sending problem with gmail because of change in oauth2-client 2.8.0. We reverted to 2.7.0: https://github.com/PHPMailer/PHPMailer/issues/3131 and https://github.com/thephpleague/oauth2-client/issues/1052

17-02-2025: 6.8.103
- Timeregistration: Don't user user e-mail in dissapprove mail because it may lead to problems with the system settings mail server configuration not allowing this from addrers.
- Finance: Always show PDF button
- Finance: Keep catalog state when adding from catalog

11-02-2025: 6.8.102
- Core: Fixed html editor bug where style was removed if you deleted the first character

11-02-2025: 6.8.101
- Core: Fixed bug in html table editor plugin causing form load errors and sometimes the resize handlers were submitted

10-02-2025: 6.8.100
- ActiveSync: Fixed Android showing all calendars with e-mail address
- Finance: Added "creator" to e-mail templates
- Finance: Use default country in Zugferd.
- Finance: Fixed missing address data in Zugferd XML
- OAuth2Client: fix minor bug openID login
- History: Fixed Stored XSS Vulnerability via user's name field (GHSA-j7p3-v652-p3gf)
- Core: Added referrer-policy header for increased privacy
- Time registration: allow employee to export registrations
- Core: Image resize and table edit plugin thanks to Polarismail
- Finance: Improved unit cost, price and margin field logic
- Site / Defaultsite: deprecate module status.

03-02-2025: 6.8.99
- Core: Implemented SourceGuardian version >= 14 check. Fixes Last release 6.8 SourceGuardian mandatory #1216
- Wopi / Collabora: Corrected locale name en_uk to en_gb. Users with en_UK locale are not able to use Collabora #1220
- Finance: Sort books by name in combo
- Finance: Don't count empty lines in VAT totals
- Finance: Migrate billing B2C. Handle case when no company is set on invoices.
- Finance: Invalid foreign key
- Catalog: Fixed uninstall typo in table
- Finance: Check if default lang is found and don;t validate html custom fields. Fixes #1222.

27-01-2025: 6.8.98
- Calendar: Minor fix import ICS and international characters

23-01-2025: 6.8.97
- Finance: revert updating margin from unit cost change. But only update price if the margin is set.
- Finance: Copy project links when duplicating finance docs
- Finance: Copy custom fields and set recipient from customer when duplicating finance docs
- Contracts: Add unit too like in finance
- Finance: draft invoices with delivery date set didn't show up in list when filtering on drafts
- Finance: Fixed invalid article category constraint
- Core: Fixed export import of attachment custom field. Also used in finance migration.
- Finance: Fixed sql error in finance migration

20-01-2024: 6.8.96
- CardDav: deprecated DavTask model, updated cleanup script
- Finance / Core: Fixed HTML editor labels in Dark mode by always showing html editor toolbar
- Finance: Fixed status filter showing some items with different status in the list
- Finance: Removed separate finance options from link menu and created select book step between
- Finance: Added unit to finance documents and catalog articles
- Finance: Added unit to invoice items (disabled by default) and made shown item fields configurable.
- Finance: update margin field instead of price when adding costs

14-01-2024: 6.8.95
- SMIME: OSCP check not shown as error when no OSCP info is present
- Core: Select font family and size for PDF templates
- Core: Improved rendering quality of PDF

10-01-2024: 6.8.94
- Core: Increased font size to match the font size in legacy lib
- Finance: Changed library for Zugferd and UBL e-invoicing
- Finance: Handle missing address for Zugferd

10-01-2024: 6.8.93
- Finance: Option to migrate all from billing automatically.
- Finance / Core: Copy paste PDF and e-mail templates

06-01-2024: 6.8.92
- Core: Fixed that cron could get stuck when an error occurred in a job
- Core: Module "vendor" folders were not included in the build
- Core: Updated German translation
- E-mail: Restored long lost quota warning style
- Core: Updated PL holidays (Github #1212)
- Core: Create separate alert for each error while importing new entities

23-12-2024: 6.8.91
- Tasks: fix several bugs in ICS import
- OAuth2 client: return more informative exception if a session variable is missing.
- Core: Slightly more helpful debug data upon validation errors import

12-12-2024: 6.8.90
- Core: Show database error on upgrade
- Addressbook: Check if comments module is installed

09-12-2024: 6.8.89
- Address book: Added "Last contact at" column that updates when a comment is made or an e-mail is linked
- Address book: Made action date a regular property of contacts
- Finance: replace invalid chars for filenames when saving PDF's
- Tasks: MySQL 9 compatibility change
- Core: MySQL 9 compatibility change
 
02-12-2024: 6.8.88
- Calendar: When events are private but writable. Posting the event with CalDAV will not change the title or description
- Files: Detail panel will change to folder when a different folder is selected in the tree.
- Core: Fixed checkbox custom field filter to match null values when client sends 'false'
- ldapauth: Create postfixadmin account if domain matches serverclient domain
- Finance: Fixed group by employee when billing from projects
- History: History was depending on address book module by mistake
- Files: bugfix file notification
- Billing: Fixed catalog export number formatting
- Billing: Fixed order xls export
- ldapauth: handle error: Partial search results returned: Sizelimit exceeded
- Core: fixed displacement of context menu

25-11-2024: 6.8.87
- Core: Added new option to toggle use of ctrl + enter to send e-mail / comments
- Billing: Import and export custom fields and match by ID
- Newsletters: Fixed newsletter template attachments not saving.

18-11-2024: 6.8.86
- Files: cron job file notification
- Core: updated german translation
- Various: route to main grid when details resets / is deleted for mobile view
- Privacy settings: several bug fixes in addressbook overrides
- projects2: automatically convert old project_templates_events to tasks
- Collabora: Added lang variable for collabora
- Finance: Migration checks if all custom fields are available

11-11-2024: 6.8.85
- Billing: Fixed undefined index 'sort'

11-11-2024: 6.8.84
- Billing: Sort on price and supplier
- Core: Bugfix when editing custom fieldset. Also enable editing of fieldset with parent fieldset
- Core: Default request timeout to 30s instead 3 minutes
- Finance: Fixed error when dragging existing items to another group

04-11-2024: 6.8.83
- Email: Larger move old mail dialog. Also scrollable and resizable
- Core: Fixed issue in combobox resetting with promise race condition
- Tasks: Fixed horizontal scrollbar in some cases

04-11-2024: 6.8.82
- Core: performance hotfix

04-11-2024: 6.8.81
- Core: Admin can change passwords without using own password again
- Email: Set references header when forwarding mail
- Newsletters: fix php compatibility error when sending newsletters
- Supportclient: make creation dialog wider to fit format toolbar
- Calendar: fix more HTML encoding issues in Qtip

28-10-2024: 6.8.80
- Core: bugfix editing individual field set in entity
- Core: bugfix user export
- Core: Several bug fixes user import

24-10-2024: 6.8.79
- E-mail: Server side sort was disabled by accident since May 2024
- Caldav: Fixed CalDAV sync with DAVx5 error #1192
- ActiveSync: Fixed Sync in Outlook (Z-push/Activesync) problem #1193
- Core: Fixed problem in demo data creation

21-10-2024: 6.8.78
- E-mail: Set internal date on IMAP APPEND command's. This way the internal date when moving or copying messages to another account is preserved
- Core: added endpoint api/up.php that checks the database connection and filesystem disks for uptime monitoring.
- Core / e-mail: Fixed problem where typing ü would insert a , in the mail composer on german QWERTZ layout
- E-mail: Fix 'delete all attachments' bug.

14-10-2024: 6.8.77
- Timeregistration: Fixed time dialog tracking time starting at midnight
- Newsletters: fix missing property error when sending newsletter with attachment
- Smime: Handle two valid certficates for the same sender
- Comments / support: display download icon in order to directly download a comment attachment.

08-10-2024: 6.8.76
- ActiveSync: Fixed fatal error because of breaking change in z-push
- Calendar: fix invitations in readonly calendars

07-10-2024: 6.8.75
- Core: Make sure groupoffice core module is always sorted first
- Tasks: sort task combo by task list first, title second
- Core: tweak keyword splitting to support double surnames separated by a dash (e.g. Catherine Zeta-Jones)
- Finance: Don't send statements to customers with a negative amount to be paid

30-09-2024: 6.8.74
- Tasks: select default tasklist for user more intelligently
- Finance: Change document owner
- Contracts: Change document owner
- Workflow: Fixed using UTF8 in workflow history
- Workflow: Make workflow grid work for admins too
- Calendar: Fix several HTML encoding / decoding issues in Qtip
- E-mail: Update oauth2 token after refresh. Fixes authentication failed error.

23-09-2024: 6.8.73
- Core: fix error when importing CSV
- Finance: Check if project has a customer set before creating an invoice
- Email: Fix for email not showing ics file when method is not set.

16-09-2024: 6.8.72
- Calendar: fix HTML code in Qtip
- Core: Fixed PHP 8.3 compatibility issue: PHP Fatal error:  During inheritance of IteratorAggregate: Uncaught ErrorException: Return type of GO\\Base\\Db\\Statement::getIterator() should either be compatible with IteratorAggregate::getIterator(): Traversable, or the #[\\ReturnTypeWillChange] attribute should be used to temporarily suppress the notice in /var/customers/webs/office/office.domain.tld/go/base/db/Statement.php:578
- Caldav: Fixed users being able to write in read only calendars
- E-mail: Date was lost if message was an smime signed attachment with headers without the date
- Core: Provide date, time and number formatting for csv imports
- Email: fix error when moving or copying to a folder with a % in its name
- Business: add row actions to business grid, fix deleting finance books when deleting business record.
- Business: add row actions to activities grid.
- Finance: Add counter when multiple books of the same type are created upon installation
- Core: Updated German language
- Serverclient: urlencode token

09-09-2024: 6.8.71
- Files: Fix PHPMailer compatibility issue
- Core / Studio: fix error when initially loading combobox value
- Calendar: Fixed invalid error message when sending invites
- E-mail: Errors were not shown correctly
- Leavedays: Fixed rounding issue which lead to slightly off numbers in the decimals

05-09-2024: 6.8.70
- Sieve: text label Out of Office more clear
- Core: Mask hashes in history log
- Core: Fixed various invalid mail send() errors

04-09-2024: 6.8.69
- ActiveSync: Sending mail reported an error during sent even though it was actually sent

03-09-2024: 6.8.68
- Billing: Fixed Uncaught exception: Access level to GO\Billing\Pdf::$pageWidth must be protected (as in class GO\Base\Util\Pdf) or weaker at 2024-09-03T08:58:25+02:00

02-09-2024: 6.8.67
- Finance: Fixed additional PDF templates not working
- Tasks: Message field was mandatory by mistake
- Calendar: fixed sprintf() problem with repeating every 2 years
- Core: Use standard remove format button instead of word paste in html editor
- Email: Send charset for search as it didn't work without it when using utf8 with a large Polish provider
- Calendar / core: fix page width when printing current view
- Finance: Add articles from catalog dialog
- Catalog: Organize articles in categories
- Email: check 'automatically save in Sent' checkbox by default as per install script
- Tasks: In 'Continue task' dialog, make sure that all buttons are shown.
- Finance: Add project billing for finance
- Email: show next message in selected mailbox after moving current message

26-08-2024: 6.8.66
- Core: Fixed header Y coord not working on PDF templates
- Core: Add several filters to PDF template parser
- Finance: Fixed search in books
- Finance: Refresh statuses after book update
- Finance: Fixed Implicit conversion from float-string \"17.5000\" to int loses precision
- Finance: minor bugfix optional article description
- Time registration: fix display issue task combo in dialog
- Email: Remove starttls. tls does the job.

19-08-2024: 6.8.65
- Core: Attachments Custom field now shows files grid when configured as pictures
- Tasks / support: accent class for grouping separator
- Business: allow users with mayManageEmployees to create or destroy agreements
- Core: more helpful / less generic "Add link" button icon

13-08-2024: 6.8.64
- Core: PHP 8.2 compatibility fix
- Core: Fixed combobox not loading value in Account dialog causing DB error

12-08-2024: 6.8.63
- Core: Don't require security token check in legacy API when not using cookies for authentication
- Core: HTML field supports required
- Tasks: Fixed grouping in combo and showing numeric value. Related to support ticket #32767
- Email: Raised IMAP and SMTP username database length from 50 to 190
- Caldav: Fixed sending IMIP email invitations to participants with a comma in them
- Tasks: Added some indexes to speed up search query
- Webdav: Removed tickets directory from webdav as it will cause permission issues
- Email: Autolink checks didn't show when viewing for the first time
- Caldav: Include sabre/dav iCalendar Export Plugin #1169
- Studio: generate title() method properly in backend code. #1166

29-07-2024: 6.8.62
- ActiveSync: Restored correct ActiveSync Z-Push version

19-07-2024: 6.8.61
- Email: Fix attachment problem with ampersands in file name.
- Email: Display files with ampersands in file name correctly, fix download link.

15-07-2024: 6.8.60
- Business: allow users with mayManageEmployees to update their agreements
- Core: make conditionally required, required and conditionally hidden mutually exclusive

09-07-2024: 6.8.59
- caldav/carddav/webdav: Don't log not found as error
- Workflow: fix error when sending a file without a body.
- Core: fixed copy pasting images from a Microsoft Word Document in Windows
- Core: Updated DE translations. Danke, Daniel!
- Core: bugfix base XLS class: prevent exception when adding numeric array as record

05-07-2024: 6.8.58
- Support: auto-expire tickets

01-07-2024: 6.8.57
- Custom fields: Make sure fieldset is not collapsed. This may happen if it was a fieldset before and collapsed by the user.
- Core: fix issue where open source version requires SourceGuardian
- Finance: Create ZUGFeRD / Factur-X - Version 2.2.0 EN_16931 compliant PDF e-invoices
- Finance: Create UBL invoices for Peppol
- Addressbook: Fixed contact sorting on last name
- E-mail: Fixed option "Sort on last contact time"
- Tasks / support: group task list combo by task list grouping.
- Bookmarks: allow users with manage permissions to save bookmark categories

24-06-2024: 6.8.56
- E-mail: Fixed autocomplete bug where typed text would stick too
- Core: Import responded with invalid JSON due to echo statement.
- Core: improve verbosity for incorrectly parsed date in email message
- Supportclient: support larger number of support lists
- Carddav: Import title
- Carddav: Avoid some unnecessary saves
- Address book: Ignore vcardBlobId in history log
- Webdav: Fixed write access in shared folder

17-06-2024: 6.8.55
- Core: Fix part 2. Proxy headers (X-FORWARDED-FOR) are ignored for "Authorized clients" #1150
- Calendar: Fixed bug in invite mails
- Core: Added Polish holidays
- Email: Show and sort on internal date by default. Fixed: Go Is using FROM header date, showing a message in the future
       #1055
- Smime: Fixed error when both signing and encrypting
- Core: Fixed: Everyone group and all contacts translatable #636
- Core: save of install language to system settings
- Fixed: Auto-complete and semi-colons #951
- Core: Set html editor background color so it's always white in dark mode
- Core: Replace old favicon.ico with current one
- Email/Core: fixed: SanitizeHTML CSS comment fixup #1021
- Smime: Fixed error when both signing and encrypting
- Email: Show and sort on internal date by default. Fixed: Go Is using FROM header date, showing a message in the future #1055
- Fixed: Changing user passwords in system settings changes imap/smtp password in users with the same name before @ #1103
- Calendar: Fixed bug in invite mails Merijn Schering
- Tasks: Export .ics via Tasks -> Export -> vCalendar: BEGIN:VCALENDAR/END:VCALENDAR around every BEGIN:VTODO/END:VTODO #950
- Notes: Added notebook name to export and import
- Fixed: Changes on failure #1044

11-06-2024: 6.8.54
- Core: Sort modules in GUI
- Core: Core: Fixed inefficiency in SSE causing a huge amount of calls to the ACPU cache.
- Core: Fixed: Proxy headers (X-FORWARDED-FOR) are ignored for "Authorized clients" #1150
- Core: Default group permissions were no longer editable from system settings.
- Tasks / Support: Added "List" to export and import
- Finance: Don't send docs without number
- E-mail: Show edit button on drafts
- Contacts: Remove contacts from group with multi select

04-06-2024: 6.8.53
- ActiveSync: Z-push logging was always set to debug
- Wopi: Added "allow-downloads" permission to iframe to fix downloading copies

03-06-2024: 6.8.52
- Newsletters: Make 'Attachements' menu in composer more visible
- Newsletters: Fix permission error when adding address list

31-05-2024: 6.8.51
- Core: Permissions were not editable for admins
- Wopi: Fixed missing acl's that were cleaned up by garbage collection because foreign key was missing

27-05-2024: 6.8.50
- Sieve: Added "Mailing List" option
- Sieve: Fixed bug in custom filter where exists showed as "doesn't exist"
- Core: update Japanese holidays file. Arigato 2g@rdis.net .
- Multi instance: Pause transactions during instance deletion
- Billing: Fixed MT940 import
- Support: fix permission issue when creating support lists
- Core: Fixed support module uninstall
- Core: Fixed db check
- Studio: fix drag & drop ACL item between collections
- Core: Set custom select field to "undefined"
- Email / Core: Use "Enter" in recipient list combo
- Core: Editable language combo
- Core: fix sending mail with $config['debugEmail'] configuration option

23-05-2024: 6.8.49
- Core: Create entity filters by users without admin privileges possible
- Files: Fixed permissions error for admins
- Zpushadmin: fixed error loading files
- Core: Disable events during upgrade and install to prevent problems with modules that are not available.
- AddressBook: suppress display of default country in address if none is filled in
- Billing: Fixed MT940 import

21-05-2024: 6.8.48
- Email: Fixed: Feature request: icons up top in inbox (search, accounts, etc.) #947. Set minWidth for email panel
- Notes / Comments: Use StringUtil to remove style from notes and comments as old way could remove text unexpectedly
- Oauth: RefreshToken for Google was not obtained when using openid
- Oauth: Possible now to use a different smtp user for IMAP accounts.
- Oauth: disable saving to sent folder for Azure as they save sent items automatically.
- E-mail: Client side sorting in chunks to avoid error when sorting a large search result for Microsoft Exchange server that does not support server side sort.
- E-mail: New account option to disable saving of sent mail for Microsoft Exchange Servers because they do that on the server already.˚

13-05-2024: 6.8.47
- Email: Fixed CSS bleeding issue
- ldap: LDAP - Synchronize users checkbox #1144
- Core: Do not check module availability on listeners rebuild so it always rebuilds even if license fails

06-05-2024: 6.8.46
- Core: Set maximum password length to 255 to prevent brute force attacks
- Tasks/Support: Set to needs action if responsible user changes
- Email: Fixed unnamed attachment problem
- Core: fix validation for user password reset through reset token

29-04-2024: 6.8.45
- Studio: better handling of non-default package name
- Support: Fix migration from old tickets module
- Core: Double module loading bug causing problems like in e-mail search in current folder
- Core: Added Slovenian / Slovenščina translation
- Postfixadmin: Added "fts" option to enable full text search
- Email: Full text search is enabled if the mailserver returns XFTS as capability (custom capability used in Group-office mailserver) or
  when this config option is set:

'community' => [
	'email' => [
		'forceFTS' => [
			'<HOSTNAME>' => true
			]
		]
	]
];
- Email: Fix 'toggle unread' function in messeges list
- Billing: fix errors when generating emails from empty translated order statuses

23-04-2024: 6.8.44
- Studio: fix dependency and minor deprecation errors
- DAV core: DAV principals didn't apply user permissions
- Core: Don't re-open tabs on badge notification change
- Core: close tab with menu and not directly with right click
- Email: Allow full message search by default
- Email: Select current or all folders from menu
- Email: New config option to define a hidden folder that shows all:

'community' => [
	'email' => [
		'allFolder' => [
			'<HOSTNAME>' => 'virtual/All'
			]
		]
	]
];

This folder will be available in the group-office mailserver by default.

- Core: Hint admins to enter their admin password when changing a user password
- Email: minor bugfix in saved message

16-04-2024: 6.8.43
- E-mail: Fixed increasing padding when saving drafts multiple times
- Activesync: Use new community Z-push repo with version 2.7.1 and our pull request: https://github.com/Z-Hub/Z-Push/pull/57
- Apikeys: Select user for API key to limit permissions
- ActiveSync: Some email messages that were out of the date range specified could be sent
- Tasks/Support: Index e-mail of creator for tasks and tickets
- Support: Allow changing of createdBy / customer for tickets
- Support: Fixed Client Help portal got error you don't have access to business/support
- Studio: New feature to generate a module with two models. Collection and items.
- Studio: new default canCreate() function for ACL models
- OTP: Fix validation error when admin disables OTP for non-admin users
- Core: Display numeric values of Custom Fields with correct number of decimals in grid

02-04-2024: 6.8.42
- Support: Deleting lists was impossible
- Newsletters: Update list counter when deleting contacts.
- Newsletters: Reset counter on database check
- Haveibeenpwned: Only activate for local authentication. Not for IMAP and LDAP.
- Haveibeenpwned: Continue auth if API is not reachable
- E-mail: Remove "undisclosed-recipients:" from to when opening draft
- supportclient: Remove attachments
- Support: ticket counter updates fixed
- Core: Force password change didn't work anymore

29-03-2024: 6.8.41
- Core: User creation was broken. Renamed function so it's not an API property.

28-03-2024: 6.8.40
- Core: Added auth and lost password logs for fail2ban
- Core: Made change password play nice with password managers
- Core: Fixed upgrade SQL for MySQL 8

25-03-2024: 6.8.39
- Support / Core: GOUI was incompatible with 6.8 due to changes for 6.9+.
- Core: prevent timing attack on password recovery
- Core: prevent timing attack on login
- Core: Require admin rights for sending a system test message
- Core: Prevent automatic change of the "Expires" header. This caused a security issue where the expires header
  would be different on lost password requests when a valid email address was used.
- Core: Fixed bug in XSS detection
- Core: Disallow modification of modifiedAt, createdAt, modifiedBy and createdBy via API.
- Core: Create permissions were not checked on import
- OTP Authenticator: Hide secret. Only show it when just created
- Core: Create permissions for IP restrictions and SMTP accounts for admins only
- Core: Module management permissions enforced on server
- Core: destroy user sessions when admin changes password
- Core: Show less details in error messages
- Core: Admin password is required to change other users' passwords
- History: Remove sensitive hashes from log
- Core: Use status 202 on lost password so we can setup fail2ban rules for it
- Core: Implemented force user password change

11-03-2024: 6.8.38
- Core: Report if sourceguardian is not installed when setting license key
- Billing: handle double click submit in DuplicateDialog.js
- Caldav: Fixed creating exceptions in recurring series with participants

05-03-2024: 6.8.37
- Email: Resize folder subscription dialog to current theme
- Core: Fix bug in module selection in user profile
- Files: minor bugfix copy / paste with keypresses
- Zpushadmin: Available for admins only by default
- Carddav: Share carddav with internal on install
- Support: Export broken
- Core: update old dependency for spreadsheet export
- Support: Customer got notification of private comment
- Tasks: fix date render bug in tasks grid
- Core: Sabre dav upgrade to 4.5.1

26-02-2024: 6.8.36
- Calendar: Fixed changing color for calendars and categories issue #1112
- Calendar: Fixed: 6.8.34 bad translation german #1119
- smime: fixed signing with attachments issue #1120
- Caldav: fixed broken imip issue #1117
- Core: If ACL was empty it loaded default values for existing items in dialogs.
- Core: Fixed white text on white background in some emails using color: windowtext;
- Support: Fixed missing message when creating new ticket from GO
- Core: add $config['mailerDebugLevel'] to enable mail debugging
- ActiveSync: Support Global Address List
- Calendar: Fixed checkbox colors
- Newsletters: Add contact variable in users lists so templates are compatible

19-02-2023: 6.8.35
- Core: Include password for import
- Core: more button not visible on user management page
- Automation: fix foreign key to allow deletion of automated jobs
- Core: Search modules by package name
- Tasks/Core: Bug in copy() function where dates and other objects had reference to the source. This caused the task dates to change on recurrence.
- E-mail: Don't use assistant anymore for opening attachments
- Tickets: Fixed scrolling in new ticket message
- Email: Larger add filter window
- Core: fix $config['debug_usernames'] functionality
- Email: Fixed html toolbar not auto sized when switching from plain text to html in the composer
- Email / Core : underline html editor toolbar
- Newsletters: test message didn't work with e-mail account
- Email: Sometimes tree could collapse without reason
- Email: Fixed sorting and collapsing of e-mail template groups
- Caldav: Fixed: undefined method addReplyTo (Issue #1117)
- smime: Checkbox in email composer was sometimes not changable
- smime: Sent item wasn't signed.
- Calendar: User may only edit calendars when they have manage permissions
- Automation: Added BCC for email actions
- Multi instance: Added some filters to support follow up e-mails
- Multi instance: Fixed installing welcome message

12-02-2023: 6.8.34
- Finance: Don't find invoices that were already paid when importing payments
- SMIME: Extra certificates were not incluced. Potential fix for issue #1113
- Addressbook: bugfix import contacts

05-02-2023: 6.8.33
- Core: GOUI version updated to solve Help module not appearing
- Don't recreate tasklist, calendar, address books etc. for disabled/archived users
- Core: Colorfield didn't submit manually entered hex values anymore
- Finance: Business module is available if you have the billing license only now
- Billing: Fixed Customer report export
- Holidays: Fixed difference in number in list and year info details
- Holidays: Fixed missing years in selection
- Holidays: Fixed bug where holiday credit was off when no end date was set
- Core: $config['checkForUpdates'] added to disable update check
- Core / Finance: Fixed template condition on numbers starting with a 0.
- Finance: Detect invoice number from payment import in csv and excel as well.
- Finance: Also use amount paid to match documents when customer is found based on bank number
- Files: Normalize UTF8 Form C folder name when uploading folders

29-01-2024: 6.8.32
- Contracts: New option to bill in arrears
- Tasks: Add button in linked tasks
- Core: Updated German translation
- Core: Change delimiter for multiple values into | so it's less likely to be part of real names. Some compamy names have a , in them
- Billing: Vat reverse check incorrectly set on company when country was home country
- Finance: Unit cost field in contract too
- Tasks: Add task was broken when comments module was not installed
- Support: Help module for customers didn't load
- Finance: Use currency in debtor statements
- Files: Fixed error when pasting text into search field
- Core: Use Escape button to exit search
- Email: Fixed render issue

23-01-2024: 6.8.31
- Calendar: Fixed JVN#63567545: Group Office contains a stored cross-site scripting vulnerability
- Finance: Add page breaks
- Finance: Always set expiresat and move when date is modified
- Finance: Drag rows to another group
- Finance: Fixed invalid status filter when switching between books with custom statuses.
- Core: Respect sort_order prop of module

19-01-2024: 6.8.30
- Billing: Customer report is sortable
- Core: Exclude User and Search from SSE Push because it caused performance problems
- Core: Comment composer did not reset.
- Core: System settings dialog validation for notifications panel

15-01-2024: 6.8.29
- Finance: Update VAT rates when changing book in document dialog
- Finance: Fixed docs not loading when there was no quote book
- Core: Support double primary key in logging delete changes
- Finance: Confirm overwrite of finance doc line with article data.
- Files: Fixed Stored XSS Vulnerability via Malicious File Names in Upload Feature
- Calendar/summary/Core: Add user was broken when start module was not installed and calendar was installed
- Core: Confirm close window with changes

08-01-2024: 6.8.28
- Core: Added "strike through" button in html editor
- Finance: Customer filter can also select organizations now
- Support: Migrate couldn't be started.
- Business: E-mail account could not be selected.
- Core: Group membership not shown at user.
- Finance: Profiles of other businesses where shown in company dialog
- Finance: Handle if business has no VAT rates set.
- Filesearch: Fixed custom field filtering
- Core: Combobox can open a dialog when adding a new item
- Addressbook: When creating new contacts / organizations from a combobox a dialog will open
- Finance: Create new articles from finance document dialog
- Finance: check if there are unverified payments before sending out reminders
- Core: New tab could be closed unexpectedly when viewing pdf attachments
- Core: Fixed changing language after switching to user with another language

05-01-2024: 6.8.27
- Email: Added buttons to move or delete the complete search result.
- Email: Sieve rule now uses configured Spam / Junk folder
- Core: Set password via CLI: /cli.php core/System/setPassword --username=admin
- Email: fix sorting bug
- Calendar: fix several deprecation errors, cleaned up old stuff
- Email: increase size of 'move old mail' dialog, add more descriptive icons to mailbox context menu
- Core: Don't take over label color of background using javascript so we can use pure css for form fields.
- Core: Remove ellipsis on status badge in grid
- Finance: Don't set expiresAt until sentAt is set
- Finance: Added dutch translations
- Finance: Sort articles and wider list to pick from
- Core: Fixed saving reordering array relations when only the sort order was modified


22-12-2023: 6.8.26
- Email: Check if the IMAP server supports "MOVE" before using UID MOVE. Otherwise fall back on COPY + DELETE.
- Addressbook: Fixed age in birthday portlet when it's in january
- Addressbook: Added age column to main grid
- Email: Fix PHP deprecation error

18-12-2023: 6.8.25
- OAuth2Client: fix wrong path
- Email: Fixed problem with quotes in folders
- Tickets: External URL didn't work
- Newsletters: no paging in account combo
- Newsletters: Sort accounts like in the email tree
- Core: Fixed deprecation error in PHPMailer wrapper

12-12-2023: 6.8.24
- Core: Property->equals must accept any argument
- Finance: Create invoice number when changing status to sent

11-12-2023: 6.8.23
- Billing: Fixed Undefined array key 0" when sending billing mail
- Core: bugfix in file browser menu item
- Projects2: remove vestigial permissions panel
- Core/newsletters: Fixed error in authentication from newsletter accounts
- Newsletters: Added emailAllowed flag in contact dialog to disable all newsletters for a contact.

04-12-2023: 6.8.22
- Core: Added $config['lockWithFlock'] to force locking with flock version as we have a server that sometimes fails with sem_get()
- Core: Combo box could send typed search text instead of empty id.
- openid: register users and show authenticator icon in system settings
- core: Ability to set password for users that have no authentication option
- debian package: Added example to disable /install from the web
- Libreoffice: fix deprecation error in PHP8 / LibXML version
- Finance: Fixed The migration failed: Typed property go\modules\business\contracts\model\Contract::$contactId must not be accessed before initialization
- Core: Capture Cmd/ctrl + P and print the detail panel
- Addressbook: fix 'street' filter
- Billing: PHP compatibility PDF class
- Support: Fixed merge of support tickets
- Email: Fixed printing mail with corrupted images in Firefox
- Newsletters: Legacy email accounts load without an SMTP account
- Newsletters: Fixed permissions of address list not respected in sent items grid

27-11-2023: 6.8.21
- Core/Email: Fixed big fonts on some receiving e-mail clients (webclients for sure).
- Core/Email: Sent items didn't have BCC address header since v6.8
- Email: Fix for 'actionMoveToSpam' because of hardcoded 'Spam' folder
  Now you can define a global value: 'spam_folder' => 'INBOX.Junk' or
   use its defined value in account settings (account->spam)
- Core: moved cache back to data folder. Otherwise apache can't clear the cache that CLI uses.
- Address book: Fixed rotated thumbnail in address book
- Address book: fix deprecation error with VCards
- Finance: Fixed migration problem: Cannot set non-existing property 'showTotals' in 'go\modules\business\finance\model\FinanceDocumentItemGroup'
- Email: Abort send if one of the recipients fails. Before it would send to all of the others.
- Core: ID column in system settings > groups
- Newsletters: Accounts from the e-mail module can be selected too.
- ZpushAdmin: Make sure table zpa_devices exists

20-11-2023: 6.8.20
- Calendar: Don't try to match email if it's a reply
- Core: added openid service discovery alias. See https://github.com/Intermesh/groupoffice/discussions/1063#discussioncomment-7582806
- Finance: Sort on number too when sorting on date
- Finance: Show total and subtotal in debtor view
- Core: Disconnect mysql when calculating disk usage to avoid Mysql General error: 2006 MySQL server has gone away.
- Calendar: System email account was used on calendar invites even when user had an email account configured
- Tasks: Set progress to needs action when changing assigned to
- Finance: Add description from catalog too
- Files: fix searching in shared folders
- Email: Spam / Junk folder is now configurable.

14-11-2023: 6.8.19
- Core: fix error when autosaving relation to new entity
- Contracts: customer and contact variables were missing in the template for contract e-mails
- Core: Check if exec function is available and use default locale C.UTF8 it's not there.
- Contracts: Use business model of target finance book
- Core: better styling of invalid checkboxes
- Core: Fixed some minor security advisories from GitHub's CodeQL scanner

13-11-2023: 6.8.18
- Core: Fixed Wrong dependency on php-xsl on Debian 12? #1064

09-11-2023: 6.8.17
- Tasks: fix error when trying to delete or update task with alert
- Email: open links in window instead of routing to the module
- Files: Show context menu in files detail view
- Support: Fixed support accounts not being queried
- Core: show error message when module delete fails

06-11-2023: 6.8.16
- Core: fixed issue when creating new property with relations
- Finance: Fixed total calculation in groups
- Tasks: bugfix when no CC available
- Finance: remember selected statuses per book
- Core: fixed login screen for mobiles

03-11-2023: 6.8.15
- Core: Fixed security issue
- Finance: Improved charts
- Task: task counter only counts tasks that are due today
- Support: Customize the outgoing e-mail message with a template
- Support: Added support CC addresses

31-10-2023: 6.8.14
- Files: When using search only search current folder and below

31-10-2023: 6.8.13
- Core: upgrade failed due to fixed database name in update queries

31-10-2023: 6.8.12
- ActiveSync: Fixed extra day bug in for all day events
- Core/ActiveSync: DB connection wasn't close on SSE / Push
- Calendar: restore label 'Start' at start date field
- Calendar: fix deprecation error on calendar report
- Core: bugfix normalizing CC in new mail API
- Core: bugfix delete modules with entities

24-10-2023: 6.8.11
- Finance: Remove amount from document title to improve privacy
- Finance: Fix links when adding from detail view
- Core: Fixed some firefox quirks. Error when opening file and SSE canceled when document.location = was used. See
  old bug: https://bugzilla.mozilla.org/show_bug.cgi?id=564744
- Finance: migrate custom fields from billing
- Catalog: migrate custom fields from billing

18-10-2023: 6.8.10
- Core / newsletters: fix email template upload
- Finance: Copy items in finance was broken
- Support: Search found task and ticket
- Support: Links didn't show up in other entity

11-10-2023: 6.8.9
- Hotfix: business install and update scripts

10-10-2023: 6.8.8
- Core: Raised SSE check interval from 10s to 30s for performance
- Core: Moved disk cache to temp dir so it can be put on faster partitions
- Tasks: Add message field for first comment
- Supportclient: add a mask when submitting a new request
- Core: fix uncommon exception in databaseExists method

29-09-2023: 6.8.7
- Email: bcc and cc bug

26-09-2023: 6.8.6
- Core: stop and start checker and SSE when going off- or online
- Email: Fixed SMTP auth without verifying certificate
- Email: Fixed "Use IMAP credentials"
- Studio: Fix deprecation issues
- Email: Fixed Set read notification github issue #1052
- Support: Tickets have there own entity with custom fields and filters
- Support: When migrating from old tickets module, custom fields are migrated too.
- Addressbook: Added filter for has organization
- Core: Made cor/Notify/mail backwards compatible
- Core: fix casting error when saving cropped blob (e.g. avatar)
- Tasks: Fixed changing sort order when sorting on start
- Core: Multiselect custom field was broken for activerecord

14-09-2023: 6.8.5
- Email: SMTP Authentication was not performed
- Email: Fixed "Remove attachments" feature to work with new mail API0
- 6.7.47 fixes

12-09-2023: 6.8.3
- First public release
- Add privacy options module


