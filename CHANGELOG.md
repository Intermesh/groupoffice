28-12-2026: 26.1.6
- Security fixes from 26.0.73

24-12-2026: 26.1.5 
- Core: New main layout built with GOUI (Login, Tabs, Launcher and Settings)
- Core: Improved responsive interface for phones and installed app: compact lists, multi-select and mobile friendly search, history and settings.
- Core: Guided tour for new users, "What's new" after an upgrade and a welcome window for the administrator after installation.
- Core: Restore unsaved changes in dialogs when the browser closes unexpectedly or accidentally.
- Core: Security: files, attachments and images can only be downloaded by users who may read them.
- Core: Removed the allow_themes option, the Google Authenticator module (use OTP) and the Studio module.
- MCP: Connect AI assistants like Claude and ChatGPT to GroupOffice, now a free community module. Existing keys and connections keep working.
- GroupOffice Docs: New community module for Euro-Office (also supports ONLYOFFICE).
- GroupOffice Docs: Invite guests without an account to view or edit a document.
- GroupOffice Docs: AI assistants can read and edit documents as tracked changes, and comment on spreadsheets and presentations.
- Webpush: New module for push notifications to your browser or installed app.
- Absence: New beta module for leave requests, approval and budgets, with a migration from leave days.
- Business: Employees, activities and settings managed in separate panels from the launcher.
- Files: A background job prepares the files for the future files module replacement, without extra disk space.
- Support: Private notes and drafts in the comment thread. AI assistants write replies as drafts.
- Notes: Categories for notes, like in the calendar: global, per notebook and personal. Select them in the new collapsible panel to filter the notes. Personal categories are only visible to their owner. Administrators can let other users change the global categories with the new "Change global categories" right of the module
- Notes: The list of notes is compact by default now: two lines per note with the title, time, a preview of the text and the categories. Turn off "Compact list" in the menu above the list to go back to columns. On a phone the list is always compact
- Upgrade notes: The old MCP URLs (/api/page.php/business/mcp/...) keep working. The web server no longer needs the /onlyoffice alias. Projects now also checks importing projects, top level projects, printing the hours of others and the fees of the project analyzer on the server. `groupofficecli.php -r=files/prehash/status` shows how far the files job is. Deletes from phones are still checked against the permissions of the item, events older than 7 days aren't deleted by sync, and new contacts from a phone go to the default address book.
