28-12-2026: 25.0.122
- Core: Security: We ran a security audit of the whole code base, including the business and pro modules, and fixed the problems it found. Upgrading is recommended. You don't have to change any settings, but some things work differently:
  - When you have "Allow registration" enabled (it's off by default), check the users and the members of the administrators group for accounts you don't expect. Somebody could choose their own groups when registering
  - Changing e-mail and PDF templates requires manage permission on the module, or in Finance on the book or business (write permission on a debtor profile). Newsletter templates can still be changed by every user of Newsletters. Check your invoice templates for changes you don't expect
  - Changing the groups of e-mail templates requires manage permission on the e-mail module
  - WebDAV and CalDAV check all permissions now. Deleting files, events and tasks requires delete permission, so check the permissions when somebody can't delete them anymore
  - Moving files and folders requires create permission on the destination and delete permission on the source, also with WebDAV
  - Creating a file from a template requires create permission on the folder
  - Merging items requires write permission on all items, and delete permission when the merged items are deleted
  - The password of an e-mail account must be entered again, or OAuth2 authorized again, when its host changes
  - A login with OpenID Connect or OAuth2 is only linked to an existing account when the provider says the e-mail address is verified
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
- Postfixadmin: Security: Any logged in user could set the password of every mailbox and add mailboxes and aliases. Setting a password, saving a mailbox and reading the usage through this module now require the "serverclient_token" of config.php (GHSA-fqf2-3jwr-f4r5)
- Projects: When a user who may not see the rates of an employee adds that employee to a project, the server fills in the rates
- Files: Fixed: Moving a folder to the trash, or to another folder under a new name, could swap or rename a folder with the same name in the destination
- Files: Fixed: Since the security update of 11 November, a file or folder was still moved on disk when moving it to the trash failed, and couldn't be opened anymore. Files that are affected already are in the trash folder of the file storage path, like /home/groupoffice/trash, and must be moved back by hand #38368
- Filesearch: Fixed: Since the security update of 6 November, deleting an indexed file and opening e-mail attachments failed with "Access denied"

24-12-2026: 25.0.121
- Reminders: Security: A user with access to the Reminders module could still delete or change the reminders of events and tasks of other users, and then read them, through the grid delete and the save of several reminders at once. Only reminders made in the Reminders module can be deleted there now, and saving several at once was removed because it was not used
- Core: Security: Somebody without an account could take over the account of a user, also of an administrator, with the "lost password" form. The link was sent to a look-alike of the user's address, like john@exämple.com for john@example.com, which can be a domain of somebody else. The link is now only sent to the address of the user itself. You don't have to change any settings #38532
- Core: Security: A login with OpenID Connect or OAuth2 could be linked to an existing user whose e-mail address only differs in accents. This is now refused #38532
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

01-12-2026: 25.0.120
- Security: since 25.0.116, an HTML e-mail with a textarea or title element could run a script in the session of the person who previewed the message, which an attacker could use to read their mail or, with an administrator, to create an administrator account. This also applied to other HTML that is cleaned, like HTML custom fields. Reported by Ozgun Kultekin (wakefield.co)

30-11-2026: 25.0.119
- Security: a plain-text e-mail could contain text that turned into active HTML when the message was shown, so a script could run in the session of the person reading it. This also applied to other plain text shown as HTML. Reported by Dickson Wu (SEAL & CertiK) #38406

13-11-2026: 25.0.118
- Security: this release fixes a large number of security issues that were found in an extensive security review. Some were critical. We advise everyone to update. Please check the points below after updating.
- Projects2: Fixed invalid access denied message for expenses, income and budgets

12-11-2026: 25.0.117
- Files: Security: after Group-Office looked up a folder path that doesn't exist, it ignored all permissions for the rest of that request. A request that first named a non-existing path could then read or change items the user has no access to, if the same request checked permissions afterwards. Permissions are now always checked again after the lookup. No configuration changes are needed.
- Files: Security: a user with write access to a folder could decompress a tar archive with symbolic links to folders or files elsewhere on the server. Through such a link the user could read, overwrite and delete any file the web server user may access, outside the file storage too, for example config.php. If a directory served by the web server was writable, this could be used to run arbitrary PHP code on the server. Links, hard links and other special files are no longer extracted from archives (a tar archive that contains them is refused), and links in the file storage are no longer added to Group-Office or followed when downloading, writing, copying, moving, compressing or deleting files. Links that were added earlier disappear from Group-Office at the next folder sync, together with the sharing settings of linked folders. Before upgrading, run "find <file_storage_path> -type l" to list the links. Delete links that you don't know, because they may have been planted through this issue. If you placed links in file_storage_path on purpose, for example to share a folder from another disk, they no longer work: move the data into file_storage_path or mount it there instead before upgrading, otherwise the sharing settings of those folders are lost. We also recommend making sure the web server user can't write to the Group-Office program files, config.php or any directory the web server executes PHP from.
- Email: Security: a user with access to the e-mail module who knew the path of another user's saved e-mail message (.eml) in the file storage could read its subject, body and attachments by opening it as a draft, replying to it, forwarding it or saving its attachments. Read permission on the file is now required, or for a linked e-mail ("Save mail as" module) read permission on an item it's linked to. The same applies to opening saved messages in the "Save mail as" module. No configuration changes are needed.
- Core: Security: a logged in user could find out if a file exists in the file storage and get its name, size and type, also for files of other users, by adding its path to the upload queue. Only files the user may read can be added now. No configuration changes are needed.
- Core: Security: a user with the "Change users" permission, who is not an administrator, could create a new user in the Admins group, or in any other group, with a password of their choice and then log in as an administrator. These user managers can now only put new users in the default groups for new users (System settings > Users > User defaults). Only administrators can add users to other groups. If your user managers create users in other groups, an administrator must now add them to those groups, or make those groups default groups.
- Files: Security: when decompressing archives, read permission on the archive was not checked. A user who knew the path of another user's zip or tar file could extract it into a folder of their own and read its contents. Every archive must now be readable by the user. No configuration changes are needed.
- Core: Security: the RSS feed proxy of the start page could be used to make the server request any URL, including internal addresses such as localhost, the local network or a cloud metadata service, and return the response when it looked like an RSS feed. RSS feeds, bookmark descriptions and webcal calendars also followed redirects from a public address to an internal one. These requests are now refused, also after a redirect, and RSS and bookmark responses are limited in size. No configuration changes are needed.
- Files: fix file upload

09-11-2026: 25.0.116
- Calendar: Fixed missing resource groups after migrating. Groups without admins weren't migrated
- Email: Security: a logged-in user with read-only access to a shared email account could run any IMAP command on that account, for example to delete messages or folders, by putting a line break in the message search query. No configuration changes are needed.
- Core: Security: language overrides are no longer loaded. These were PHP files in the admin's home folder (<file_storage_path>/users/admin/language/<package>/<module>/<lang>.php) that the server executed, so anyone who could write to that folder, for example through a share or WebDAV, could run code on the server. If you used them to change texts, those changes are no longer applied and the files can be deleted.
- Files: Security: any logged in user could upload a file to any path the web server can write to, outside their own folder and outside file_storage_path, by putting "../" in the file name or sub folder name of an upload. If a directory served by the web server was writable, this could be used to run arbitrary PHP code on the server.
- Fixed: Security: Expired access tokens are re-validated instead of rejected
- Email: Security: a logged in user with access to the e-mail module could write an e-mail message to any path in the data directory (file_storage_path, usually /var/lib/groupoffice), overwriting files of other users. This came from an old, unused "save to file" function in the e-mail composer, which has been removed. No configuration changes are needed.
- Files: Security: Check read permission when reading file meta data
- Calendar: Security: Check write permissions before reloading an external calendar
- File: Security: Check write permission in replace() method before overwriting data on disk
- Email: Security: Check write permission when saving file to folder. Only read permission was checked.
- Files: Security: Check read permission when reading file meta data
- Calendar: Security: Check write permissions before reloading an external calendar
- File: Security: Check write permission in replace() method before overwriting data on disk
- Forms: Security: Missing ACL check on download spreadsheet.
- Email: Security: Stored XSS fixed

26-10-2026: 25.0.115
- API keys: mask access token in the history log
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
 
26-10-2026: 25.0.114
- Files: Fixed security issue where logged in user could read any contact name
- Core: permissionLevel filter: the admin-only guard on permissionLevelUserId / permissionLevelGroups never fires #1593
- Leavedays: rewrite 'getManagers()' method not to use ActiveRecord relations

14-09-2026: 25.0.113
- Calendar: Trying to import a calendar failed with undefined method #1557
- Addressbook: more consistent label of the debtor/customer number field.
- Core: unset token if CSRF check fails (cherry pick from 26.0)

24-08-2026: 25.0.112
- Core: Update FPDI to the latest version in order to work with the commercial PDF parser #1545

10-08-2026: 25.0.111
- PR/Fix: Tree EntityLoader crashes when a node is destroyed during async load #1536
- PR/Fix: Custom fields broken for any entity whose clientName differs from its short class name #1534

06-07-2026: 25.0.110
- core / calendar: SSRF via webcal calendar subscription — fetchWebcalBlob() fetches user-supplied URL with no IP validation
- LDAPAuthenticator: also disable recovery email field when logged in using LDAP

30-06-2026: 25.0.109
- Core: APCu cache only clears entries prefixed for the groupoffice instance
- projects2: New setting for starting in "All projects"
- projects2: sort on manager possible
- core: CTRL + A to select all in GOUI
- Core: CTRL + A in search fields sometimes selected all grid rows instead of the search text

15-06-2026: 25.0.108
- reminders: Sanitize reminder input (Fixes XSS security issue)

08-06-2026: 25.0.107
- Tasks / Support: make priority sortable (cherry-pick from 6.8)

02-06-2026: 25.0.106
- Files: do not display portlets if a user has no main_access permission (cherry-pick from 26.0.x)

21-05-2026: 25.0.105
- Core: Fixed template parser failing to handle some if statements with variables containing math operators
- Filesearch: Fixed results not being filtered when using it as an admin

18-05-2026: 25.0.104
- Calendar: Fixed typeerror when importing ICS. Issue #1509

12-05-2026: 25.0.103
- Core: TemplateExpressionEvaluator in wrong place leading to incorrect PDF templates

11-05-2026: 25.0.102
- Core: fixed tick color for colored checkboxes
- Calendar: Lock icon is visible in calendar view when event is not public
- Tasks: don't auto subscribe all tasklists
- Savemailas: Disable saving file into Group-Office if no main access to files module
- Core: Replace eval() with an expression evalutator. Fixes RCE - GroupOffice TemplateParser eval() via Contact/labels
- Core: force Entity store reset when editing custom fieldset for ActiveRecord entity 

04-05-2026: 25.0.101
- Tasks: On migration subscribe to tasklists owned by the user
- Core: Fixed infinite loop when installation is disabled
- Supportclient: only show lists in new ticket dialog with at least CREATE permission
- Core: prevent ACL exception on saving tasklist that inherits ACL from another entity 
- Calendar: web ics file will only re-import if the fingerprint of the file has changed.
- Calendar: Option to add web calendar is only seen when the user is allowed to add / edit calendars
- NL/De translations
- Calendar: The event adapter is extensible from outside the Calendar module
- Calendar: Bug in yearview were were event before 12:00 would not be shown.
- Calendar: Added category block to mont /weeks print view
- Email: Adding multiple users at once to composer would not work for non-admin users.

20-04-2026: 25.0.100
- ActiveSync: Missing MSTZ function
- Email: Remove old code which had an authenticated stored XSS vulnerability
- Core: Validate user ID param when saving settings
- OTP: explicitly log username and IP upon wrong authentication
- Email: Do not show 'save to personal folder' button if no access to files module

13-04-2026: 25.0.99

- Files: Move to trash could accidentally remove selected tree folder instead of selection in the thumbnail view
- Files: Better validator for folder names for Windows compatibility
- Updated Japanese translations. Arigato HIRA Shuichi
- Calendar: Made human readable date for full day event end at the day before the technical end at 00:00 
- SaveMailAs: Saved email with a main body part that is not text will be displayed at attachment correctly

09-04-2026: 25.0.98
- Update GOUI version

07-04-2026: 25.0.97
- Workflow: make permissions depend on mayManage
- Core: log error in apache log when token invalid
- Files: fix 'Move to trash' in tree context menu

02-04-2026: 25.0.96
- Workflow: make permissions depend on mayManage
- imapauth: Fixed login problem for new users

31-03-2026: 25.0.95
- Core: Fixed login problem with history and permission check on acl ownerr

30-03-2026: 25.0.94
- Savemailas: Tasks in email list function always queried all linked e-mails
- Core: Reset entity store when opening account settings to avoid lots of changes requests
- Core: When changing tasklist owner changes change ACL ownership and add owner with manage permissions
- Core: add several filters to template parser
- Core: explicitly enable ActiveRecord models to be registered as entities
- Files: fix ACL error when trashing folder with subfolders (cherry pick from 26.0)
- Studio: fix generation of AclItemEntityCombo fields (cherry pick from 26.0)

23-03-2026: 25.0.93
- Calendar: new default/personal calendar for (new) users will give manage permissions to this user
- Calendar: events can be changed by users with `writeOwn` permission if there are participants but none of them is the owner

16-03-2026: 25.0.92
- Email: Possible to open ICS files without a personal calendar
- Core: Lithuanian translations! Thank you Mindaugas
- Files: fix error when removing from trash (cherry pick from 26.0)
- Files: make it possible to move folders with the same name to trash
- Addressbook: Fixed SQL Injection vulnerability in contact filters

09-03-2026: 25.0.91
- Projects2: fix editing single custom fieldset with template filter
- Core: Replaced unsafe MaestroError/php-heic-to-jpg lib with imagick PHP extension to support HEIF image files.
- Address book: Fixed contact sort order when showing names as  "lastname, firstname". Fixes #1219
- Core / Sync: prevent database exception when saving new user (cherry-pick from 26.0)
- Core / CalDAV: Compare dates with date time format for database. This fixes an issue with CalDAV where the datetime object is different in timezone but this has no effect in the database. Therefore the event wrongfully thought the start time was changed and the participant status was reset.
- CalDAV: etag was always immediately changed for new events leading to a resync after a first accept
- Core: Fixed bug where SSE and z-push would constantly clear the cached database scheme

06-03-2026: 25.0.90
- LDAP: Fixed LDAP authentication not work #1444
- Core: Fixed encoding issue after moving grid columns
- Core: Fixed Authorization bypass: IDOR in SmtpAccount/test, Calendar downloadIcs, DavAccount/sync + missing admin checks #1447
- Core: Fixed Authenticated Remote Code Execution via PHP Insecure Deserialization in `AbstractSettingsCollection`
- Core: Fixed Self XSS in GroupOffice Installer License Page (install/license.php)

02-03-2026: 25.0.89
- ActiveSync: Fixed battery drain issue caused by not being able to remove calendars.
- TimeTracking: calendar time tracking module would add wrong join resulting in duplicate changed during synchronization.
- Email: stay on same page when moving messages to spam (cherry-pick from 6.8)

28-02-2026: 25.0.88
- Core: Fixed xss vulnerability in external function handling
- Core: Fixed xss in installer
- Tasks: Fixed subscribe to task lists

24-02-2026: 25.0.87
- Core: Fixed xss vulnerability in external function handling
- Core: Fixed xss in installer
- Core: Fixed RCE vulnerability.

24-02-2026: 25.0.86
- ActiveSync Fixed issues with Z-push and v16.0 instanceid handling. Fixes Error in Z-Push/src/lib/request/sync.php at line 559: Class "GSync" not found #1426
- Calendar: Fixed display issue of read only events in the calendar
- Core: Fixed SQL injection vulnerability in deprecated code that's removed now

23-02-2026: 25.0.85
- Calendar: Appointment notifications will show the start time of the event.
- Calendar: Add participant field will auto add the email if it is valid but not entered yet. Invalid values will be cleated.
- Calendar: display correct time in linked event
- Core / email: fix a nasty issue with encoding in certain email attachemnets
- Startpage: Fix display of age in birthday portlet

18-02-2026: 25.0.84
- LDAPAuthenticator: enable and optionally enforce TOTP workflow (cherry-pick from 6.8.x)
- Calendar: enable Webcal import cron job by default
- Leavedays: fix user panel manager view
- ActiveSync: Fixed issue with TBSync creating events without organizer in shared calendars
- Calendar: Added start page widget
- Oauth: Correct wrong username in email account

09-02-2026: 25.0.83 
- MS Teams: meeting gets decription with meeting id, passcode and meeting options link. Teams event is also set with subject and meeting time
- Core: Fixed inserting links with Safari in email composer
- Core: fix pesky error when testing SMTP configuration

02-02-2026: 25.0.82
- Tasks: sort tasklist grid by name
- Core: fixed Security vulnerability Remote Code Execution (RCE)
- Core: Only allow http(s) protocols in httpclient for security reasons. Fixes SSRF and File Read in WOPI service discovery.
- Core: Remove debug and info from client with ctrl+f7 for security reasons
- Files: Remove url in link in FilePanel.js to avoid confusion with other links
- Finance: FinanceStatus::$color can be null
- Email: Fixed  RCE - Command Injection via TNEF Attachment Handler

26-01-2026: 25.0.81
- Address book: Gender field less prominent and shown in grid
- Core: Cron jobs no output buffering and debug memory
- Core: Exit with error immediately when config file can't be loaded. It hung endlessly on require.
- Core: New config options for mail debugging (mailerDebugHost and mailerDebugPort)
- Calendar: Fixed calendar load problem if a relation with id="0" was fetched. In this case modifiedBy was '0' after]
  migrating an ancient 4.0 version.
- Maildomains: rollback of permission changes in .80. Fixes issue #1411.
- Business: cascade managers when user is deleted
- Core: updated Italian translation. Thanks Alexander!

19-01-2026: 25.0.80 
- Core: Fixed deleting old unused browser client data
- Calendar: Unavailable resources cannot be scheduled again.
- Core: Make sure system groups exist
- Files: Stored XSS via Filename during File Open
- Maildomains / serverclient: play nice with each other
- Leavedays: cherry pick several bug fixes from 6.8.x
- Files: cherry pick from 6.8.x: allow file uploads through drag and drop when folder has create access

  13-01-2026: 25.0.79
- Serverclient: more foolproof method for generating base URL
- Core: ModifiedBy should not be set when no relevant properties were modified. Solves invalid modifiedBy in the calendar 
  where caldav users would modify the event by generating the vcalendar object
- Address book: More gender options in address book

06-01-2026: 25.0.78
- Z-push: older version was accidentally included.
- Tasks: Add projects3 filters only if the module is installed.

05-01-2026: 25.0.77 
- WOPI: Implement Save as for Collabora and Microsoft Office Online (didn't work on ssl with default port before)
- Core: Error in API docs generate script
- Email: Do not ask for oauth consent every time
- Core: Added welcome announcement with link to getting started guide

22-12-2025: 25.0.76
- Calendar: New users got a calendar but it wasn't automatically subscribed
- WOPI: Implement Save as for Collabora and Microsoft Office Online

19-12-2025: 25.0.75
- Calendar: Handle when the calendar item's start date can't be parsed.
- Calendar: Problem with events from the holoidays module.

15-12-2025: 25.0.74 
- Email: fixed reading email with a large base64 encoded resource while blocking external images
- Core: somewhat more helpful error reporting when user cannot be automatically imported from email
- Leavedays: will be shown in calendar again. broken since 25.0.67
- Calendar: save calendar user preferences, broken since 25.0.72
- Projects3: Correctly uninstall projects3 and overwrite when reinstalling.

08-12-2025: 25.0.73
- Calendar: Fixed various print issues
- Notifications: removed open_settings panel config. and do not open the panel when checker.js find a notification on boot
- Calendar: Add both created as Resource Group owner to the ACL of a newly created Resource
- Calendar: remove empty language file
- Maildomains: optimize migration script

04-12-2025: 25.0.72
- Email: get correct mime type for blobs. Not text/plain for text/csv for example.
- Core: OpenID server packages upgraded and added discovery to docker
- Newsletters: Fixed problem where mail wouldn't send with account from email module
- Files: Don't put folders with visible=false in the search results and correct root folders with invalid acl's in the db check
- Calendar: Replaced recurrenceID validation with quick fix for invalid recurenceId's from MS Exchange 2010

01-12-2025: 25.0.71
- Calendar: bug in update script

01-12-2025: 25.0.70
- Calendar: Workaround Microsoft Exchange Server 2010 sending an invalid recurrenceID
- Finance: Fix shoddy NL translation
- Calendar: Made it possible to integrate differnt video meeting providers
- Jitsimeet: Put into own module
- Microsoft Teams: New pro module to add MS teams links to calendar events
- Finance: Fixed margin not calculating in some rare cases
- OIDC: New open ID connect module that is suitable for any open ID server- 

24-11-2025: 25.0.69
- Core: fix composer dependency error
- Leavedays: fixed several errors in special leave budget flow
- Core: Fixed Stored XSS in Contacts Comments Section via Malicious SVG File Upload

24-11-2025: 25.0.68
- DE translations. Danke Daniel!
- Calendar: show private events as "Private" in caldav
- Calendar: permission check for deleting calendars in caldav
- Calendar: Enable syncToDevice only when it's your own calendar
- Calendar: Add event to calendars of invitees who are in the same system immediately
- Core: Serve insecure types (html, svg) as plain text to prevent Stored XSS
- Maildomains: Automatic mailbox creation not working (Issue #1384)
- Calendar: Fixed personal calendar combo not loading correctly when opened as admin
- Projects3: Show mine filter set too late
- Calendar: Improved month view
- Core: Fixed bug in search with names and - or _ in them.
- #1365 Add phone scope, extend user's attributes Thanks @michalcharvat
- #1368 set default editTB container width Thanks @michalcharvat

17-11-2025: 25.0.67
- Calendar: Select tasks for the calendar view if the due date is in the selected range.
- Maildomains: fix error when adding new maildomain, mailbox or alias #1382

13-11-2025: 25.0.66
- Calendar: Read private events as owner of the calendars (Fixed)
- Leavedays: single day leave days with time will show with time in the calendar.
- Calendar: Read only calendar items (leave days) do not have a context menu anymore.
- History: Remove entityId from search columns to prevent invalid mix of collation error when searching in the history log. Happened when searching on a non-ascii charater like ö.
- Support client: ~Ticket lists were not shown if you only had "Submit as customer" permission
- Support: Simplify setup by creating "Customer support" user group
- Finance: Fixed bug that finance didn't work without catalog and moved unit cost back to main row
- Core: Admins couldn't change user groups
- Core / Finance: Fixed if statement failing in templates when a string was quoted
- Calendar: Added new timezone finder that uses IntlTimezone::getIDForWindowsID()

10-11-2025: 25.0.65
- Calendar: Showing or hiding declined events. text label changed and work the first time. (without turning off and on)
- Calendar: The color of the birthday calendar was the same as tasks.
- Calender: The delete button in the EventDetail windows will decline if it is an invite
- Registration: Allow time registration on read only projects
- Core: Fixed history checking for map relations (like recurrenceOverrides in calendar events)
- Calendar: Exception in recurring event was reset to it's original date when the organizer received a status reply from a participant
- Calendar: Add more reminder options 1,2 and 7 days
- Core: Update material icons (Cherry-pick from 6.8)
- Email: add optional icon for linked email to message grid  (Cherry-pick from 6.8)
- Finance: Status report
- Finance: New executed at date
- Finance: Better label for invoicing 100% of order / quote

03-11-2025: 25.0.64  
- Calendar: Send event reminders by email when enabled in Notification settings.
- Calendar: fixed removal of scheduled reminders when event is deleted.
- Principals: when searching for principal they are no longer grouped by same email address
- Support: Fixed security issue where users could add comments to other people's tickets
- Email: Auto disable list-extended when command fails (Happens on strato recently).
- Core: consistent casting when trying to determine current userId
- Addressbook: address link will open OpenStreetMap instead of generating an inconsistently supported geo: URI
- Calendar: Send scheduling messages in the past.
- Calendar: Update participant scheduleStatus property and show it in the UI
- Core / Files: fix upload in FilesDetailPanel in case an entity was newly created.

28-10-2025: 25.0.63
- Calendar: Grouping bug in calendar fixed
- Calendar: Do not check availability for existing participants in existing events. They would also show as busy in the current event
- Tasks: Sort alphabetically in subscribe tasklist dialog

27-10-2025: 25.0.62
- Support: hotfix install script 

- 27-10-2025: 25.0.61
- Calendar: Resources request will be inserted and -if free- accepted uppon event creation
- Calendar: Fixed finding the organizer when the event dialog is opened the second time.
- Calendar: Allow event editing when user has WriteAll permissions but is not the organizer.
- Finance: Added article info button and discount option
- Calender: group calendar list by resource group name
- Serverclient: User adding didn't work anymore because of change in aliases
- Calendar: E-mail aliases from email accounts used for scheduling
- Calendar: Invitation mails are sent after closing client connection so the client continues faster and there are no timeouts.
- Core: Don't unset auth token cache on garbage collection because they are expired anyway
- Calendar: Decline when not organizer when deleting. Update participation status from context menu
- Calendar: Toggle visibility of declined events from main view
- Core: Fixed: Addressbook CSV import shows fgetcsv(): $escape parameter error #1362
- Calendar: Hide other calendars if you don't have module access. Related to https://github.com/Intermesh/groupoffice/discussions/1364
- Projects3 /Tasks: Add link to project from task detail

20-10-2025: 25.0.60
- Core: Fix dirty merge
 
20-10-2025: 25.0.59
- Calendar: User with writeAll permission to shared calendar can edit event they did not organize but are internal
- Calendar: Split view is now writeable (drag, drop, copy, paste, click-to-add)
- Email: Corrected save as filename
- Tasks: TypeError in /usr/share/groupoffice/go/core/orm/Property.php at line 1771: Cannot assign null to property go\\modules\\community\\tasks\\model\\Task::$alerts of type array
- Core: Retry jmap call on network failure (not extjs)
- Calendar: Added workweek / 5 days button
- Finance: Put date range on invoice when billing time
- Finance: Option to group line items by employee when billing time
- Calendar: tooltip always showed series description and location and not the patched one.
- Email: Out of office subject is configurable
- Calendar: List option prints current time period.
- Calendar: Fixed never ending loop in month print view
- Files: remove delete buttons
- Files: Fixed broken icons in thumb view
- Core: enable users with mayChangeUsers permission to add new users (backport from 6.8)
- Core: Disable email profile field when an authenticator is used

13-10-2025: 25.0.58
- Address book: Add zipcode and street in grid
- Calendar: Enable syncToDevice by default only for calendars you own / create.
- Email: Save messages to computer in this format: YYYY-MM-DD_HHMM_MAILADDRESS_SUBJECT.eml so you can sort them easily
- Support: grid column name title => subject and created by => customer
- Calendar: Fix new event from item dialog not loading editable dialog
- Calendar: Add info option to context menu to show read only view with links and comments. It's also printable.
- Calendar: Show counter on link button in edit dialog so it's visible that there are links
- Calendar: Cancellation of occurrences in a recurring series showed as strike-through instead of removed.
- Files: direct route to folder will open actual folder instead of parent
- Ldapauthenticator: Push entity changes while deleting users and groups in LDAP sync
- Core: Limit garbage collection operations and push changes between actions
- Core: Hide password fieldset when it can't be changed when using an authenticator method like ldap or imap
- Calendar: Include VTimezone info for outlook in meeting requests

06-10-2025: 25.0.57
- Calendartimetracking: set required modules
- Core: More PL translations and corrections
- Finance/mollie: Setup SEPA mandates manually
- Calendar: Improve meeting selection clarity by changing button text and hide body buttons inside group-office 
  (except for resources).
- Files: heic support in image viewer

29-09-2025: 25.0.56
- Calendar: Find participant by e-mail so that scheduling works better when you invite a contact that's also a user
- E-mail: Missing "None" label for in email composer templates menu. Related to issue #1343
- Calendar: Reply sometimes wasn't processed because of a case sensitive match
- Calendar: Add sender as participant when saving email as appointment 
- Project3: Save email as project fixed
- Core: Fix render bug in Ext multiselect fields #1345
- Calendar: Hide cancelled events
- Core: PL translations. Again: many thanks Krzysztof!

22-09-2025: 25.0.55
- Calendar: Added Views (selection of calendars in a choisen period with 1-click)
- Calendar: If the same event occurs in multiple selected calendars the week view will show them stacked.
- wopi: allow co-editing when file is locked
- onlyoffice: allow co-editing when file is locked
- Address book: replace deprecated maps: uri with geo: uri
- Calendar: Add Polish translations #1343 - Thanks Krzysztof!

15-09-2025: 25.0.54
- Calendar: cron job could add duplicate event because it didn't find the event already created by other means like 
  ActiveSync or the e-mail module.
- Calendar: Handle missing sequence
- Core: Fixed duplicate user groups issue
- Core: fix deprecated error in ActiveRecord Excel Import/Export (#1336)
- Support: (cherry pick from 6.8) more helpful email message upon failed IMAP import
- OnlyOffice: fix JWT error message
- OnlyOffice: fix stylesheet

09-09-2025: 25.0.53
- Core: Don't log cannotcalulatechanges exception as it's not a problem
- Calendar: Fix jistimeet JWT Authentication
- Core: Fixed handling of outlook invites in z-push / ActiveSync
- Email: Fixed issue: Sieve working with Docker-Mailserver? #1338
- ActiveSync: Send message MIME without processing if smime signed. Fixes: Users cannot maintain S/mime certificates / 
  Sending Smime from IOS broken #1337
- ActiveSync: Fixed Duplicate Entries via ZPush #1333


09-09-2025: 25.0.52
- Calendar: Fix Typed property go\\modules\\community\\calendar\\model\\Holiday::$region must not be accessed before
  initialization
- Calendar: Fix reply not being processed by gmail because prodid must be set to Group-Office's.
- Calendar: Make sure calendar store is loaded when handling invitations. Otherwise the status buttons 
  didn't appear or you could change status for the wrong participant
- Calendar: Favor the personal item over the shared ones when only displaying meetings merged
- Calendar: Respect freebusy permissions

08-09-2025: 25.0.51
- Calendar: Added fallback to user timezone if the timezone can't be determined
- Caldav: Sort personal calendar on top as Sabredav picks the first in the list for invites.
- Projects: Fixed issue where files and comments wouldn't display on project
- Calendar: Merge multiple regional holidays into one
- Newsletters: fix error in smtp workflow
- Files: make trash sortable by name, path, deletion date, deletedBy user
- Calendar: Background of unaccepted events not white but with opacity
- Calendar: Only show one calendar item of a meeting to avoid a very crowded view
- Time registration: Fix task list refresh when switching projects
- Caldav: When scheduling via caldav the event could end up in the wrong calendar if the invited
  e-mail matched another e-mail address using wild cards. eg. "bar@foo.com" could find
  "foobar@foo.com" because it searched using %bar@foo.com%.
- Calendar: Fixed: go\modules\community\calendar\model\Scheduler::handle(): Argument #1 ($event) must be of type 
  go\modules\community\calendar\model\CalendarEvent, go\modules\community\calendar\model\RecurrenceOverride given, 
  called in /usr/local/share/src/www/go/modules/community/calendar/model/Scheduler.php on line 46
- Calendar: reuse mailer for invites and allow 180s timeout. Improve error message ion screen if timeout occurs


02-09-2025: 25.0.50
- ActiveSync: Fixed Error in modules/z-push/backend/go/TaskStore.php at line 237: Typed property 
  go\modules\community\tasks\model\Task::$start must not be accessed before initialization
- Tasks: Added "Sync to device" option for ActiveSync and CalDAV sync

01-09-2025: 25.0.49
- ActiveSync: Fix error in scheduling request via mail and z-push. Fixes z-push sync email iOS more than one month
  #1324
- CalDAV: Optimized calendar query performance

01-09-2025: 25.0.48
- Calendar: Map cutype room to location. Fixes database error when cutype was 'room' in an invitation.
- Calendar: Sometimes events lost duration and suddenly spanned 2 days in the view.
- Caldav: Fixed sync issue with participants without name in recurring events
- Caldav: Be more forgiving with broken events. Omit broken event instead of complete failure. 
- Calendar: Required ActiveSync database columns are not created, no sync possible - after 25.0.41 #1327
- Calendar: Fixed copy & paste on the same day

28-08-2025 25.0.47
- Core: App::USER_MAILER event so calendar can send scheduling mails with user from address
- Core: Contacts showed in group member grid
- Core: Hide disabled users from Principal queries by default
- Core: Jumping scroll position on scroll load in autocomplete fields
- Core: Safer way to execute custom field functions

25-08-2025: 25.0.46
- Core: Cache busting for GOUI modules
- Calendar: Fixed holidays appeared every year
- Calendar: New users gets personal calendar if he has permissions for the calendar module
- Projects2: Custom column is sortable
- Projects2: Include sub projects in project report
- Calendar: Fix incorrect participants patch after migration
- Email: Don't match <link@domain.com> as xss threat
- Core/Support: Fixed incremental HTML encoding issue
- Serverclient: Fixed creating mailbox if first attempt of creating user failed with validation error
- DAV: Don't list all principals for privacy reasons
- Leavedays: fix manager check in user panel
- Core: Fixed duplicate request bugs on initital load of UI

19-08-2025: 25.0.45
- Calendar: Visible category filter depend on visible calendars instead of subscribed calendar.

19-08-2025: 25.0.44
- Core: Updated German translations. Danke Christopher K.
- Newsletters: prevent unhelpful Javascript error when a newsletter neither has a smtp or email account ID
- Calendar: fixed showing edit dialog when the user has writeall permission to the calendar but the calendar owner / current user is not the organizer.
- Calendar: Show regional holidays
- Calendar: New checkbox "Sync to device" on calendar edit dialog. To prevent syncing all subscribed calendars.
- Calendar: Affecting availability is now a checkbox. Events in shared calendars will only affect availability if the user is a participant. 

17-08-2025: 25.0.43
- Calendar: Fixed notifications that come from the cronjob and fixed that the cronjob and mail reading reprocesses invites every time.
- Calendar: Update time in now indicator
- Newsletters / Core: Speed up newsletter sending and saving of models with large "map" properties
- Core: Show unavailable modules so they can be removed
- Core: Convert mail addresses too in html editor
- Calendar: Added "Home" button
- Core: Use TEXT values for custom fields with lengths greater than 255 characters

12-08-2025: 25.0.42
- Calendar: bug with 12pm times becoming 12 hr later
- Calendar: Fixed some problems when GO timezone didn't match system timezone
- Calendar: 0pm -> 12pm
- Calendar: Some hyperlinks could be malformed
- Caldav: Fixed scheduling issue with recurring events
- Calendar: Private event shows as private in z-push 
- ActiveSync: avoid generating an organizer when there are no attendees

12-08-2025: 25.0.41
- Core: restored submodules groupoffice-core and z-push

11-08-2025: 25.0.40
- Calendar: Only subscribe personal calendars in new calendar migration to avoid an excessive list of calendars
- Calendar: Sanitize invalid URI's
- Newsletters: Fixed Error in /usr/local/share/src/www/go/core/acl/model/AclOwnerEntity.php at line 218: Typed property go\core\acl\model\AclOwnerEntity::$aclId must not be accessed before initialization
  when sending with an account from the e-mail module
- CalDAV: Sanitize event URI's in database.
- Calendar: Use correct date format in links
- Calendar: Print shows wrong week when week starts on sunday
- Calendar: Load correct calendars for user in system settings
- Calendar: 12am -> 12pm
- Calendar: updated time indicator every minute


08-08-2025: 25.0.39
- Addressbook / Carddav: Fixed: CardDAV / vcard: Improve compatibility by changing type=mobile to type=cell #1283
- Caldav: Fixed caldav not found error

07-08-2025: 25.0.38
- Maildomains: Fixed domains with no mailboxes not showing
- Calendar: Added confirm dialog to delete event
- Core: Fixed external function handlers like mailto: links
- Tasks: expand description, date and alert panels
- Files: Raise max filename size to 260 characters
- Calendar: Allow same date with full day
- ActiveSync: Fixed empty reminder issue
- ActiveSync: Sends scheduling messages now
- ActiveSync: Improved exception handling
- Timeregistration2: Fixed timer button

04-08-2025: 25.0.37
- Calendar: added customfields for calendar entity.
- GOUI: when SelectField was set to null the option item was not selected.
- GOUI: DateTime object will respect the users language and first day of the week.
- Calendar: ics export filename will be calendar+date+title instead of uid
- Finance: Payment should be verified / checked by default
- Core: Improved setting link on image in htmleditor
- ldapauthenticator: Fixed ErrorException in /usr/share/groupoffice/go/modules/community/ldapauthenticator/cli/controller/Sync.php at line 443: Trying to access array offset on value of type null
- caldav: Fixed: ErrorException in /usr/share/groupoffice/go/modules/community/calendar/model/CalDAVBackend.php at line 131: Undefined array key "color"
- caldav: Fixed: InvalidArgumentException in /usr/share/groupoffice/vendor/sabre/dav/lib/CalDAV/CalendarObject.php at line 58: The objectData argument must contain an 'uri' property
- maildomains: Fixed install error on mysql Database exception: SQLSTATE[42000]: Syntax error or access violation: 1101 BLOB, TEXT, GEOMETRY or JSON column 'publicKey' can't have a default value

14-07-2025: 25.0.36
- OTP: dialog would not popup when OTP setup is required.
- OTP: Code would not verify during setup of a new OTP token.
- Calendar: Event dialog will only make writeable calendars selectable.
- Calendar: The create first calendar dialog will popup if there are no writable calendars.
- Calendar: mayChangeCalendar is named "Create/Delete calendars", edit is allowed based on permissions. 
    A user with owner permission must also have create/delete permission on the module to delete a calendar
- Calendar: Fixed error when caldav server had acknowledged alerts
- Calendar: Fixed wrong day headers when your timezone is west from UTC
- GOUI: Implemented custom time picker to support 12 hour time format
- Tasks: Fixed are you sure close message on save
- Files: Fixed invalid deletion of file acl's in garbage collection
- Core: Fixed bug in garbage collection stopping on api keys
- Projects3: Fixed migration of billed status from projects2
- Projects3: Reset registrations billed state when invoice is removed
- Timeregistration2: fix timer button

08-07-2025: 25.0.35
- Core: Small fonts issue
- Core: 32 bit support, (Issue quota / postfixverwaltung #1272)

07-07-2025: 25.0.34
- Calendar: fixed 12-hour time format
- Calendar: fixed patchThisAndFuture trying to set modifier
- Core: fix generic spreadsheet import
- Newsletters: fix import new contacts

30-06-2025: 25.0.33
- Files: fix external link to folder in folder panel
- Support: new icon for link to prevent confusion with old tickets module
- Core / email: Improved converting url to anchors so text cursor won't jump to last line
- Address book: Contact color back in grid
- Calendar: Added copy/cut/paste to right-click menu of events
- Calendar: Delete full day event from weekview with Delete key works
- Calendar: Drag and drop full day event in weekview
- Calendar: Make calendar visible when new event is created
- Calendar: Fix weekview horizontal lines aligned for Safari.
- Calendar: When invites are inserted the calendar of the email account owner will be used.
- Calendar: If user has no default calendar selecter the invite will be safed in the first owned calendar
- Calendar: When updating invites all the calendars owned by the user will be searched for the event.
- Calendar: Added location to html of invite emails and fixed translation.

23-06-2025: 25.0.32
- LDAPServer: Fix primary key error

20-06-2025: 25.0.31
- Projects3: Improved finance integration
- Core: Upgraded SourceGuardian encoder to fully support PHP 8.4
- CalDAV: Fixed sync problem in tasks and calendar
- CalDAV: Added collections to sync a single calendar.
- CalDAV: Show sync error in the account dialog per account or per calendar.
- Core: Fixed cursor jump in Firefox
- Calendar: Fixed Windows scaling issues in weekview.

16-06-2025: 25.0.30
- Calendar: Fixed display issue in e-mail invite
- Core: Auto dismiss alerts for entities no longer known
- Timeregistration2: Tasks only querying in subscribed lists
- Core: PHP 8.4 compatibility
- Studio: patch generated models with type hinted attributes
- Studio: generate new models with type hinted attributes
- Files: Use load() instead of reload() otherwise it might retrash the files as it will send the last load param
- Core: All model properties have types so keys will always be a string according to JMAP spec
- Tasks/Core: Fixed invalid change event in tasklist combo where the tasklist name would be the value in the change event
- Tasks: percent complete render error when hidden
- Tasks/Support: Fixed comment load on new ticket / task
- Addressbook: City, state and country in grid
- Files: only display 'Share' button if any menu items available
- Core: Clearer label for 'allowRegistration' system setting
- Calendar: Added include in availability option for calendars with owner based default.
- Calendar: Added popup windows with event details when hovering over the event and a setting to turn them off.
- Calendar: Fixed render glitch when added new event in weekview before existing events.
- Calendar: Participant field description is now "Add participant or resource"
- Calendar: Added color column for calendar resources. remove add approve until it is supported.
- Calendar: Resource group owner will have manage permission to the resources in the group by default.

05-06-2025: 25.0.29
- Tasks: Sync subscribed tasklists and remove sync settings
- Comments: show principal name
- Leavedays: refactor notification code
- Core: module panels not visible to admins in user settings
- Core: Fixed custom fields loading problem in system settings
- Savemailas: Save link description when creating links
- Maildomains: Return sums as int to hopefully fix issue quota / postfixverwaltung #1272
- ActiveSync: Fix for all day events spanning an extra day

02-06-2025: 25.0.28
- Calendar: Custom fields not saved
- Core: TreeSelect was broken in GOUI

02-06-2025: 25.0.27
- Leavedays: fix status loop when disapproving leave day requests
- Leavedays: show number of open requests
- Freebusy: Fix non editable free busy permissions after user creation
- Supportclient: Fixed grouping in support lists
- Core: XSS error fixed in my account -> sync
- Core: Reflected XSS in Look and feel section of the application

30-05-2025: 25.0.26
- Core: Fixed store load error when using custom filters
- Address book: Removed duplicate action date in detail
- Calendar: removed displayfield() for description as it had some unexpected results when the description was overridden for an occurrence
- Calendar: New event without any changes wouldn't save anymore
- Calendar: all events disappeared in week view when deleting an event that has participants or is recurring
- Core: Stretch custom date fields so larger labels don't run out of the field
- Core: Fixed creating double user groups and duplicates will be removed.
- Addressbook: filter hasemailaddresses and hasphonenumbers work with false too
- Finance: Added "nextContractDate" to finance document model
- Core: Added dateAdd() and subtr() function to template parser

27-05-2025: 25.0.25
- Calendar: Show import button if calendar event is not a valid scheduling object
- Calendar: Show open calendar button on all invites
- Projects2: Find project tasks in time registration window

26-05-2025: 25.0.24
- Files: fix permission error when restoring file as end user
- ActiveSync: Z-Push problem fixed: z-push sync for notes and tasks #1289
- Newsletters: When setting max messages per minute to 0 it will send as fast as possible and doesn't default to 120 messages per minute
- Newsletters: When a sending limit is applied the sending time is now taken in to account too.

20-05-2025: 25.0.23
- Projects: Problem with loading project panel
- Z-Push: Created new Z-Push repository

19-05-2025: 25.0.22
- Core: Z-Push upgraded to 2.7.5 (With some patches from us).
- Files: Fixed opening file from link or search result

12-05-2025: 25.0.21
- Core: fix database error in disk space calculation cronjob
- ActiveSync: Fixed error in calendar sync because ownerId was changed to getOwnerId()
- CalDAV: Fixed error in calendar sync because ownerId was changed to getOwnerId()

08-05-2025: 25.0.20
- Core: Fixed: Blind Stored XSS in Phone Number Field Enables Forced Redirect and Unauthorized Actions
- Core: Fixed:  DOM-Based XSS in all Date Input Fields Allow Arbitrary JavaScript Execution
- Core: fixed Stored XSS in Tasks Comment Section
- Files: Fixed: Group-Office vulnerable to path traversal Vulnerability ID: JVN#23673287
- History: Fixed cross site scripting vulnerability JVN#30520482, JVN#87138325 and JVN#72111431
- Email: fix deprecation error
- ActiveSync: Fix broken utf-8 when recreating MIME for Z-push
- Comments: use translations for tasks feedback
- Core: Reset create link button on close so it won't fail when dialogs perform an async task before opening. This happened with documents in finance.
- Finance: Add payment due date to Zugferd invoice
- Addressbook: Filter ICD combo by selected country from address


25-04-2025: 25.0.19
- Maildomains: Wrong quota display and cleaned up code

15-04-2024: 25.0.18
- Files: Disable new webdav locking by default to test it more. can be enabled with $config['webdavEnableLocks'] = true;

14-04-2024: 25.0.17
- Files: If files on disk match the entity path eg. addressbook/Public/contacts/A/Albert Foo/ then it will be connected by the database check.
- Address book: Option to hide index character and icon to show more contacts on screen
- Address book: update action date form detail view
- Core: Use geo: https://en.wikipedia.org/wiki/Geo_URI_scheme for address links so user can choose the maps app
- sync: workaround for Z-push error SyncObject->Check(): object from type SyncMail: parameter 'to' contains an invalid email address 'undisclosed-recipients:'. Address is removed.
- tasks: correct invalid state where due is before start date
- Core: Updated German language thanks to the University of Greifswald

08-04-2025: 25.0.16
- Demo data: Longer timeout so it won't time out after 30s.
- Tasks: Default color for task lists
- Files: fs_trash folder was missing for some users

08-04-2025: 25.0.15
- Calendar: Upgrade errors if files not installed part 2

08-04-2025: 25.0.14
- Maildomains: Cannot create Alias #1255
- Calendar: Upgrade errors if files not installed
- ActiveSync: Was still not fixed.

08-04-2025: 25.0.13
- Files: If you had files module installed but disabled the upgrade failed
- ActiveSync: Wrong lib included which made sync fail

07-04-2025: 25.0.12
- Maildomains: Fixed bug in dialogs not splitting user and domain
- Maildomains: Fixed bug in checking max aliases and max mailboxes
- Webdav: Creating new files was broken
- Studio: fix creator and modifier names in grid
- Core: refactor old calendar event models out of system tools

01-04-2025: 25.0.11
- Core: fix order of database migrations
- Studio: automatically patch modules to 25.0 code base
- Core: fix multiple upgrade errors
- Core: fix theme colors

25-03-2025: 25.0.10
- Calendar: Fixed install on MySQL 8
- Calendar: Auto install on fresh install
- Core: Catch database exception in legacy session handler to catch the case where a session exists but the
  database is not installed yet. Reported in issue #1242.
- Fixed exception in database check. Reported in issue #1242.
- Supportclient: add 'select all lists' checkbox to sidebar
- Finance: When duplicating quotes or invoices etc. default to the same book
- Finance: Optimized database index
- Core: Optimized database indexes for core_change, search.
- ActiveSync: Optimized notification queries
- Core: Updated German translation thanks to University of Greifswald

18-03-2025: 25.0.9
- Core: Build error
- Core: maximum call stack exceeded error

18-03-2025: 25.0.8
- E_mail: Save mail as project
- E-mail: Save mail as appointment
- Calendar: Create and browse links from event dialog
- Calendar: Fixed unsubscribe from calendar
- Core: Color picker render issue

10-03-2025: 25.0.7
- Calendar: fix cancellation event
- Time zone fix
- Phpstan
- Create link button
- several updated dependencies

06-03-2025: 25.0.6
- Calendar time tracking build problem fixed

03-03-2025: 25.0.5
- Calendar time tracking module
- Tasks / Support: Easier task dialog

18-02-2025: 25.0.4
- Many bug fixes and tweaks
 
27-01-2025: 25.0.3
- Calendar: CalDAV Client module added so you can add external caldav calendars
- Project3: Module was missing

10-01-2025: 25.0.2
- Calendar: Calendar didn't load in Docker version
