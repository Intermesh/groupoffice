28-12-2026: 26.0.73
- Forms: Security: A user with only read permission on a form could get the personal link of a participant and submit the form as that person. Only the participant and users with write permission on the form can get the link now
- Newsletters: Fixed: A newsletter sent to an empty address list couldn't be opened, and newsletters created after it were not sent
- Core: Security: We ran a security audit of the whole code base, including the business and pro modules, and fixed the problems it found. Upgrading is recommended. You don't have to change any settings, but some things work differently:
  - Changing e-mail and PDF templates requires manage permission on the module, or in Finance on the book or business (write permission on a debtor profile). Newsletter templates can still be changed by every user of Newsletters. Check your invoice templates for changes you don't expect
  - Moving files and folders requires create permission on the destination and delete permission on the source, also with WebDAV
  - The password of an e-mail account must be entered again, or OAuth2 authorized again, when its host changes
  - A login with OpenID Connect or OAuth2 is only linked to an existing account when the provider says the e-mail address is verified
  - Changing a workflow process requires write permission on it, and action types are for administrators only
- Core: Security: A script in an HTML custom field could get past the HTML sanitizer and run in the browser of another user who edits the item. Reported by Ugur Celik #38533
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
- Core: Fixed login problems when GroupOffice runs on a domain and also on its subdomains, like example.com and test.example.com. Update all these installations, and log in or out once on the main domain to remove the old cookie #1671
- Core: Fixed: An error in the system settings of one module removed "System settings" from the menu
- Core: Fixed: An installation that stopped halfway was seen as complete. GroupOffice now refuses it, and an error in one module no longer stops the installation of the others
- Support: Fixed: Administrators didn't have "System settings" in the menu when Support was installed without the E-mail module
- Projects: When a user who may not see the rates of an employee adds that employee to a project, the server fills in the rates
- Files: Fixed: Moving a folder to the trash, or to another folder under a new name, could swap or rename a folder with the same name in the destination
- E-mail: Fixed an error when opening a message that contains an invalid character code #1669
- E-mail: Fixed: The rest of a message was not shown after a </div> too many in the HTML #38533

28-12-2026: 26.0.72
- incomplete release.

24-12-2026: 26.0.71
- Comments: Security: Any user with access to the comments module could see that an item they have no access to has comments, how many and their ID's. The text, author and date were not visible. Only comments the user may read are found now. You don't have to change any settings. Reported by kta1kri (GHSA-7r39-pfj2-g9x7)
- Support: Security: A customer could get the ID's of the tickets of other customers in the same support list by changing the request. Only their own tickets are found now. You don't have to change any settings
- Billing: Security: Any user with access to the billing module could read data from the whole database, such as the invoices of other books, through the income export and the monthly invoice export. The year and month are now only accepted as numbers. You don't have to change any settings
- Core: Security: A link starting with "go:" in the old detail panels, such as tickets, could run JavaScript in the browser of the user who clicked it. These links were not used anymore and don't run code now. You don't have to change any settings
- Forms: the reminder was also sent to participants who had already submitted the form #38530
- Core: Security: A user who may change an item, like a contact or a task, could give it the files folder of another item through the API, and then read or delete the files in that folder. The files folder of an item can't be set through the API anymore. No configuration is needed.
- Core: Security: Somebody without an account could take over the account of a user, also of an administrator, with the "lost password" form. The link was sent to a look-alike of the user's address, like john@exämple.com for john@example.com, which can be a domain of somebody else. The link is now only sent to the address of the user itself. You don't have to change any settings #38532. (Reported by Zackary Loevseth)
- Core: Security: A login with OpenID Connect or OAuth2 could be linked to an existing user whose e-mail address only differs in accents. This is now refused #38532
- LDAP Authenticator: Security: An LDAP account could take over a user whose e-mail address only differs in accents. The account is now skipped with a message that names both addresses #38532
- IMAP Authenticator: Security: Somebody with a mailbox on the IMAP server could log in as a user whose username only differs in accents, like jöhn@example.com as john@example.com. This is now refused #38532
- S/MIME: Security: The public certificate of a contact could be replaced by, or a message encrypted with, the certificate of an address that only differs in accents. Each address now has its own certificate #38532
- LDAP Authenticator: Security: The group sync could add a user to a group whose username or e-mail address only differs in accents from the LDAP member. Only an exact match becomes a member now #38532
- Address book: Security: Any user with access to the address book could read data from the whole database, such as password hashes, through the search for duplicates. It only accepts existing fields now. Reported by Michal Charvat (GHSA-46hm-q6g5-9jv7)
- Custom CSS: Security: Any user with access to the module could save JavaScript that runs in the browser of every user. By default only administrators have access. Saving now needs the manage permission of the module. Check these permissions if other users than administrators maintain the CSS. Reported by Michal Charvat (GHSA-p5pg-xpr3-c2p3)
- E-mail favorites: Security: Users could get the ID's of the favorite folders of other users. Reported by Michal Charvat (GHSA-w3f9-29vj-f2x3)
- Sieve: Security: Users could read the e-mail aliases of accounts of other users, and an error returned internal details of the server. Listing aliases now needs manage permission on the account. Reported by Michal Charvat (GHSA-pp6m-8mv7-pqm3)
- Site: Security: Users with access to the module could read, change and delete the content and menus of every website, and visitors of a website with a search page could delete content. The permissions of the website are now checked: read to view, write to change and delete to remove content. Check the permissions of your websites if users can't edit them anymore. Reported by Michal Charvat (GHSA-q89m-ff7r-6qcf)
- Core: Security: A user who may only read an item, like a shared e-mail account or folder, could change it by adding an internal property to the request, and a user with write permission could make themselves the owner. This applied to all modules that use the old framework. These properties are now ignored

22-12-2026: 26.0.70
- Contracts: Creating or opening a contract failed with "Cannot read properties of null (reading 'decimals')" in the browser console, because the module settings were missing

21-12-2026: 26.0.69
- Multi instance: A hostname like "-.example.com" is refused. Every part between the dots must start and end with a letter or digit
- Quicktimeentry: translate 'Quick entry' button
- Quicktimeentry: hide button if user has no access to module
- Calendar: A reminder relative to the end of an event was saved as relative to the start. CalDAV clients now also get and send RELATED=END
- Core: Expired reminders, like a reminder of a calendar event that has ended, are no longer shown at login while they wait for the nightly clean up #1666
- Calendar: A reminder that is shown after the event started, for example at the next login, says "Started: ..." instead of looking like a reminder for an upcoming event #1666
- Calendar: A reminder at a fixed time, for example from a CalDAV client, expires when the event ends like other reminders #1666
- Calendar: Setting a reminder at a fixed time through the API failed
- Calendar: The split view scrolls when there are many calendars. Every calendar shows up to 5 events per day and "+ x more" for the rest
- Calendar: When composing a view, the calendars are sorted by name, a click on a row no longer deselects the other calendars and a checkbox selects all calendars. The split view also shows the calendars sorted by name
- Projects: When invoicing hours, the invoice line and the attached time registration PDF are in the language of the customer set in the address book
- E-mail: A timeout or failure connecting to the IMAP server shows a clear message with the server and port instead of a PHP error, and a server that doesn't respond fails after 10 seconds instead of 70
- WOPI: When two users edited a document together in Collabora Online, it could turn read-only with "Readonly session" and stay locked after it was closed #38382
- WOPI: GetLock returned no lock ID for the own lock and refused a co-editing user, which could break editing together in Office Online #38382
- Mail domains: Deleting several mailboxes or aliases with the delete button of the selection toolbar failed
- Core: Selecting a protocol is now mandatory when creating an app password. Without a protocol the app password could not be used #37713
- Automation: Fix foreign key
- OnlyOffice: Security: a file name with a quote ran a script in the editor page of everyone who opened the file. Any user who may add files to a shared folder could choose such a name.
- Leavedays: Security: users could see the leave days and year summary of any employee, and a user who only manages their own leave could delete the leave days of any employee.
- Multi instance: "Login as administrator" showed the login screen of the instance without a message when its primary administrator (user ID 1) was disabled. It now tells you so.

14-12-2026: 26.0.68
- Email: Viewer and composer use a sandboxed iframe so future XSS vulnerabilities can't use any scripts.
- Announcements: Users without access to the Announcements module no longer fill the error log with denied core/multiRequest entries #38483
- Calendar: Collapse the categories in the side bar with the arrow button next to them. The calendar remembers it the next time #38482
- Core: After logging out and in again, GroupOffice opened the module that was open before logging out instead of the start module from the account settings #38481
- Core: Install GroupOffice from the command line with `cli.php core/System/install --adminEmail=... [--license=... --url=...]`. The administrator gets a random password unless you pass --adminPassword
- Multi instance: `cli.php community/multi_instance/Instance/reset --name=<host> --confirm=<host> [--demo]` replaces an instance with a new installation, with the demo data when you pass --demo. All its data is removed; the license, URL, language and e-mail address of the administrator are kept. Run it from cron to refresh a public demo every night. With --demo the pwned module is disabled, so visitors aren't forced to change the public demo passwords
- E-mail: The MCP tool email_query timed out on a search in the text of a large folder, like "Sent", because the mail server reads every message for it. The search now stops after 20 seconds with advice to search by sender, recipient, subject or date range instead. Enable full text search (FTS) on the mail server to make text searches fast
- LDAP Authenticator: When two LDAP accounts had the same e-mail address, the sync and the login of the second account took over and renamed the user of the first one. The account is now skipped with a message that names both accounts. Give each LDAP account its own e-mail address #1664
- Files: Fix legacy model support in folder check.
- E-mail: AI assistants connected through the MCP server can read e-mails that are linked to items, like tasks and contacts, with the new tools email_linked_get and email_linked_attachment. They don't need access to the mailbox the message came from: who may read the item may read its linked e-mails. The key must be allowed to read links and the entity of the item
- Files: AI assistants connected through the MCP server can read the text of the content index ("Content preview" of the filesearch module) with the new tool files_content, also of scanned PDFs that were OCR'd #38420
- Privacy: the contact detail view stayed empty when the privacy settings were never configured #38474
- E-mail: Lists in mails from Word and Outlook showed "<![if !supportLists]>" and "<![endif]>" as text before every item #1641
- Core: When the folder of an enabled module was removed, every page and also the upgrade failed with "Failed to open stream", so the installation couldn't repair itself. The module is now skipped, and the upgrade disables it #1658
- ActiveSync: Saving a contact on a phone changed its empty fields, like the prefixes, middle name, suffixes and job title, from an empty text to no value, so the history listed them as changes #1656
- History: Saving an item without changes, like a contact from a phone, added an "Update" entry with an empty list of changes. These are no longer logged. Changes of the sharing still are, and a change of the owner is now logged with the old and new owner #1656
- History: The details of a change showed "<i>null</i>" as text and showed text with a date in it as only that date #1656
- Core: The "Generate password" button always made a password of 12 characters, also when the minimum password length in the system settings is higher. It now makes passwords of at least the minimum length #1659
- Mail domains: The cleanup script for removed mailboxes (`cli.php community/maildomains/Script/cleanup --dryRun=0`) moved every mailbox to the trash folder, also those that still exist. It now only moves mailboxes that were deleted, leaves the temporary folder of `correctMaildirPaths` alone, must run as root and makes the trash folder readable for root only. Run it without `--dryRun=0` first to see what it will do
- Address book: Importing contacts or opening a vCard from an e-mail or file into an address book without create permission gave an unclear error. It now says you don't have create permissions for this address book
- Calendar: Users could no longer change or delete a private event they created themselves in a calendar of someone else, like a group calendar that belongs to an administrator. The creator of a private event now sees its details and can change and delete it again, as long as they may read the calendar. Others still only see the time #38473
- Calendar: Security: ActiveSync phones still got the title, description, location and participants of private events in calendars of others, and could change, move and delete them. They now get the time only, like the web client and CalDAV, and changes made on the phone are not saved. The upgrade sends private events to phones again, so they get the right version #38473
- SMIME: sending a signed or encrypted e-mail could fail with an unexpected error after a while. GroupOffice now asks for the certificate password again #38462
- E-mail: Subscribed shared folders were missing from the folder tree when the mail server did not return their parent folder #38467
- Email: "Check database" didn't repair the permissions of saved e-mails that were linked to a ticket or a folder #38444
- Core: Syncing many changes at once failed after the first page, so clients loaded all data again, and a page could come back forever when sharing changed at the same time #1661
- Core: An export of items with ids you can't read showed which of those ids exist: a missing item gave another error than an item you have no access to, and an unreadable contact could add columns. Both now give "The item was not found" and only items you can read add columns #1660
- Core: Files of attachments and uploads stayed on disk forever when the save that stored them failed or was rolled back. They are now removed when the transaction ends. `cli.php core/System/checkBlobs --delete` now really deletes the files without a database row, only those older than `--minAgeHours` (default 24) #1644
- Start page: The welcome message links to the getting started guide at www.group-office.com/docs/latest instead of readthedocs.io, and says GroupOffice instead of Group-Office. The upgrade also fixes the welcome message that existing installations stored when they were installed, unless it was changed
- Finance: "Company no.:" wrapped to two lines in the company details of the default PDF templates. The label column is wider in the templates of new books
- MCP: The module is installed by default on new installations with a GroupOffice Pro license, and every user may connect an AI assistant. The assistant only reaches what the user can see and the entities picked for its key
- Core: The demo data tells one story: a fictional web agency, "Lakeside Digital", with its team, customers, projects, meetings, tasks, booked hours, invoices, a support contract and support tickets that belong together. All dates are relative to the moment the demo is generated, and the team gets access to the business modules it uses. Generate it with `cli.php core/System/demo`
- Contracts: The contract book that is created on install made its invoices in the quotes book instead of the sales invoices book
- MCP: AI assistants that can run commands, like Codex and Claude Code, can save the original file of an e-mail attachment or other file with the new create_download_url tool. It gives a curl command and the SHA-256 checksum to check the download against. The URL works once, for 5 minutes, at most 50 MB, and read access to the item is enough. email_attachment returns the SHA-256 checksum too
- LDAP Authenticator: The "birthday" key of the ldapMapping config sets the birthday of the user's contact, for example `'birthday' => 'extensionAttribute1'`. It accepts a date like "1980-01-31", an LDAP GeneralizedTime like "19800131000000Z", or a function that returns a DateTime #1650
- LDAP Authenticator: The "addressType" key of the ldapMapping config was ignored, so addresses from LDAP got no type
- Calendar: A resource that was added to an existing event wasn't accepted automatically when its resource group has "Auto-accept available resources" on. This only worked when the event was new or its time changed #1646
- Calendar: When invitations were sent, the e-mail about an automatically accepted resource booking looked like a request that still had to be answered: a new booking had "(updated)" in the subject, and the e-mail didn't show that it was accepted. Accept is marked now, like on the invitation page #1646
- E-mail: A mail server that took longer than 10 seconds to answer the login, like Dovecot setting up a new mailbox at its first login, gave the error "Authentication failed" while the password was right. This happened when creating a user with a mailbox (Server client module): the mailbox was created, but its e-mail account wasn't. GroupOffice now waits up to 60 seconds for the reply to the login, and reports a server that doesn't answer or closes the connection as such instead of as a wrong password
- Projects: An invoice made from a project keeps the buyer reference of the customer as reference, like the Leitweg-ID. Customers without buyer reference still get the project number and name
- Finance: Converting a quote, or invoicing a percentage of it, keeps the reference instead of replacing it with the quote or order number. The reference is the buyer reference of e-invoices, like the Leitweg-ID. The new document is still linked to the quote
- Finance: ZUGFeRD e-invoices with reverse charge VAT had the VAT rates of the lines while the total had no VAT, so the VAT breakdown didn't add up. They have VAT category "reverse charge" (AE) with 0% now, like UBL e-invoices
- Finance: A ZUGFeRD credit note refers to the invoice it was made from, like the UBL credit note
- Finance: ZUGFeRD e-invoices were always in euro. They have the currency of the book now
- Finance: ZUGFeRD credit notes had type code 84, which XRechnung doesn't accept. They're credit notes (381) with positive amounts now. A discount line has a negative quantity instead of a negative price
- Finance: New field "Purchase order number" on documents. ZUGFeRD and UBL e-invoices include it as order reference, so the customer can match the invoice with its order
- Finance: ZUGFeRD and UBL e-invoices include the greeting of the document as note
- Address book: New field "Buyer reference" on contacts, for the reference the customer wants on its invoices, like the Leitweg-ID of German public authorities. Finance fills it in as reference of a new document, and ZUGFeRD and UBL e-invoices use it as buyer reference when the document has no reference
- Finance: ZUGFeRD e-invoices: the seller address was "-- missing --" when the contact of the business had an empty address before the real one. The first filled-in address is used now, and the e-invoice asks for an address of the contact of the business when it has none
- Finance: Payment means "Not specified" gave the invalid code 0 in ZUGFeRD and UBL e-invoices. It's SEPA credit transfer (58) now
- Finance: ZUGFeRD e-invoices include the reference of the document as buyer reference (BT-10), like UBL e-invoices, the name, phone and e-mail of the seller, the e-mail addresses of seller and customer, the contact person of the customer, the payment reference and the delivery date (the invoice date when no delivery date is set)
- Calendar: New system setting "Enable birthday calendar" (on by default). When it is off, the birthday calendar is no longer shown in the calendar
- Reminders: Security: A user with access to the Reminders module could still delete or change the reminders of events and tasks of other users, and then read them, through the grid delete and the save of several reminders at once. Only reminders made in the Reminders module can be deleted there now, and saving several at once was removed because it was not used
- Core: users without access to the E-mail or Files module no longer fill the error log with denied core/multiRequest entries #38459
- Finance: UBL e-invoices follow Peppol BIS Billing 3.0, so they can be sent through a Peppol access point like eConnect. The seller and customer are identified by their Chamber of Commerce (KvK) number, or else their VAT number, so fill these in on the contact of the business and of the customers. The debtor number of the customer is included as its identification. A credit note refers to the invoice it was made from. Credit notes, reverse charge VAT and 0% VAT now give a valid file, and the totals add up
- Finance: Download a sales invoice or credit note as UBL e-invoice from the menu of the document
- Finance: Invoice lines with a VAT rate but without a selected VAT rate, like lines created through the API, were all added to one VAT total on the PDF, with the amount of the first rate. Each rate now gets its own VAT total
- Finance: With "Attach UBL" on a book, the UBL e-invoice is only attached to the e-mail of B2B documents, not of consumers. When it can't be made, for example because the customer has no Chamber of Commerce number, VAT number or e-mail address, the e-mail is created without it and a warning says why
- Finance: Security: A user who may change payments in one business could link a payment to an invoice of another business and so mark it as paid. The invoice of a payment must now belong to the business of the payment. A payment also takes its business and customer from its invoice when they aren't given
- Finance: Requesting only the total, status or address of documents through the API, like an AI assistant does, returned a total of 0 and the status "draft". They are now calculated correctly
- Finance: A purchase invoice got the due date of the payment term in the debtor profile, also when a due date was given, like through the API. The given due date is now kept. Without one, and when only the date of the invoice is changed, the payment term is still used
- MCP: Security: AI assistants with write access can upload a local file, like a PDF, through a new upload URL (/api/page.php/business/mcp/upload/...) instead of sending it through the model. The create_upload_url tool makes the URL; it works once, for 5 minutes, only for MCP keys that may change something, and checks the key and its user again when the file is sent. At most 5 MB
- Core: An API request can refer to an item created by an earlier call in the same request with "#<client ID>", like creating a supplier and an invoice for it at once (JMAP creation ID references)
- Core: Saving an item through the API with a value of the wrong type, like a text for an ID, failed the whole call with a server error. Only that item now fails with an "Invalid value" error for that property, and the other items of the call are saved
- MCP: AI assistants use fewer tokens: describe_entity returns about half as much, changes only return the new IDs and the values that the server saved differently, and a change can be read back in the same call
- MCP: AI assistants have instructions for booking a purchase invoice and registering its payment
- Finance: The migration from the billing module also migrates the PDF templates of each book, with their logo, stationery paper, address columns, item columns, closing text and payment conditions. For each language, the template that was used for the most orders becomes the default of the finance book. The others can be chosen when creating a PDF. A default template that was already changed in the finance module is kept, unless you run the migration with --replaceDefault=1. An alert lists what couldn't be converted, like the "Extra" address field, so check the migrated templates in the preview. For a book that was migrated before, migrate its templates with: php cli.php business/finance/Migrate/templates --sourceBookId=<billing book ID> --financeBookId=<finance book ID>

07-12-2026: 26.0.67
- Calendar: Invitations with several events, like the reminders of Zoom Events with an event per conference day, added another copy to the calendar each time the e-mail was opened, and only the last day was added. Each day is now added once as its own event. Existing copies are not removed #38417
- Calendar: The "Scan e-mail for invites" task could process unread invitation mails again, because a user without new mail got the position of the previous user in the run. Updates and cancellations could then be applied again
- Core: Items deleted in another browser, on another device or by a background job stayed visible in open views until the page was reloaded. They now disappear right away
- Calendar: Invitations from outside GroupOffice were saved again as a copy each time the invitation e-mail was processed or the organizer sent an update, and cancellations were ignored. This happened when the "Personal calendar" in the calendar settings is a calendar owned by someone else, like a shared or team calendar. Existing copies are not removed #38417
- Calendar: Adding an invitation from an e-mail to the calendar failed with "This event already exists" when the event was in a calendar of a colleague that is shared with you, but not in a calendar you own. The window now opens the event in that calendar, so you can respond to it there #38431
- Calendar: A recurring event could be missing in CalDAV apps when the calendar also had a copy of one of its occurrences with the same ID, made by an older version. The app got the copy instead of the series #38417
- Comments, Notes, Reminders: Text that only mentions a script, like pasted code with "<script>" or the words "javascript:", was refused with "You're not allowed to use scripts". It is now saved. Scripts and event handlers in the HTML are still removed/resu
- Support: An API user that creates a ticket for a customer, like a support form on a website, can add the customer's message as the first comment with mailStatus "received". The customer is then the author and the message isn't mailed to them, like a ticket that was sent by e-mail #38425
- Core: Creating an item through the API that you may create but not read gave the error "Item was created but not found?", although it was saved. Clients then created it again. The API now returns only its ID
- Calendar: The window with the exceptions of a recurring event didn't scroll, so only the first exceptions could be seen. "Excluded" and "Override" in that list are now translated #38417
- Tasks: A user without access to the tasks module got a server error instead of the message that they don't have access to the module
- Support: Security: a customer could create a ticket in the name of another customer or contact through the API, so the replies of the agents were mailed to that person. Customers can now only submit tickets for themselves; agents and users with create permission on the support list can still create tickets for others #38425
- Finance: added an optional Payment means column to the document grid #36553
- Calendar: fix 'access denied' error in case a user does not have access to the comments module
- Calendar: CalDAV apps showed only one of the occurrences of a series that you were invited to without the series, for example when an organizer in Outlook moved occurrences one by one. All of them are now sent to the app together. DAVx5 on Android may still show only one of them #38417
- Tasks, Support: The "Assign me" button also shows when someone else is responsible, as "Take over", so you can take over a task or ticket
- Files: A file opened in Office through WebDAV, WOPI or OnlyOffice still showed as locked after its lock had expired, for example when Office didn't unlock the file when it was closed #38430
- Files: AI assistants can get the folder of a project of the projects module (projects2) and of items of other older modules with the MCP tool files_entity_folder. It only accepted items of newer modules, like Project3 and Contact #38420
- Files: New MCP tool files_search: AI assistants can find folders and files by words in their name or path, like the name of a project, instead of only by folder ID. Matches in the name come first #38420
- Supportclient: 'Show completed' filter will filter out canceled and failed tickets as well.
- Projects2: Replace GOFS with extensions via a module
- E-mail: sending with a read notification failed with "Invalid header name or value" when the sender had a long name with non-ASCII characters, like Cyrillic #38444 
- Core: sorting the links of an item on "Name" failed with "Unknown column 'to'" #38444
- Core: Sending with an SMTP login to a server that doesn't offer authentication gave "Could not authenticate". The error now says to turn off authentication, or to set the encryption to TLS when the server only offers authentication on an encrypted connection. GroupOffice 6.1 skipped the login in this case: after upgrading, turn off authentication for accounts that send through a relay that accepts mail without a login #38444
- Tasks: Deleting a task list left the search results, links and files of its tasks behind. Deleted tasks could still be found and selected as a link target until the nightly cleanup, and their files were never removed. This also applies to support lists #38444
- Business: Deleting a contract book, project book or form book left the search results, links and files of its contracts, projects or forms behind. Address lists and boards now also remove their newsletters and cards in a way that synchronizing clients notice #38444
- Calendar: Deleting a calendar left the search results and links of its events until the nightly cleanup #38444
- Finance: Deleting a book left the search results, links and files of its documents behind #38444
- Finance: Debtor profiles and their actions stayed behind when their business was deleted. The upgrade removes those that are left #38444
- Business: Deleting a business with payments that don't belong to one of its documents gave a database error. It's now refused with a message to delete those payments first #38444
- Business: Deleting a business failed when the finance module wasn't installed. Its catalog articles are now deleted completely, with their search results, links and files #38444
- Kanban: Deleting a task list with several tasks only removed the card of the first task from boards #38444
- Files: Office files with macros, like .xlsm, .docm and .pptm, were downloaded with the content type of the same format without macros #38444
- E-mail: Rebuilding the search cache gave an error for every saved e-mail whose linked item had been deleted. These are now skipped. Run "Check database" to give saved e-mails that are still linked to other items the permissions of one of them, so they can be found again #38444
- Core: Rebuilding the search cache stopped with "Entity type with id ... not found" when there were comments on items of a module that no longer exists, for example after an upgrade from 6.x #38444
- Core: Deleting items with files is faster, because their folders are removed after the response #38444
- Core: Scheduled jobs of a disabled module no longer run, like the DNS check of the mail domains module. They run again when the module is enabled #38444
- Maildomains: Upgrading from 6.x no longer enables the mail domains module when the old postfixadmin module was disabled #38444
- Files: GOTA (edit files locally with Java Web Start) has been removed. It stopped working in 26.0 because of a security fix that binds the session to the access token of its user. Use the assistant to edit files locally #38444
- Core: Use configured PDF font in header and footer too
- Core: The uptime check api/up.php now checks that the data folder can be written to. It wrote to the temporary folder twice. A failure to read the free disk space is logged as such, and the log says which folder is full
- Core: Radio buttons shown as a row of buttons, like Busy/Free in the calendar event dialog, didn't fill their field and had a thicker border on iPhone
- Core: Date fields were taller than the other fields on iPhone

03-12-2026: 26.0.66
- Core: The PDF font can be picked in System settings > General, below the language. "Automatic" uses a font for the system language #38438
- Files: The path above the file list showed HTML entities, like "users/admin/bitte l&ouml;schen". Attaching files to an e-mail and compressing, extracting or pasting files in folders with characters like "&" or "ö" works again. Paths are now encoded where they're shown, also in the recent files list
- Core: The language code of Simplified Chinese is now "zh_cn" instead of "cn", the code of the country China. The upgrade changes users, the system language, contacts and templates. The old code still works, also in a cookie or as $config['core']['language'] in config.php, and modules that still have a cn.php language file keep working. Browsers that send zh-CN or zh now get Chinese
- Core: A new installation takes the system language from the browser again. It always became English
- Core: PDF files (calendar prints, reports) use a font with Chinese, Japanese or Korean characters when that is the system language. These characters showed as "???". Another font can be set with the new core setting "pdfFont", for example $config['core']['pdfFont'] = 'kozgopromedium'; in config.php #38438
- E-mail: AI assistants can write e-mail drafts in HTML, from any alias of the account. The default e-mail template of the account or another template, and the signature of the alias are added, like in the composer
- E-mail: AI assistants can flag, label and move messages in e-mail accounts that they may change, and search for flagged and labelled messages
- Files: AI assistants can use files when "All files" is picked for their MCP key: list folders, get the folder of an item like a project or contact, and download files. With write access they can also create folders, upload files and move files and folders, but not delete. The permissions of the folders apply
- Core: AI assistants can find out which item the user has open in the web client, like an e-mail, contact or note, when the user says "this e-mail". The new MCP tool get_active_item only returns items of entities picked for the MCP key that the user may read. Installations with more than one web server need a shared cache like Redis or Memcached for this
- E-mail: AI assistants can link e-mail messages to an item, like a contact or project, when "Link" is picked for their MCP key with write access and the savemailas module is available. The item must be of an entity picked for the key and readable by the user
- Calendar: an attendee in an invitation or CalDAV event with an address other than "mailto:" and an EMAIL parameter, like some CalDAV servers send, wasn't recognised as a GroupOffice user
- E-mail: links of a message are kept when it is saved as a draft and opened again, and removing a link before sending no longer links the sent message to it. A draft shows these links when you view it, as "Linked when the message is sent"
- E-mail: AI assistants can give the items to link a draft to, like a contact or project. The user sees the links in the composer and the message is linked when it is sent. This needs "Link" with write access for the MCP key and the savemailas module, and only items of entities picked for the key that the user may read can be linked

01-12-2026: 26.0.65
- Core: since 26.0.64, every open browser of a user with access to many calendars or address books caused a heavy database query after each change, which could overload the database on systems with many users online. The sync state of a user is now calculated from the changed items only and shared between the user's browser tabs
- Core: since 26.0.64, the browser emptied and reloaded its data of a module, like notes or address books, when the user hadn't seen a change in it for longer than changes are kept (30 days by default) and something else changed, like a permission
- Security: since 26.0.58, an HTML e-mail with a textarea or title element could run a script in the session of the person who previewed the message, which an attacker could use to read their mail or, with an administrator, to create an administrator account. This also applied to other HTML that is cleaned, like HTML custom fields. Reported by Ozgun Kultekin (wakefield.co)
- Calendar: calendars that you may only see the free/busy information of didn't update when an event in them changed
- Calendar: links in the description of a calendar can be clicked in the tooltip of the calendar list

30-11-2026: 26.0.64
- Core: a change to an item, like a calendar event, made every open browser fetch changes, also of users who couldn't see the item. On systems with many users online this overloaded the database. Now only users who can see the change get it, so the sync state of a user only changes when something changed for that user
- Core: browsers that get a change no longer all fetch it in the same second, but spread over 5 seconds. Raise $config['ssePushSpread'] when many users are online
- Support: everyone with write access to a ticket may edit, delete and send its drafts, not only the user who wrote it. A sent draft is posted and e-mailed on behalf of the user who sends it
- Support: a private note on a ticket no longer sets it to "In progress". Only a reply that is sent to the customer does, so also not a draft until it is sent
- Calendar: events can be filtered on their description and location. They only match events of which you may see the details, so not the private events of others
- Core: System settings > System tasks showed the next run, last run and completed times of most tasks too early by the time zone offset, for example an hour in Central Europe, since 26.0.62 #38392
- Core: a system task scheduled on the hour ran a minute late, for example at 04:01 instead of 04:00 #38392
- Files: the file system sync stopped a folder with "Incorrect integer value: '' for column fs_files.size" when a file was removed or couldn't be read during the sync, like a temporary file #38368
- Email: downloading a winmail.dat attachment failed because the zip file with its contents wasn't created
- Security: a plain-text e-mail could contain text that turned into active HTML when the message was shown, so a script could run in the session of the person reading it. This also applied to other plain text shown as HTML. Reported by Dickson Wu (SEAL & CertiK) #38406
- Core: Updated Japanese holiday data. 
- Core: fix rendering of custom select field with a background color
- Email: the more menu of the message list shows the labels of the account under "Show flagged", so you can quickly show only the messages with a label
- Core: WAV files and some other file types got a wrong content type, so WAV e-mail attachments didn't play in the browser
- Core: an SVG logo didn't show in the preview of System settings > Appearance. SVG images are now shown when they are loaded as an image, also elsewhere, while opening an SVG, HTML or XML file still downloads it as text so scripts in it can't run. On a server without HTTPS the preview still doesn't show SVG, because browsers only tell the server how a file is loaded over HTTPS. The logo itself shows on every server.
- Core: the Reset button of the light logo in System settings > Appearance cleared the dark logo instead
- Core: audio and video from Files, e-mail attachments, comments and attachment fields play in a window of GroupOffice instead of a new tab. Safari didn't play them in a new tab, because its media player doesn't send the login.

26-11-2026: 26.0.63
- Files: show visual hint in file browser and thumbnails grid when a file is locked
- Assistant: saving a file with the GroupOffice Assistant locked it again for 30 minutes, also after the Assistant had unlocked it. Saving now only renews a lock that you already hold, and a lock that you set yourself with "Lock" in the menu keeps no expiry time.
- Core: Security: the packages no longer contain the tests, examples and docs of the bundled libraries, such as vendor/sabre/http/tests or the factur-x test page with PDF upload. The web server served these files without login. Some examples could be called without login, for example one that let anyone make the server send many requests to itself. Composer files, version control folders and backup files (.bak, .orig, ~) are also left out. The Debian package and the Docker image remove them on upgrade. When you upgrade with the tar.gz, unpack it into an empty folder instead of over the old version, or the old files stay.
- Core: Security: HTML custom fields could store a script that ran in the browser of everyone who opened the item, for example an administrator who opened a contact in a shared address book. A ">" in a quoted attribute value hid the script from the check. Scripts are now removed when an HTML custom field is saved, instead of refusing values that look like a script, and the detail view removes them from values that were stored before. The same check also protects notes and comments.
- Core: Security: lists that show an HTML custom field as a column could run a script stored in that field, also from values stored before this update.

23-11-2026: 26.0.62
- Core: more helpful error message when a JMAP object is not created or updated in ExtJS3
- Calendar: users with "Read free/busy" permission on a calendar can now subscribe to it and see its events as "Busy", without the title, description, location or participants. This works for every calendar, like a meeting room or a colleague's calendar: they see when it's booked but not why. Secret, cancelled and "free" events stay hidden, like in the availability window. These users can also find a resource in the participant field and book it. Calendars that are already shared with "Read free/busy" now show up in "Subscribe to calendar" for those users. #38255
- Calendar: a private event in a calendar of someone else no longer shows who takes part, also not on phones and other CalDAV apps. Phones that already synced the event keep the participants until the event changes. Private events of others are now read-only: users with write permission on the calendar, like a secretary, can no longer change, move or delete them, only set their own color and notifications. Changes made on a phone are not saved. The admins of a resource still see who takes part in a private booking of the resource and can accept or decline it, but not its title, description or location.
- Calendar: invitations and replies for a private event showed "(Private)" instead of the title, and had no description or location, when they were sent by someone else than the owner of the calendar, like the admin of a resource who accepts a booking.
- Calendar: Security: users with "Read free/busy" permission on a calendar could download the ICS file of its events, with all details, when they knew the ID of an event.
- Finance: two new module permissions, "Change payments" and "Send reminders", for read-only users like an accountant. Without "Change payments" payments can be viewed and exported but not added, changed, verified, imported or deleted, also with write permission on the business. Without "Send reminders" the debtor actions can't be processed. Groups that already have access to the Finance module get both permissions on upgrade; turn them off in the module permissions for read-only groups. #38354
- Finance: Security: importing a bank statement (MT940 or CAMT.053) didn't check the permission on the business, so users with only read permission could add payments to it. #38354
- Files: a file that you locked with "Lock" in the menu was unlocked again right away for other users, WebDAV, Collabora Online and Office Online, since locks expire in 30 minutes. A lock that you set yourself now stays until you unlock it. You can still edit the file yourself in Collabora Online or Office Online, and it stays locked after editing. Locks of WOPI, WebDAV and OnlyOffice still expire after 30 minutes without a refresh.
- WOPI: a document could only be opened read-only in Collabora Online or Office Online after an earlier editing session ended without unlocking it, for example because the editor crashed. The log showed "Un-successful WOPI::Lock with HTTP status 409 Conflict" and "Already locked". A lock now expires after 30 minutes without a refresh, also for WOPI.
- Calendar: subscribers of a shared calendar can get the notifications that the creator set on an event, instead of their own default notifications, with "Use the notifications of the creator" in the calendar settings. It's on by default for calendars without an owner, like a team calendar, and off for personal calendars and resources. In a calendar with an owner these are the notifications of the owner. A notification that you set on an event yourself still goes first. Phones with CalDAV and ActiveSync get them too; for events that already exist when you change the setting, a phone gets them when the event changes next. #37829
- Calendar: when another subscriber of a shared calendar changed an event, for example moved it, the notifications that you had set on that event were replaced by your default notifications. #37829
- Calendar: changing the default notifications of a calendar didn't change the notifications of the events that were already in it. #37829
- Calendar: a notification that was removed from an event, or that was replaced by a default notification, still went off. #37829
- Core: a date and time was saved in the time zone of the code that set it instead of in UTC. Code that ran in the time zone of a user or of the system, like the temporary OTP secret of the LDAP authenticator, saved times that were off by the time zone offset. For example, that OTP secret stayed valid for 70 minutes instead of 10 in Amsterdam.
- Document templates: tags in the file name of a template, like {contact:first_name}, {contact:last_name} and {date}, are now filled in when creating a document. Before, the file name stayed empty. #38372
- Document templates: Security: the file name of a document template was run as JavaScript in the browser of every user who created a document from it. Users who may change a template could use this to act as other users. The file name is now filled in on the server. #38372
- WOPI: GroupOffice now tells Collabora Online and Office Online when the access token of a document expires (access_token_ttl). Before, it said the token never expires. A token lasts at least 12 hours.
- Document templates: a condition like <gotpl if="contact:mentor"> in a Word template always removed its content when Word had split the tag into parts, for example after editing it. It now works however Word saves it. #38372
- WOPI: the last modified time of a document is now sent in UTC with a "Z", such as 2009-06-15T13:45:30.0000000Z. Collabora Online 26.04 logged a warning on every save because the time had an offset like +00:00.
- E-mail: when all accounts were collapsed in the folder tree, no folder was opened and an error "The following required controller action params are missing: account_id" could appear. The first account now opens with its inbox. #38381
- Core: Security: secret module settings were sent to the browser of every user with access to the module: the API keys and secrets of Mollie, MultiSafepay, PayPal, Fileconverter (Convertio) and the JWT secret of the OnlyOffice document server. They are now write only: leave the field empty in the settings to keep the stored value. Consider replacing these keys and secrets.
- IMAP authenticator: Security: the decrypted SMTP password of an IMAP server profile was sent to the browser of users who manage the IMAP authenticator module. It is now write only. If users who aren't administrators manage this module, consider changing that SMTP password.
- LDAP authenticator: Security: the decrypted bind password of an LDAP server profile, and its SMTP password, were sent to the browser of users who manage the LDAP authenticator module. They are now write only. If users who aren't administrators manage this module, consider changing the LDAP bind password.
- Support: new support list option "Customer reply notification". When the customer replies to a ticket, by e-mail or in the portal, the responsible agent gets an e-mail, or all agents of the list when nobody is assigned. Private notes and replies of agents don't notify. It's off by default; turn it on in the settings of the support list. #38317
- E-mail: a message that is only a calendar invitation now shows the paperclip in the message list, as its invitation is listed as an attachment.
- E-mail: a reply that was saved as a draft, also by an AI assistant, didn't mark the original message as answered when it was sent, and lost the In-Reply-To and References headers that keep it in the same thread. Both now work like a reply that is sent right away, when the original message is in the inbox.
- E-mail: AI assistants connected with the MCP server can read attachments of e-mails with the new "email_attachment" tool. Reading an attachment only needs read access to the e-mail account. The message stays unread.
- Support: replies can be saved as drafts. Drafts are shown in a "Drafts" panel on the ticket and are sent to the customer with the Send button. AI assistants connected with the MCP server write their replies as drafts, so you can check and edit them before you send them.
- Comments: Security: customers could read the private notes of their support tickets through the API, and find out their text with the "comment" filter of a ticket search. Comments in a section, like private notes, are now only for users who may change the item they belong to. Support agents with write permission on the ticket list still see them.
- Files: since the security update of 11 November, when moving a file or folder to the trash failed, it was still moved on disk. It then couldn't be opened and moving it to the trash again failed with "exists in move". It now stays in place, and the cause is written to the error log. Files that are affected already are in the trash folder of the file storage path, like /home/groupoffice/trash, and must be moved back to their folder by hand. #38368
- MCP: new "get_blob" tool so AI assistants can read files by their blobId, like attachments of comments and support tickets. Text and log files are read in parts or searched, gzip files are decompressed and screenshots are returned as images. Of Word, Excel, PowerPoint, OpenDocument and PDF files the text is returned, and a file inside a document can be read as it is stored, for example to check the tags of a document template. PDF files need pdftotext from the package poppler-utils on the server.
- Core: holidays didn't work for users whose holiday set is a language with a different country code, and for some it used the wrong country, for example El Salvador for Swedish in the calendar. The holiday set is now converted to the right country everywhere: calendar, ticket due dates, billing, leave days and reports. For English and Arabic, which have no country, no holidays are used and the "Could not find holidays" error is no longer logged. Choose a country specific holiday set, like "English / United Kingdom", in your account settings to see holidays. #38368
- Email: Fixed attaching file and folder from search
- Core: Added new "isolateFormFields" property to GOUI commponents for excluding nested form fields in a component from a form
- Maildomains: Fixed invalid domain error when adding aliases
- Filesearch: since the security update of 6 November, deleting a file that was in the search index failed with "Access denied", because the index checked the permissions of the file after it was already deleted. This also broke opening e-mail attachments, which removes a temporary file. The index of a deleted file is now removed without this check.
- LDAP authenticator: when the profile contact of a user was deleted, every LDAP sync added a new contact without a link to the user to the "Users" address book. The sync now creates the profile once and links it to the user. Contacts without a user that were added like this aren't removed.
- LDAP authenticator: the new "archived" key of the ldapMapping config archives users in the LDAP sync, for example when an attribute is missing. Archived users are disabled, removed from groups and shares, and their profile moves to the "Archived users" address book. See the module README.
- Calendar: Security: when you changed the description, title or location of one occurrence of a private recurring event, other users with access to the calendar could see these details in the event window and through CalDAV and ActiveSync. They now only see the time, like for the other occurrences.
- Core: images that were resized in the editor, like a logo in a signature, showed at full size when Outlook for Windows quoted the mail in a reply. Outlook ignores the CSS size of images. The editor now also sets the size in the width and height attributes of the image when you insert or resize it. Resize or insert the image again in existing signatures and templates.
- Calendar: printing the week, workweek and list views failed. The week print gave "headers already sent", the workweek print gave "Failed to parse time string (+undefined days)" when the calendar wasn't in a days view, and the list print gave a TypeError. Printing a calendar without a color of your own no longer fails either.
- Core: checking module permissions without a logged in user, like the DokuWiki authgroupoffice plugin does, failed with "Permission::findUserRights(): Argument #2 ($userId) must be of type int, null given" since 26.0.58. Without a user it now returns no permissions again.
- Calendar: deleting an event via CalDAV failed with "The supplied iCalendar datetime value is incorrect: master" when you were only invited to single occurrences of a series. The organizer now gets a decline for each of those occurrences.
- Core: users were sometimes asked to authenticate again, while they were still logged in, after the browser had been idle or asleep for a while. The server had cleaned up the session and restored it with a new security token. A restored session now gets the same security token.
- Core: options of cli.php can now also be given with a space instead of "=", like `--language nl` or `-c /etc/groupoffice/config.php`. A negative number still needs "=": `--offset=-1`.
- Calendar: importing an ICS file with an invitation that is already in GroupOffice created a second copy of the event. Such events are now skipped, like events that are already in the selected calendar.
- Calendar: Security: the "Change Organizer" permission was only checked in the web client. Users without it could still change or remove the organizer of an event they may edit through the API. The server now refuses this. Give the permission in the calendar module settings to the groups that need it.
- Calendar: after "Change organizer", the replies of attendees still went to the e-mail address of the previous organizer, with the name of the new organizer. Events that were changed before this update keep the old address until the organizer is changed again.
- Calendar: opening the .ics attachment of an invitation and clicking "Add" created a second copy of the event in the calendars of all participants. Their replies to the copy went to the user who added it, with the organizer's name. Opening the attachment now shows the event in your calendar, and a copy of an existing invitation can't be created anymore.
- Calendar: the role of attendees (required, optional, for information, chair) was lost in invitations and imported events
- Core: new System settings page "Search" to leave items like files, comments and saved e-mails out of the global search. Their keywords are removed from the search index, which saves space and makes searching faster. Existing links keep working. After checking an item again, run "Update search index" in Tools.
- Calendar: new preference "Print week and workweek in a grid with hours" prints the week and workweek as a grid with hours instead of a list per day.
- Tasks: fix icon in main panel
- Core: turning on maintenance mode could fail with "Record has changed since last read" when another request was using a login token at the same moment. Logging out the other users is now retried after a short wait.
- Core: the global search and the links panel could hang for many minutes on large installations, filling up the database server with slow queries.
- Core: the global search, the link search and the search fields of the modules start searching automatically from 3 characters. Press enter to search for shorter text.
- Core: the database stops a search or links query that takes longer than 10 seconds, so slow searches can no longer pile up on the database server. The user is asked to search with a longer text. Change the limit with $config['searchMaxExecutionTime'] in config.php (in seconds, 0 for no limit).
- Calendar: resource calendars can be exported to an .ics file. Like other calendars, this needs manage permission on the resource. #38305
- Calendar: the contact and user lists of the Newsletters module can be selected when adding participants to an event, like in the e-mail composer. #38301

16-11-2026: 26.0.61
- Email: the upgrade failed while rebuilding the cache on servers without the SourceGuardian loader, because the e-mail module loaded the encoded MCP server class.

16-11-2026: 26.0.60
- Calendar: the printed month view shows the start and end time of an event in front of its title, with leading zeros (09:00-10:30).
- Core: with a 12-hour clock, time fields saved "12:30 am" as 12:30 in the afternoon and didn't correct hours above 12. They now save 0:30, and an hour above 12 becomes 12.
- Core: time fields move on from the hours to the minutes while typing, like date fields do, as soon as the hour can't get another digit (for example "14", or "8" which becomes 08). With a 12-hour clock the minutes move on to am/pm.
- Finance: fixed the error "Cannot assign null to property FinanceDocumentItem::$priceEntryMode" when adding articles with "Add from catalog".
- Finance: a book has options to show or hide "Reverse charge VAT", the delivery date and the execution date in its documents. New books hide the dates; existing books keep showing them. A hidden field still shows when a document has a value for it.
- Finance: sales invoices can be put "On hold" in the invoice dialog or, for invoices that are already sent, in the menu of the invoice. No reminders are sent for an invoice on hold and it is left out of the customer's statement.
- Tasks: the permission "Change lists" is now only needed to create and delete task lists. Users with manage permission on a list can change its name and permissions; write permission is no longer enough for that.
- Maildomains: a domain has mailbox defaults for auto expunge and full text search, grouped with the default quota. New mailboxes get these settings.
- Calendar: a new event now selects the calendar's default reminder, also after switching "All day" on or off, instead of "Default".
- Addressbook: the organizations field of a contact and of the profile in your account settings shows the address book of each organization, so organizations with the same name in different (personal) address books can be told apart.
- MCP: AI assistants can't send e-mail, also not calendar invitations or replies to support tickets. Text written by others, like an e-mail the assistant reads, could otherwise make it send your data to someone. Colleagues still see meetings in their calendar; you send invitations to others and support replies yourself.
- Email: security: the API returned the passwords (encrypted) and the OAuth tokens of an e-mail account to every user who may read the account, for example a colleague a mailbox is shared with. With the OAuth tokens they could open the mailbox at the mail provider (Google, Microsoft). They are no longer returned. Mailboxes that use OAuth and were shared with others: disconnect and connect the account again, so new tokens are issued.
- MCP: AI assistants can search and read e-mail and write drafts in the e-mail accounts you pick per connection. They never send: you check and send the draft yourself. Shared mailboxes are only included when you pick them.
- MCP: New beta MCP module. AI assistants can communicate via MCP with GroupOffice
- Core: files added to an item through the API ("attachments") now show up in its files folder right away, count towards the disk quota and require write permission on the folder. An invalid file name, a full quota or a missing permission now returns an error on "attachments". Creating an item with attachments no longer fails. #1367
- Core: uploading or storing a file with the same content as an existing file, for example someone else's attachment, renamed that existing file, for example when files of an item were used in a template. The existing file now keeps its name.
- Calendar: the API failed with "Cannot use object of type stdClass as array" when one CalendarEvent/get asked for a recurring event's occurrence and other events, and the leave days module was installed.
- Files: when a file or folder can't be moved into a folder, an error is now returned instead of adding an entry for something that isn't there.
- Core: the API now returns an "invalidArguments" error when a filter gets a value of the wrong type, for example true for a user ID, instead of returning wrong results.
- Projects: the project filter "isResource" is renamed to "forUser". It takes a user ID or a list of user IDs. API clients that use "isResource" must change it.
- Core: relative times like "5 minutes ago" read naturally in other languages, like "vor 5 Minuten" and "il y a 5 minutes".
- Core: Several translation errors fixed
- Core: imported CSV files with only a few accented characters could get garbled characters, like "ﾃ､" instead of "ä".
- Core: the API documentation at /api/doc.php now shows the parameters and response of all methods, the standard ones like Foo/get, Foo/query and Foo/set and the custom ones of each entity.
- Calendar: events you participate in another calendar now count as busy in your availability.
- Core: the API documentation at /api/doc.php now lists the methods of every entity, the type of each property including nested types like addresses, which properties are read only, and the filters with their value type, description and default. The entities are in a searchable menu on the left.
- Core: the "Created by" and "Modified by" filters now work with a mix of user IDs and names. Filtering on links to two different items at the same time now returns the right results.
- Calendar: new preference "Show event in category color". When enabled, an event is shown in the color of its category if one calendar is selected and the event has exactly one category.
- Newsletters: users with only read permission on a list can no longer use the add and delete recipient buttons. A failed change now shows an error instead of doing nothing.
- Security: this release fixes a large number of security issues that were found in an extensive security review. Some were critical. We advise everyone to update. Please check the points below after updating.
- Core: If debugging was enabled, remove old debug logs (data/log/debug.log), because they could contain IMAP passwords.
- OpenID Connect, OAuth2 client: logins are now linked to the user ID at the identity provider. Users who logged in this way before keep working. Other existing users are only linked automatically when the provider says their e-mail address is verified and they are not an administrator and have no GroupOffice password. An administrator can link other users by adding a row with the user ID and client ID to the table "oidc_user" or "oauth2client_openid_user", or by removing the user's password. Microsoft Entra doesn't say whether an address is verified, so this applies to all its users who didn't log in before.
- OpenID Connect server: the issuer is now the host of the URL in the system settings. Make sure that URL uses the host name that the connected applications use.
- DAV client: servers in your own network or on localhost are refused. If users sync with such a server, add "$config['davclientAllowInternal'] = true;" to config.php.
- DAV: syncing calendars, task lists and address books through /dav/ now requires access to the calendar, tasks and CardDAV module.
- Email: in a shared e-mail account, sending, moving and deleting mail and changing folders require the "Use account" permission, and filters, the out of office reply and sharing folders require "Manage".
- Multi instance: update the server manager together with its instances.
- Site, Tickets: "Remember me" on websites made with the site module is removed. Users who used it on a shared computer should change their password.
- Other changes users may notice: changing your own e-mail or recovery e-mail address asks for the current password, API key tokens are only shown when the key is created, text in CSV exports that starts like a formula gets a ' in front, HTML, SVG and XML files are downloaded instead of shown in the browser, project reports require the finance permission, payment pages only return to pages of the GroupOffice server, OnlyOffice "Save as" no longer overwrites an existing file, and the unused request "files/folder/getURL" is removed (link to "#folder/<id>" instead).
- Maildomains: Fixed alias and mailbox table scrolling and configuring columns

09-11-2026: 26.0.59
- Calendar: remove scheduling objects as it was causing loops in caldav with thunderbird
- Email: Logging in via IMAP/ActiveSync no longer records unchanged passwords in the account history, and the SMTP password is now masked in the history instead of storing its encrypted value
- Calendar: an invitation from an organizer outside Group-Office that was accepted in a CalDAV client (for example Thunderbird) was treated as the attendee's own event: a cancellation from the organizer was ignored and the attendee could change it for the other local attendees. Updates from the organizer are still applied.
- Calendar: CalDAV clients could not create a new calendar without a component set or a task list; the server reported success but nothing was created
- Calendar: when an event was in more than one calendar, a CalDAV client of one user could change the file name of the event for the others, so their clients could no longer find it. Every calendar now keeps its own name for the event.
- Core: Block user agent AppleExchangeWebServices with 404 as macos users who attempted to setup GroupOffice as an Exchange server hammered on the server with lots of requests
- Calendar: Security: CalDAV free/busy requests could include busy times of calendars that the requesting user may not see, and other users' calendar lists were filtered with the wrong user's permissions. Free/busy now uses the same rules as the availability in the web interface. No configuration changes are needed.
- Calendar: CalDAV clients now get an error instead of a success response when saving an event, task or calendar fails
- Calendar: Security: over CalDAV a user with read-only access to a shared calendar or task list could add, change and delete its events and tasks and rename the calendar. Read-only calendars are now read-only in CalDAV clients. No configuration changes are needed.
- Calendar: Security: over CalDAV a user who knew the UID of an event (it's in every invitation e-mail) could add that event to their own calendar and change it for everyone, also without access to it. Attendees could change the title, time and participants of an invitation from their CalDAV client. Now only the organizer or users with write access can change an event; attendees can only change their own participation status, reminders and free/busy setting. No configuration changes are needed.
- Calendar: CalDAV no longer delivers invitations to the schedule inbox of local users. Invitations still appear in the attendee's calendar and are sent by e-mail.
- Email: Security: a logged-in user with read-only access to a shared email account could run any IMAP command on that account, for example to delete messages or folders, by putting a line break in the message search query. No configuration changes are needed.
- Files: Security: any logged in user could upload a file to any path the web server can write to, outside their own folder and outside file_storage_path, by putting "../" in the file name or sub folder name of an upload. If a directory served by the web server was writable, this could be used to run arbitrary PHP code on the server.
- Core: Security: language overrides are no longer loaded. These were PHP files in the admin's home folder (<file_storage_path>/users/admin/language/<package>/<module>/<lang>.php) that the server executed, so anyone who could write to that folder, for example through a share or WebDAV, could run code on the server. If you used them to change texts, those changes are no longer applied and the files can be deleted.
- Calendar: sort same-time events more consistently when start time is the same
- Calendar: the invitations panel now shows the date in the user's date and time format, including the year, end time and recurrence of a series
- Calendar: Security: the title of an invitation was shown as HTML in the invitations panel, so the sender of an invitation could inject HTML or script into the recipient's Group-Office. No configuration changes are needed.
- Calendar: invitations from an organizer who can't see the invited user (who added them as a contact) did not show in the invitations panel
- projects2: Fixed permissions error on adding expenses, budgets and income
- Core: in case of AclOwnerEntity, only allow destroying entities if user has manage permissions
- Tasks / Support: disable delete button if user has no manage permissions for task / support list.

06-11-2026: 26.0.58
- Core: On installations created since March 2024 the admin user had no principal, so actions of the admin that create an alert, such as an import or export, failed with a database error. The installer now creates it and the upgrade adds it where it's missing.
- Core: JSON export created an invalid file because the closing bracket was missing, and a JSON or CSV import could stop at an invalid item while reporting success. Invalid items are now reported as errors and the rest is imported. Imported items no longer get the permissions stored in the JSON file, because those group IDs can point to other groups on the importing system; they get the default permissions with the importing user as owner.
- Email: Security: a logged in user with access to the e-mail module could write an e-mail message to any path in the data directory (file_storage_path, usually /var/lib/groupoffice), overwriting files of other users. This came from an old, unused "save to file" function in the e-mail composer, which has been removed. No configuration changes are needed.
- Core: The install/clearcache.php and install/clearapcu.php scripts can no longer be called anonymously. Only the CLI can    
  trigger them.
- Core: Security: anyone who could reach /install/ could run the database upgrade again, for example to disable modules that are not covered by the license, or change the license setting. When the database is already up to date, install/upgrade.php and install/license.php now require you to be logged in as an administrator. When an upgrade is pending it can still be started without logging in. The installer now logs in the new administrator before showing the license page.
- Maildomains: Added script to correct Maildir path if they are still in the old way where home and maildir is the same.
- Calendar: add '30 minutes before' as a reminder option
- Email: Security: Check write permission when saving file to folder. Only read permission was checked.
- Files: Security: Check read permission when reading file meta data
- Calendar: Security: Check write permissions before reloading an external calendar
- File: Security: Check write permission in replace() method before overwriting data on disk
- Forms: Security: Missing ACL check on download spreadsheet.
- Email: Security: Stored XSS fixed

02-11-2026: 26.0.57
- Calendar: Deleting an invitation from your calendar now declines it instead of removing it, so opening the invitation again does not add it back in. Declined invitations can still be deleted when "Show events that you have declined" is on.
- Calendar: When a participant deleted an invitation, for example from a phone via CalDAV or with "Save only", the organizer still saw "needs action" for that participant. Deleting it now sets the participant to declined in the organizer's event.
- Core: Security: files and folders created by GroupOffice in the data directory (/var/lib/groupoffice), such as ActiveSync state, cached scripts and user files, could be world-writable (0666/0777) because Group-Office set the umask to 0. Other local accounts on the server could modify them. Group-Office now uses the umask of the web server or PHP-FPM (usually 0022). file_create_mode and folder_create_mode in config.php still apply to the files module. Existing files keep their permissions; fix them with: find /var/lib/groupoffice -xdev -perm -o+w ! -type l -exec chmod o-w {} +
- Core: west panel flyout had incorrect background color in dark mode
- Finance: require document to be "Sent" (sentAt != null) to be included in statements
- Finance: Add customer filter to payments
- Notes: Write notes in Markdown. New notes can switch between the HTML and Markdown editor and the default editor can be set in the notes settings. Existing notes keep their type.
- Notes: Zoom images when clicked
- API keys: mask access token in the history log
- Projects3: Only show projects2 migrate button to admin users
- Calendar: Fixed EXCEPTION: ErrorException: Uninitialized string offset 0 in vendor/sabre/vobject/lib/DateTimeParser.php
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
- Calendar: Improved month print view

26-10-2026: 26.0.56
- Core: Security: CardDAV/CalDAV clients that search the user directory (like eM Client) were shown names and e-mail addresses of all users that are visible to them for any search text, and also of matching users they have no permission to see. eM Client showed these as recipient suggestions.
- Files: Fixed security issue where logged in user could read any contact name
- Core: permissionLevel filter: the admin-only guard on permissionLevelUserId / permissionLevelGroups never fires #1593
- Mollie: Fixed deadlock and possible duplicate payment when the webhook and return page run simultaneously
- Core: SSE connections of closed or hidden browser tabs are released within a few seconds instead of lingering and holding a PHP worker
- Calendar: Caldav didn't import free or busy status. Causing it always to become busy after a change.
- Calendar: prevent load error when opening link details from Ext modules

20-10-2026: 26.0.55
- Calendar: Fixed "Column entityId cannot be null" error and a "forbidden" error on the accept link in the invitation e-mail when moving a single occurrence of a recurring event with participants.
- Core: Update DE translations
- Core: Optimized SSE Push with more apcu caching
- Core: Debounce pushing more than once every 2 seconds per entity
- Core: Optimized startup request by closing session writing so they won't wait on eachother
- ActiveSync: Optimized Z-push push connection with apcu caching
- Calendar: On initial load wrong categories were displayed
- Calendar: Calendar is clearable on category edit dialog now
- Calendar: global category fix
- Calendar: Month, year and list view also merge events that appear in multiple calendars in the selection
- Calendar: Fixed "Item not found" error when importing a recurring event via an e-mail
- Projects3: Fixed several translation issues
- Calendar: Send cancellation to removed participants (resource and individual), also remove events from local calendars immediately
- Core: New "background" parameter to export in the background. This way CLI exports can still work like before.
- DAVaccounts: ownerId field because the accounts are personal and not system wide.
- Core: Sanitize uploaded file names and temp file names, safer Content-Disposition headers for downloads, nosniff on blob downloads, size limits on thumbnails
- Core: several bug fixes in Active Record export
- Core: Check if tokens are expired and if users were disabled when using them from cache.
- Core: Fix query filters with two or more possible search strings
- Core: The client IP address is read from $_SERVER['REMOTE_ADDR']. The X-Forwarded-For header is only used for the proxies in the new "trustedProxies" config option, so it can't be faked to get around login throttling and IP restrictions. When using a reverse proxy, set $config['trustedProxies'] or the real IP in your web server. See the "HTTP Proxy" page in the manual.
- Core: Registration (when "Allow registration" is enabled) only accepts username, displayName, email, password, recoveryEmail, language and timezone. Other properties, like groups, are ignored.
- Core: Controllers in a "cli" namespace, like core/cli/System, can no longer be called through the JMAP API. They are only available on the command line.
- Core: Set secure flag on remember me cookie
- Core: Remember me, refreshing a token and OpenID Connect / OAuth2 logins now also apply the rules of a password login: disabled users, IP address restrictions of groups and maintenance mode.
- Core: The client secret of OAuth2 connections is no longer sent to the browser. Leave it empty when editing a connection to keep the current secret.
- Core: Requests for a password recovery message are throttled per e-mail address and per IP address, so the lost password form can't be used to flood a mailbox.
- Dev: The debugger (Debugger/get) is only available to users who are logged in.
- Core: The OAuth2 / OpenID Connect server uses a random encryption key for each installation instead of a fixed key in the source, authorization codes can only be used once, and refresh tokens are stored, replaced every time they are used and revoked when the user is disabled or changes the password. Applications that use GroupOffice as login provider have to log in again after this update because tokens that were issued before it are no longer valid.
- Core: removed debugger output for anonymous users
- Core: The whole username must consist of the allowed characters (a-z, 0-9, -, _, ., @). Before, one allowed character was enough. This also applies to accounts that are created by OpenID Connect, LDAP or IMAP logins. Existing users are not affected until their username is changed.
- Core: clear token cache when user deletes clients
- Core: Fixed duplicate update requests when switching back to a tab that had been open for a while
- Calendar: fixed TypeError when replying via the invite link

15-10-2026: 26.0.54
- Core: update cleanup script
- Core: App passwords use same default domain logic as normal login and last used date and IP properly sync to client
- ldapauthenticator: Sync imapPassword and smtpPassword from ldap mapping
- Calendar: Categories of other users where shown in calendar
- Calendar: Make calendar / category / other selection consistent with other modules
- Support: add column defaultAddressbookId to settings table as this field was not saved
- Core: Updated DE translations. Danke, Daniel!
- Calendar: cosmetic fix in quickHTML hover text for an event
- Calendar: Improved navigating back from views to calendars with "Close views" button.
- Calendar: Loaded all event shortly
- Calendar: Don't capitalize first letter
- Calendar: category list in edit dialog was not showing all categories

12-10-2026: 26.0.53
- Calendar: Navigating was broken

12-10-2026: 26.0.52
- Core: Give users a better error message
- Calendar: Correct invalid createdBy and modifiedBy in calendar
- Calendar: optimized performance with new index
- Core: App passwords
- projects3: hide finance when no data is there
- Calendar: Category list didn't update when changing the visible calendars
- Email: New setting to enable desktop notifications for new e-mail
- Calendar: Correct resource admin and update resource admin principals on change
- Calendar: Allow resource management on resources you have manage permission for even without 'mayChangeResources'

05-10-2026: 26.0.51
- Core: Updated Italian translations. Grazie Mille, Luca P!
- Calendar: Fixed all day event creation from day or week view where end date was a day before start date.
- Caldav: When client deletes a calendar or tasklist, it's not deleted anymore but excluded from sync
- Calendar: Show time when pasting event, fix wrong end date when pasting all day event in week or day view
- Projects3: NaN bug in resource budget
- Projects3: Add first comment when creating project
- Projects3: Migrate projects2 description to first comment
- Support: set configured email account for support list as outgoing account as well.
- LDAPAuthenticator: Only try to save OTP data when it is not already available.
- Core: SSE polling interval is configurable
- oauth2: workaround MS bug where it returns 404 if http2 is used with alpn Use PHP's stream handler instead of libcurl. 
  Microsoft returns an empty 404 for some libcurl/OpenSSL builds (curl 8.14 + OpenSSL 3.5) while wget and PHP streams 
  work fine. This also avoids the old HTTP/2 + ALPN 404 bug that curl's CURLOPT_SSL_ENABLE_ALPN workaround targeted, 
  which newer Guzzle versions no longer allow in the "curl" option.
- Files / Finance: PDF preview no longer working because of pdf.js lib update
- Core: User modseq was not recorded correctly causing resyncs
- Core: GOUI DataSourceStores avoid unneeded reloads. When the change originates from the bound component, it won't reload but patches the records client side.
- Calendar: Users without 'mayChangeResources' permissions, may change resources where they have manage permissions and are admin of the group.
- Calendar: Paste at original time option

05-10-2026: 26.0.50
- Calender: fix client side error when opening calendar view
- Calendar: display 'unknown' calender name in event hover when not subscribed to said calendar
- Core: Added Login throttling to improve securitygit 
- Catalog: non-US centric money icon for cost fields
- Finance: When duplicating choose type
- Finance: Margin rounding issue
- Finance: Don't link original when duplicating
- Finance: Fixed error where status couldn't be changed
- Calendar: view jumped to zoom .8 on full hd screens
- Core / Calendar: User properties were not fetched for the alternative user when Entity::findFor() was used. This 
  caused that all users subscribed to a calendar got the default notifications of the user creating the event
- Calendar: Add categories to tooltip
- Calendar: Show calendar description when you hover it
- Calendar: Fixed printing months
- ldapauthenticator: Retry when error 1020 record has been changed is thrown by mysql during ldap sync
- WebDAV: throw exception when not having proper delete permissions
- Calendar: strip out MAILTO: in replyTo mail
- Calendar: categories can be in a recurrence override too.
- Calendar: Delete resource group fixed

28-09-2026: 26.0.49
- Oauth2Client: Don't overwrite IMAP username with the email that authenticates becasue it might be a shared mailbox
- Catalog: Allow users with manage permissions on the catalog module to alter the catalog.
- Core: escape background progress param names
- Core: Escape table name and alias in Connection::lock()
- Core: more robust path traversal check
- Otp: rate limiting on otp authentication
- Core: Fixed: getModified() discards the customFields entry it just built #1574
- Files: do not create global search for trashed files or folders
- Comments: make sure text doesn't run through status icon
- Core: apcu didn't keep values in memory on CLI. This speeds up CLI operations like LDAP sync.
- Ldapauthenticator: OTP provisioning from LDAP was broken
- Finance: Fixed "Add from catalog" causeing UI to freeze

21-09-2026: 26.0.48
- Core: Fixed link loading in link browser
- Newsletters: fix template upload
- LDAP Auth: prevent error message when certain mappings are not set
- Core: updated DE translations, thanks Jörg
- Core: display foreground and background colors in custom fieldsets details if set

14-09-2026: 26.0.47
- pdfeditor: rename Upload to upload so class finder doesn't try to load it
- Core: Fixed install error when SourceGuardian was not installed
- Tasks: Added 'Show in calendar' checkbox per task list to toggle task visibility in calendar
- Core: Fixed GOUI table column problem where the content would stretch it too wide.
- Registration: New "Export" permission to restrict exporting time
- Files / WOPI / DAV / OnlyOffice: Locks expire in 30 minutes and will be refreshed
- DAV: Handle expired lock token on unlock when file is not locked anymore
- Support / Tasks: do not display notifications tab in tasklist dialog
- History: Type error when viewing removed users in history log
- Core: unset token if CSRF fails
- Registration: Added timer button
- Email: Archive user archives e-mail account too now
- Core: Infinite principal rebuild fixed

07-09-2026: 26.0.46
- Calendar: copy/cut + paste opens event dialog instead of saving directly
- Calendar: The server handles the event->replyTo setting better. On owned calendars the calendar owner's e-mail address
  is used and on shared calendar either the participant with owner = true or the event creator's email address is used.
- History: Process has one relations to only show the differences within
- Core: GOUI table columns with large content could grow too large.
- History: Fixed user selection
- History: Added column selector for grid
- LDAP Authenticator: Fixed excessive logging when logging in

01-09-2026: 26.0.45
- Finance: New address autocomplete loaded all contacts and made the UI freeze

31-08-2026: 26.0.44
- Tasks: make subscription window resizable, sane default size.
- Address book: import embedded BASE64 encoded photo 

24-08-2026: 26.0.43
- Files: Continue saving file when saving older version fails. Fixes PDFeditor problem.
- Finance: Support for extra e-mail attachments in documents
- Projects3: When invoicing projects, a single line item will be created for time entries and a detailed specification 
  will be attached to the invoice
- ldapauthenticator: new mapping fields to retrieve imap and smtp password from LDAP
- Support: Notification settings for auto reply, agent notification and agent assigned
- Support: Status icon if a message was imported, sent or sending failed
- Support: Don't import auto submitted e-mail messages
- Core: Fix minor bugs and typos in ExtJS Repsonsive layout (Thanks Jorg)
- Finance: Handle when user is not found in status history
- Core: Window to view group members from share panel
- Core: prevent crash in ExtJs grid trait under specific circumstances
- Time registration: prevent errors when the projects3 or tasks module is not available

17-08-2026: 26.0.42
- Core: Implemented custom field type "Attachments" in GOUI.
- Calendar: Possible to add full-day event in the all-day top row of the week view
- Core: Implemented custom field type "Attachments" in GOUI. 
- Finance: Fixed switching from B2B to B2C in dialog
- Finance / Contracts / Catalog: Store price incl. and excl. and store price entered by user to solve rounding issues
- Catalog: Made it easier to show all items again after filtering on category
- Finance: Added 'paymentMeans' field to invoices for Zugferd and UBL
- Finance: Autocomplete shipping addresses from address book
- Finance: CAMT053 2019 payment import support
- Core: make UX behavior Ext.ux icons consistent with newer Ext and GOUI implementations
- Comments: Status icon for sent, received, pending and sendegit rror added. Also improves UI because mail send happens in the background
- Core: Report error when import fails on init
- Core: Remove cron output with deleted blob count
- Core: pin tcpdf to v6.11.3 as 7 breaks
- Email: Workaround Exchange Online bug.  It occasionally responds with "User is authenticated but not connected". See https://techcommunity.microsoft.com/discussions/outlookgeneral/microsoft-exchange-server-error-user-is-authenticated-but-not-connected-/3747957
- Calendar: Only load from API if ID is set. Fixes error on opening ICS file from e-mail

10-08-2026: 26.0.41
- Calendar: default DE translation for 'Event' should be 'Termin'
- Core: In Ext, show group icon in share panel, in GOUI group user list to share panel
- Email: Replace inline images contentId more than once as it could appear more than once.
- Calendar: Add transparency property to vevent export
- Calendar: Corrected created, dtstamp and last-modified dates in ics export/import
- Core: Custom fields broken for any entity whose clientName differs from its short class name (Field::tableName() throws "EntityType not found") (Issue #1534)
- Core: Tree EntityLoader crashes when a node is destroyed during async load #1536

13-07-2026: 26.0.40
- LDAPAuthenticator : fix login issue
- Tasks / Support: hide separator in tasklist grid when unnecessary
- Support: import tasklist groupings from tickets module explicitly with support role
- Updated DE translations. Danke Daniel

09-07-2026: 26.0.39
- Forms: Add recipient picker
- Comments: Context menu was not working anymore
- Finance: fixed billing migration when custom fields were changed between two migrations and fixed a failure when status no longer exists.

07-07-2026: 26.0.38
- core: garbage collection only deleted 200 items per day. If there are more changes per day it the database will grow 
  each day. Now it will run in batches of 200 till it's finished. 
- core / calendar: SSRF via webcal calendar subscription — fetchWebcalBlob() fetches user-supplied URL with no IP validation
- LDAPAuthenticator: also disable recovery email field when logged in using LDAP
- Files: make sure /tmp is only for admins
- Core: Don't use language as holiday region if not provided
- ldapauthenticator: Don't overwrite existing contact but merge new data
- savemailas: fix bug when saving to group-office

30-06-2026: 26.0.37
- Calendar: allow booking into the resource calendars directly
- Core: APCu cache only clears entries prefixed for the groupoffice instance
- Core: Create links from new items in GOUI modules was broken
- Projects2: Fixed problem where employee data could not be fetched by non-admins
- ldapauthenticator: Don't empty the contact organizations if there are none in LDAP.
- core: Don't empty contact avatarId if it's not set on it's user.
- Core: updated german thanks to Daniel from Uni Greifswald!
- Projects3: Upcoming filter included custom status
- Automation: fix foreign keys in update scripts
- projects2: sort on manager possible
- core: CTRL + A to select all in GOUI
- Core: CTRL + A in search fields sometimes selected all grid rows instead of the search text
- Serverclient: Fixed cron error
- Calendar / core: Fixed tooltips that would stick after moving an event
- Calendar: Scan email for invites, don't fail completely if one account fails
- Support / Core: stripping plain text quotes was broken
- Support: Don't import SMIME signature attachments in email messages
- Finance: Add paid stamp to template instead of css
- Bookmarks / Core: Http client only allows requests to global IP ranges
- Email: Removed email count desktop notification

22-06-2027: 26.0.36
- Core: Fixed bug where links would not be attached if creating an item from add button using a GOUI dialog
- Email: Folders are now accessible via a direct URL
- Core: Don't notify desktop with JSON bodies
- Files: Delete by path function for CLI
- Support: tasklist grouping separated for support and tasks
- Core: Style selector in HTML field
- Tasks: when projcets3 not available, do not show project column in grid

16-06-2026: 26.0.35
- Timeregistration: Added customer to export and made columns project and customer sortable
- Notes: Display issue on small (mobile) screens

15-06-2026: 26.0.34
- Support: Set customer to null when user is deleted
- Finance: Missing quotes in content-disposition filename
- Core: fixed problem where you could access controllers of not installed modules
- Files: Attempt to restore old version if moving new file somehow fails
- Timeregistration3: Added customer column to list view

08-06-2026: 26.0.33
- Core: Prefix SSE state counter key with database name so it won't conflict with multiple instances
- Kanban: Collapse sidebar
- pdfeditor: debug exceptions
- reminders: Sanitize reminder input (Fixes XSS security issue)
- onlyoffice: better error message when URL provided by ONlyOffice is different from configured
- reminders: Sanitise reminder input (Fixes XSS security issue)
- Tasks: prevent exception when sorting by project without projects3 being installed
- Comments: flickerless reload
- core: html editor clears style attributes with clear formatting too
- Kanban: smoother rendering and fixed reordering bug when dropping underneath the other cards
- Tasks / Support: make priority sortable (cherry-pick from 6.8)


01-06-2026: 26.0.32
- Core: SSE uses apcu if available to check changes every second. When an entity is modified a state counter is 
  incremented and SSE will check if the change was relevant for the user via DB queries. This keeps to amount of DB 
  queries for SSE to a minimum.
- Core: Fixed summing up values in each loops. Also strip newline straight after template tag
- Calendar: Event category selection dropdown will show category colors.
- Core: OTP field will show numeric keyboard on mobile and filter pasted codes
- Calendar: fixed incorrectly showing the event is in the past when inviting others.
- Core: disable output_buffering for SSE
- Core: Put export operations in a background process and notify when ready
- Projects3: Added expense tracking and invoicing
- Core: Optimized export performance for large datasets
- Support: Fixed sorting on customer
- Core: Title texts can be copy pasted
- Notes / Calendar / Projects3: Collapsible sidebar
- Core: In comments sort mention results and show directly when @ is pressed. Escape cancels popup properly now.
- Finance: Put invoice attachments before template attachments
- Core: Fixed AutocompleteField not submitting when emptied because it didn't know it was modified if empty.
- Files: hide portlets if user has no main access
- Tasks / Support: hide delete button if permissions do not allow deleting a task
- Tasks / Support: hide tasklist context menu items if user has no manage task lists permissions
- Core: Fixed slow browser problem when making a lot of changes to the User (by selecting task lists or note books etc.)
- Support / Supportclient: Focus editor when opening ticket

21-05-2026: 26.0.31
- Support: Migrate categories to support module
- Multi instance: Remove studio package creation as php fpm on debian is hardened and doesn't allow file creation in /usr/share/groupoffice
- Notes: Fixed overflow problem
- Core: Combobox list in GOUI misaligned
- Core: Fixed header bug in range download causing Firefox not to play mp4 files
- Core: Fixed template bug. html entity decode before evaluating expressions
- Core: Fixed template parser failing to handle some if statements with variables containing math operators
- Projects3: Added project templates
- Filesearch: Fixed results not being filtered when using it as an admin

18-05-2026: 26.0.30
- Calendar: show icons in monthview
- Calendar: removed extra hr in event context menu
- Calendar: Event locations in overview are clickable "Web" links when they start with http(s)
- Alerts: recurring events would show with the start date of the series instead of the occurrence
- Core: Upload error fix in detail panels
- Calendar: Fixed typeerror when importing ICS. Issue #1509
- Calendar: Fixed jumping calendar list when working with a read only calendar
- Comments: set comment editor in modal mode to prevent focus stealing
- Supportclient: wider default width for center panel
- Tasks: paginate tasklist grid at 50
- Billing: Fixed some orders changing to status paid when migrating
- Finance: Add shipping and invoice address to detail panel

13-05-2026: 26.0.29
- Supportclient: Fix toggle west panel 
- Supportclient: set minimum permission level for support lists to custom 'Submit as customer' level
- Supportclient: fix display of grouping in support lists
- Files: fix DE translations, clean duplicate keys, make sure that some strings are actually being translated"

12-05-2026: 26.0.28
- Core: TemplateExpressionEvaluator in wrong place leading to incorrect PDF templates
- Finance: fixed bug in status history logging

11-05-2026: 26.0.27
- Calendar: Added location in calendar views. (if any)
- Support: Separate Support categories from task categories
- Contracts: Enable exports for all users
- Notes / Projects3: Add button UI consitency with other modules
- Email: Delete attachments when there's only one
- ldapauthenticator: Handle DbException in syncing LDAP users and groups
- Core: Let GC delete ACL for folders
- Tasks: Don't set syncToDevice when subscribing to task lists
- Support: Wrong label for created by resulting in duplicate Customer column
- Support: An extra day was added to modified at
- Core: Fixed race condition in combobox loading a related entity record
- Finance: Migrate billing module statuses and status history
- Finance: New status history feature
- Savemailas: Disable saving file into Group-Office if no main access to files module 
- Finance: Added 'credit note' book type
- Email: Fixed bug where adding an email to an existing contact didn't save
- Comments: fix error in comments list with edited comments
- Core: Replace eval() with an expression evalutator. Fixes RCE - GroupOffice TemplateParser eval() via Contact/labels

04-05-2026: 26.0.26
- Maildomains: fix display of active column in aliases table #1482
- Core: increase max size of email template subject field
- Leavedays: Holidays type error fixed
- Fixed: ACL bug related to 4519e840 #1485
- Savemailas: Fixed eventwindow not opening a second time from save mail as
- Finance: Fixed drag and drop in finance between groups
- Core: Fixed infinite loop when installation is disabled
- Supportclient: Show ticket ID in title in east panel
- Support: When migrating find principal by email if not a user
- Core: SQL build error when using bind parameters in nested subqueries. (Found in address book age filter)
- Core: Updated German translation and fixed some typos.
- Multi instance: Disconnect Mysql connection when checking if instance is installed.
- Core: Fixed: Installer breaks on first load: htmlentities($_POST['username']) not null-safe in install/install.php #1496
- Core: Hints for colors in System Settings -> Appearance
- Bookmarks: Permissions were not implemented correctly. Fixes Unhandled Promise Rejection: [object Object] when trying to delete a bookmark. #1498
- Forms: export sets labels as column names for fields

20-04-2026: 26.0.25
- Calendar: Event location field allows free text input
- Core: Fixed holidays error in billing because of type and case problem in generate() function
- Calendar: update category list according to selected calendar in event window
- Email: Remove old code which had an authenticated stored XSS vulnerability
- Core: Validate user ID param when saving settings
- Calendar: Fix error when in account dialog when you don't have permissions to the calendar.
- Emailfavorites: Fix error when you don't have permissions
- Tasks: On migration subscribe to tasklists owned by the user
- Support: Don't process @mention on migration
- OTP: explicitly log username and IP upon wrong authentication
- Email: Do not show 'save to personal folder' button if no access to files module
- Forms: increase maximum size of field length

14-04-2026: 26.0.24
- Support: Mail sending was broken if SMIME was not configured
- Notes: Fixed note dialog on mobiles
- ActiveSync: Missing MSTZ function

13-04-2026: 26.0.23
- Support: Threading issue when someone sent more than one email within the import interval (5 mins).
- Files: Better validator for folder names for Windows compatibility (cherry-pick from 6.8)
- Updated Japanase translations. Arigato HIRA Shuichi
- Updated Czech translations. Thanks to Mareg
- Calendar: Only process invitations for enabled users and don't fail if one user fails
- Core: Cleanup some old entities
- Files: Move to trash could accidentally remove selected tree folder instead of selection in the thumbnail view
- Forms: set maximum length validation for label and hint fields

09-04-2026: 26.0.22
- Update GOUI version

09-04-2026: 26.0.21
- Calendar: State mismatch for this and future will cancel the creation
- Comments / Core: Fixed some upgrade issues where table collation was incorrect
- Savemailas: Fixed save as note
- Tasks / Support: Set default task list when creating a new task/ticket from other modules
- Notes: Open note when creating a new note
- Workflow: make permissions depend on mayManage
- Core: log error in apache log when token invalid
- Files: fix 'Move to trash' in tree context menu
- Billing: Fixed type error in billing when duplicating orders


02-04-2026: 26.0.20
- imapauth: Fixed login problem for new users

31-03-2026: 26.0.19
- Core: Fixed login problem with history and permission check on acl ownerr
- Files: Trashed folders do no longer show in the tree

30-03-2026: 26.0.18
- Files: Fix ACL error when moving folder with subfolders as a normal user
- Studio: fix bug in generating ActItemEntityCombo 
- MS Teams: Fix for MS bug when curl uses http2 and ALPN
- Savemailas: Tasks in email list function always queried all linked e-mails
- Core: Reset entity store when opening account settings to avoid lots of changes requests
- Core: Set 'to' if you are an admin in core/Notify/mail controller
 
 
24-03-2026: 26.0.17
- Addressbook: Fixed SQL Injection vulnerability in contact filters
- Core: Fixed: Typed property SmtpAccount::$id must not be accessed before initialization #1462

20-03-2026: 26.0.16
- Files: fix file browser button for older modules
- Core: Convert dates to user timezone in spreadsheet export

16-03-2026: 26.0.15
- Oauth2client: Workaround MS bug where it returns 404 if http2 is used with alpn. This happened on Debian Trixie.

13-03-2026: 26.0.14
- Core: Added LT translations.
- Files: fix error when cleaning out the trash and a file or folder does not exist anymore in the database.
- Core / CalDAV: Compare dates with date time format for database. This fixes an issue with CalDAV where the datetime object is different in timezone but this has no effect in the database. Therefore the event wrongfully thought the start time was changed and the participant status was reset.
- CalDAV: etag was always immediately changed for new events leading to a resync after a first accept
- Core: Fixed bug where SSE and z-push would constantly clear the cached database scheme
- Files: Fixed issue where a sub folder could appear twice in the shares tree

09-03-2026: 26.0.13
- Core: Tooltip was not removed if the target's parent was removed
- Core: Replaced unsafe MaestroError/php-heic-to-jpg lib with imagick PHP extension to support HEIF image files.
- Core: PHP 8.5 compatibility issues
- Address book: Fixed contact sort order when showing names as  "lastname, firstname". Fixes #1219
- Core: Also treat / and \ as white space in searching. Fixes Search in note title, is not contains string #1340
- Core / Sync: fix database exception when saving new user
- Projects3: Webdav support for projects3

06-03-2026: 26.0.12
- LDAP: Fixed LDAP authentication not work #1444
- Core: Fixed encoding issue after moving grid columns
- Calendar: Fixed issue: No email when a participant confirm or decline #1437
- Core: Fixed Authorization bypass: IDOR in SmtpAccount/test, Calendar downloadIcs, DavAccount/sync + missing admin checks #1447
- Core: Fixed Authenticated Remote Code Execution via PHP Insecure Deserialization in `AbstractSettingsCollection`
- Core: Fixed Self XSS in GroupOffice Installer License Page (install/license.php)

02-03-2026: 26.0.11
- Comments: Fixed comment routing from search
- Support: Search in comments too

28-02-2026: 26.0.10
- Tasks: Fixed subscribe to task lists
- Comments: Images didn't load in edit dialog
- Comments: Fixed markup for lists
- History: Fixed invalid formatting of changed details
- Core: Fixed xss vulnerability in external function handling
- Core: Fixed xss in installer

24-02-2026: 26.0.9
- Core: Fixed RCE vulnerability.

24-02-2026: 26.0.8
- Core: Allow archiving if you have "mayChangeUsers" permission
- Support: fixed "Save e-mail as ticket" function
- pdfeditor: Fixed GO 26.0.7 internal PDF-editor refuses saving #1428. It assumed GO is installed in the root.
- Core: Fixed comments not reloading when edited
- wopi: add clipboard-read and clipboard-write permissions
- Contracts: remove redundant customer field
- ActiveSync: Fixed: Issues with Z-push and v16.0 instanceid handling. Fixes Error in Z-Push/src/lib/request/sync.php at line 559: Class "GSync" not found #1426
- Calendar: Fixed display issue of read only events in the calendar
- Core: Fixed SQL injection vulnerability in deprecated code that's removed now

18-02-2026: 26.0.7
- Core: Check if export is not empty.
- LDAPAuthenticator enable and optionally enforce TOTP workflow (cherry-pick from 6.8)
- Support: Implemented quote collapsing in support
- Assistant: When file is locked warn about it and download it read only.
- Calendar: Added start page widget
- Core: A bookmark with "Behave as module" could mess up sort order
- Oauth: Correct wrong username in email account
- 
09-02-2026: 26.0.6
- jitsimeet: Add sub to jwt
- davclient: Add option to disable SSL validation
- MS Teams: meeting gets decription with meeting id, passcode and meeting options link. Teams event is also set with subject and meeting time
- Finance: Migrate from billing didn't copy frontpage text to greeting and sometimes address was missing
- Finance: New book option to make items read only after they have been sent
- Core: Fixed inserting links with Safari in email composer

02-02-2026: 26.0.5
- Core: fixed Security vulnerability Remote Code Execution (RCE)
- Core: Only allow http(s) protocols in httpclient for security reasons. Fixes SSRF and File Read in WOPI service discovery.
- Core: Remove debug and info from client with ctrl+f7 for security reasons
- Core: removed old code and restricted User access to admins or users with "mayChangeUser" permissions
- Files: Remove url in link in FilePanel.js to avoid confusion with other links
- Finance: FinanceStatus::$color can be null
- Email: Fixed  RCE - Command Injection via TNEF Attachment Handler

 29-01-2026: 26.0.4
- calendar: Fixed create link field in event dialog
- Core: Cron jobs no output buffering and debug memory
- Core: New config options for mail debugging (mailerDebugHost and mailerDebugPort)
- Core: Exit with error immediately when config file can't be loaded. It hung endlessly on require.
- Core: New config options for mail debugging (mailerDebugHost and mailerDebugPort)
- Calendar: Fixed calendar load problem if a relation with id="0" was fetched. In this case modifiedBy was '0' after]
  migrating an ancient 4.0 version.
- Wopi: Removed references to business package. Fixes 26.0.3 module store complains about missing module files #1409
- Business: cascade managers when user is deleted
- Calendar: Add participant on blur
- Core: updated Italian translation. Thanks Alexander!
- Kanban: was missing
- PDF Editor: New module for annotating PDF files
- Email favorites: New module to bookmark email folders
- Core: Only lock set operations for the same entity as it blocked serverclient requests to the same group-office instance.
- Email: Fixed dropzone flickering when dropping files

20-01-2026: 26.0.3
- wopi: Was still not available without a license

19-01-2026: 26.0.2
Initial release: https://www.group-office.com/blog/2026/01/groupoffice-26.0-released
