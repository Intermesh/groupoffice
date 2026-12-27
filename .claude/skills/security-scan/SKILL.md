---
name: security-scan
description: Sweeping GroupOffice for security problems by class (authorization, client-writable properties, legacy ACL gaps, system jobs, templates, SQL, XSS, CSRF, files, code execution, authentication) - the per-class search method for this codebase, how to verify and report a finding, and the log of past findings. Use for a periodic scan, after a security report, before a major release or to rerun the scan with a new model.
---

# Security scan

A read-only sweep that ends in a list of findings. Don't fix anything during the scan unless asked.

With an argument, sweep only that class (`authorization`, `writable-properties`, `legacy`, `system-jobs`, `templates`, `sql`, `xss`, `csrf`, `files`, `code-execution`, `authentication`, `secrets`). Without one, sweep all classes: that is expensive, so say so first when it wasn't asked for explicitly.

## Method

1. Read `findings.md` in this folder first. It holds what was found before, with the root cause. Start from those patterns: look for the same mistake in code that was written or changed since.
2. Work per class with the search method below. Most problems found by outside reporters had no dangerous function to search for: a check was missing. Those are only found by going through every entity, controller method or property and asking the question of that class.
3. The attacker is an ordinary logged-in user with default module permissions, unless the class says otherwise. "Only administrators can do this" is not a finding.
4. Verify before you report. Reproduce in a PHPUnit test with two ordinary users when it's server-side (see "Writing tests" in `CLAUDE.md`), or trace the complete path from the request to the effect and say that you only read the code. Never report on a pattern match alone.
5. After every confirmed finding, sweep for its siblings: the same property name in the other framework, the same finder in other callers, the same check in the other subclasses. One instance usually means more.
6. For every finding ask: can the class be closed in a base class, a test or a Semgrep rule instead of at this one place? Propose that as the fix. See "Closing a class".

## Classes

### authorization: permission judged on the wrong values

- `go\core\jmap\EntityController::updateEntities()` applies the client's changes first and calls `canUpdate()` after. A permission function that reads a property the client can set judges the request by its own content.
- List every `internalGetPermissionLevel()`, `canCreate()` and controller `canUpdate()`/`canCreate()` override: `grep -rn "function internalGetPermissionLevel\|function canCreate\|function canUpdate" www/go www/promodules`. For each, note the properties it reads and check if a client can write them (public, or has a setter, and not in `readOnlyProps()`).
- `AclItemEntity` checks the old and the new container. Classes that extend `jmap\Entity` directly and build their own permission don't.
- Since GHSA-hq29-f9f5-c5h7 the controller refuses an update that gives the user a higher permission level than they had on the stored entity. That doesn't cover create, a custom controller method that saves an entity itself, or a property with a meaning of its own that leaves the level as it is, like the owner of a calendar.
- Custom controller methods: every public method of a JMAP controller can be called by any user with module access. Check each one for `getEntity()`/`findEntity()` instead of `findById()`, and a write or manage check when it changes data. `tests/go/core/jmap/ControllerPermissionTest.php` only checks that some permission check is recognisable.
- `applyAclToQuery()` and `internalGetPermissionLevel()` must agree: a query that returns more than `get` allows leaks through `query`, filters and sort.

### writable-properties: the client sets what the server should own

- Public properties and setters of entities and of mapped `Property` models are writable in the API unless listed in `readOnlyProps()`. A setter is always writable: `readOnlyProps()` doesn't apply to it.
- Look for: ACL columns, owner and creator, foreign keys to something with its own permissions (`entityId`, `folderId`, `filesFolderId`, `calendarId`, `userId`), state the server keeps (`isSent`, tokens, hashes, counters, lock and expiry fields).
- Legacy: `AbstractModelController::filterProtectedAttributes()` strips the ACL, the owner and `ActiveRecord::systemAttributes()` for non-administrators. Check that a model lists its system attributes, and that an action doesn't call `setAttributes($params)` outside `submit`, `submitMultiple` and batch edit.
- A foreign key the client may set needs a permission check on the target, not only on the item.

### legacy: old framework without ACL

- `ActiveRecord` finders ignore the ACL unless asked: `findByPk`, `findByAttribute(s)`, `findSingleByAttributes`, relation getters (`$model->folder`, `$folder->files`), anything with `ignoreAcl()` or `\GO::$ignoreAclPermissions`.
- Trace them from request parameters (`$params[...]`), from templates and from exports.
- `checkModulePermissions()` overrides that return true, `allowGuests()`, `ignoreAclPermissions()`, actions that take a model class or table name from the request.
- Don't report: the `site` module (deprecated), the legacy `eval()` formats of grid columns (only injected call sites count).

### system-jobs: code that runs as the system for a user

- Cron jobs, mail, alerts, exports, imports, search indexing, sync and anything in `TemporaryState` as administrator. The permission must be checked for the user the result goes to, not for the current user.
- For each job: whose data does it read, who receives it, and can that user choose the item (an ID they can write)?
- Mail: send to the stored address of the user, never to one from the request; compare addresses with `go\core\mail\Util::isSameAddress()` (the database collation ignores accents and case).

### templates: user-written templates

- `go\core\TemplateParser` runs templates that users write (labels in the address book, e-mail and PDF templates). Every filter and every property a template can reach is an API.
- Check each `filter*()` method for a permission check on what it returns, what `getVar()` can walk into (relations, getters, legacy records), and what a filter prints (protected properties, hashes, tokens).

### sql

- Values are bound; names are not. Look for column names, table aliases, sort and group fields, operators and `LIMIT` that come from the request: filters, sort, import mappings, custom field options, legacy `FindCriteria`/`FindParams` and raw conditions.
- The new builder (`go\core\db`) escapes identifiers; legacy `FindCriteria` refuses backticks since 26.0.72. Raw SQL strings, `Expression` and `addRawCondition()` with request input are the remaining places.
- Never put a `go\core\db\Query` in a string: that output is for debugging.
- Don't report: SQL in responses of a dev installation with debug on.

### xss

- Stored text shown as HTML: ExtJS grid renderers, templates (`XTemplate`), tooltips (`qtip`), tree node text, `html:` config, GOUI `innerHTML`/`html` properties, legacy JSON responses.
- For each field a user can fill (names, subjects, descriptions, custom fields, file names, e-mail headers, feed content): find where another user sees it.
- Files that a browser runs: SVG, HTML and XML served inline from files, blobs, WebDAV and thumbnails.
- The sanitizer (`StringUtil::sanitizeHtml()` and friends): attributes the client treats as HTML, and content after malformed tags.
- Filters built on regular expressions (`filterXSS`, `detectXSS`) were bypassed more than once: test a fix with malformed markup (`<svg/onload>`, quoted `>`), not only with the reported string.
- Semgrep has rules for these; run it first (see the `static-analysis` skill) and scan by hand for what the rules can't see.

### csrf

- Old framework: actions that work without the security token, `checkSecurityToken` exceptions, state changes on GET, routes that accept a session without access token.
- Anything that takes a URL and fetches it (request forgery from the server): converters, feeds, avatars, OAuth and webhook settings. Check that the address is validated after DNS resolution and after every redirect, with the existing `IpAddress` util, and that IPv6 forms of internal addresses (NAT64, 6to4, Teredo, mapped IPv4) are refused. This is the class with the most repeated advisories.

### files

- Paths from the request (`../`), includes and autoloaders that take a name from the request, uploads that land where the web server runs them, archive extraction, shell commands with file names.
- Move, copy and compress: permission on the source, on the destination and on every subfolder, also through WebDAV.
- Download by ID or by link: blobs, versions, temporary files, expired links.

### code-execution

- `unserialize()` on anything a user can store or send, `eval()`, `call_user_func` and `new $class` or `$class::$method()` with a name from the request.
- Shell commands: every `exec`, `shell_exec`, `proc_open`, `system` and backtick. Check each argument for `escapeshellarg()` and for values that start with `-` (argument injection), also file names of uploads and attachments.
- Protocol injection: line breaks in values that go into IMAP, SMTP, LDAP, sieve or HTTP headers.
- Uploads: the extension and the folder decide if the web server runs the file.

### authentication

- Expiry of access tokens, an empty password passed to a directory server (an anonymous LDAP bind succeeds).
- Lost password, recovery codes, login links, OIDC/OAuth2/LDAP/IMAP account matching (look-alike addresses), app passwords and API keys, remember-me cookies, tokens in URLs, checks of "the current password" against the right account.

### secrets

- Secrets sent to the browser or to another server: stored passwords of accounts, OAuth tokens, hashes in API output, `var_dump`-like output, tokens in URLs and logs.

## Reporting

Per finding: what an ordinary user can do, the path from request to effect with `file:line`, how it was verified (test, or code only), which branches have the code (master, 25.0.x in `src/250`, 6.8.x in `src/68`), and the proposed fix with the siblings found. Order by impact. List what was swept and found clean, and what was not swept.

## Closing a class

A skill runs when somebody thinks of it; a rule or test runs on every commit. Prefer, in this order:

1. A guard in a base class (`EntityController`, `AclOwnerEntity::readOnlyProps()`, `AbstractModelController::filterProtectedAttributes()`).
2. A test that walks all classes, like `tests/go/core/jmap/ControllerPermissionTest.php` and `tests/go/core/event/ListenersTest.php`.
3. A Semgrep rule in `scripts/semgrep/`.
4. A line under "Permissions and security" in `CLAUDE.md`.

## After the scan

Add every confirmed finding to `findings.md`: one line with the root cause and the fix, under its class. Add findings of outside reporters too. When a finding doesn't fit a class above, add the class with its search method to this file.
