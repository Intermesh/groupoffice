# GroupOffice

Write the product name as "GroupOffice" in new text (changelog, messages, comments, docs), not "Group-Office" or "Group Office". Older code and changelog entries still use "Group-Office"; leave those unless asked.

## Reuse existing code

Before writing any helper or utility (IP/CIDR, string, date, URL, file, crypto, etc.), search for existing functionality and reuse or extend it instead of duplicating it. Check at least:

- `www/go/core/` (e.g. `IpAddress`, `StringUtil`, `Url`, `DateTime`, `Crypt`)
- the surrounding module/namespace of the code you're changing
- `git log -S<keyword>` / grep for the concept by name and synonyms

Mention in your reply which existing util you found and reused, or that none exists.

## Prefer the new stack

We are migrating away from legacy code. When writing new code or changing existing code, favor the new frameworks:

- **Frontend: use GOUI where possible.** ExtJS is the old framework and the goal is to replace it with GOUI. Don't build new UI in ExtJS unless there is no GOUI alternative.
- **Backend: favour `go\core` over `GO\Base`.** `GO\Base` is the old code base; new code belongs in `go\core`.
- **API: JMAP.** The goal is to rewrite everything to JMAP. Expose new functionality through JMAP (`go\core\jmap`) rather than legacy controllers/RPC.


## Running tests

#### PHP
Run phpunit as `www-data`, never as root. Use `tools/phpunit <path>` from the docker-groupoffice-development checkout (it runs as `www-data`; `-c <service>` picks another container than `groupoffice`, `-m install|upgrade|existing` the mode, default `install`, and `existing` runs against the existing database with Xdebug) or `docker compose exec -u www-data groupoffice ...`. Running as root creates root-owned files in `/tmp/phpunit`, `/tmp/groupoffice` and `/var/lib/groupoffice` and breaks the tooling. Tests live in `tests/` (`/usr/local/share/src/tests` in the container).

#### Typescript (GOUI)

See `www/views/goui/CLAUDE.md` for running and writing mocha tests.

## Environment

The app runs in Docker (the docker-groupoffice-development checkout, service `groupoffice`, with a `db` service for MariaDB). This repo is mounted as the source. Run PHP, phpunit and CLI commands inside the container, not on the host.

### Feature branches get their own worktree and container

Work on a new feature branch in its own setup, not in a shared checkout, so that sessions don't share the checkout, the test database or `/var/lib/groupoffice`:

- A git worktree `src/<branch>` of the docker-groupoffice-development checkout. The nested repositories (`www/go/modules/business`, `www/go/modules/intermesh`, `www/promodules`) need their own worktree on the same branch name. Recreate the `www/modules` symlinks into `../promodules` and run `git submodule update --init` for the GOUI submodules.
- A service `groupoffice-<branch>` with its own port and volumes in the local `compose.override.yaml`. It reuses the image of `groupoffice-develop` (`pull_policy: never`).
- Its own database `groupoffice_<branch>`: a fresh install or a copy of `groupoffice_develop`. For a copy, copy develop's `/var/lib/groupoffice/defuse-crypto.txt` into the new data volume too, otherwise the stored passwords can't be decrypted.
- `www/vendor` (composer), `www/node_modules` and the compiled ExtJS stylesheets (`scripts/install-npm.sh`) must exist before the container starts.
- Run the branch's tests in its own container: `tools/phpunit -c groupoffice-<branch> <path>`.
- "New project", "new checkout" or "dev container" means this setup, not a separate repository.
- When a request can mean different setups, name the one you'll use and ask before building it.

## Commits and changelog

- Commit each feature or fix in separate commits.
- Commit messages are short and start with a type or module: `Fixed: ...`, `Core: ...`, `Files: ...`. Reference the issue number when there is one (`#1593`).
- User-visible changes get a line in `CHANGELOG.md` (except in de branch "develop") Unreleased entries go at the top of the file, above the newest version header, as `- Module: description #issue`. Security fixes are written so that a user understands the impact and any config they need to change.
  Never commit CHANGELOG.md. This will be reviewed manually and committed by hand.
- Never push to origin.

## Database changes

Schema changes go in the module's `install/updates.php` as a new entry keyed by timestamp (`$updates['YYYYMMDDHHMM'][] = "SQL"` or a closure). Never edit an existing update entry, because it has already run on installations. Core updates are in `www/go/core/install/updates.php`. Update `install.sql` only if the module has one for fresh installs.

## Translations

Never hardcode UI text. Use `go()->t("Text")` in PHP. The English text in the code is the key and the source, so new strings need no entry in `en.php`: it only holds entries whose English differs from the key, such as symbolic keys (`mayManage`), the module `name`/`description` and arrays. Translations live in the module's `language/<lang>.php`; core translations are in `www/go/core/language/`.

- The English text is the key, so it must be correct English: no typos, no Dutch or German. Fixing a key means changing the source and every language file; if the corrected text already exists (often in core), remove the old entries instead of renaming them.
- Argument order differs per stack (`go()->t`, `GO::t`, ExtJS and GOUI `t()`), and swapped arguments silently fall back to core. Use the `translations` skill for the argument order, core vs module files, adding entries and the dev module export/import.

## Permissions and security

- Every new JMAP entity and controller must enforce ACL. Use `Entity::hasPermissionLevel()`, `applyAclToQuery()` and `internalGetPermissionLevel()`, and don't skip them for convenience.
- Admin-only or privileged behaviour needs a test that proves the guard actually fires. Recent fixes (#1593) were guards that never triggered.
- Don't trust client-supplied properties on save, and never expose secrets to the browser.
- Take the client IP from the existing `IpAddress` util, never from `X-Forwarded-For` directly.
- The database collation ignores accents and case, so a match in a query is not proof that two values are the same: `john@exämple.com` also finds `john@example.com`. After finding an account by e-mail address or username, compare it with `go\core\mail\Util::isSameAddress()` before you give access or send something secret, and send to the stored address, never to the one from the request. The Semgrep rule `go-user-by-email-without-exact-match` checks this for lookups with `User::find()`.
- In controller methods, load entities with `$this->getEntity()` or `findEntity()`, which check read permission, not `Model::findById($params[...])`, which checks nothing. Methods that change data or send mail need a write or manage check on the entity or its container.
- Don't override `checkModulePermissions()` to return true without another guard, don't pass `$params` straight to `setValues()`, and don't return SQL in responses unless the debugger is enabled.
- When you change a public controller method, check its permission guard first. Every public method of a JMAP controller can be called by any user with access to the module.
- Document the permission of every custom controller method with `@apiPermission` (shown in `/api/doc.php`). `tests/go/core/jmap/ControllerPermissionTest.php` fails when a public controller method has no recognisable permission check. When access to the module is really enough, start the text with `Module access:` and give the reason; when the check is elsewhere, start with `Checked in <Class::method()>:`. Tag a custom method that only reads with `@apiReadOnly`: clients that may only read, like AI assistants with read access, can then call it. A method without the tag counts as one that changes data.

## Writing tests

### PHP
- Tests are PHPUnit (config `tests/phpunit.xml`, suites `core`, `modules`). They run against a real installed database, not mocks, via `tests/bootstrap-install.php`.
- Mirror the source namespace: `go\core\util\IpAddress` is tested in `tests/go/core/util/IpAddressTest.php`. Module tests go in `tests/go/modules/<package>/<module>/`.
- Classes extend `PHPUnit\Framework\TestCase`, are named `<Class>Test`, and use `testSomething` methods. Use data providers for many inputs (see `IpAddressTest`). A leading underscore (`_testFoo`) disables a test, so don't use it for new ones.
- For ORM and JMAP behaviour, follow `tests/go/core/orm/EntityTest.php` and `tests/go/core/jmap/`. Test entities live in the `community/test` module.
- Suggest creating tests when they will benefit security and stability of the system
- Leave the database as you found it: delete the entities you create.
- Write tests with performance in mind; the whole suite runs often. `setUp()` runs before every test and every data provider row:
  - Create fixtures that tests only read (users that act, groups, permissions, books, module tables of `ModuleTablesTrait`) once per class in `setUpBeforeClass()` and remove them in `tearDownAfterClass()`. Create what a test changes in the test itself or in `setUp()`. See `tests/go/core/controller/UserTest.php` and `tests/go/modules/business/finance/controller/FinanceDocumentTest.php`.
  - PHPUnit doesn't call `tearDownAfterClass()` when `setUpBeforeClass()` fails, so catch the exception there, clean up and throw it again.
  - Check a class with shared fixtures with `--order-by=random`: a test must not depend on what another test changed.
  - Hash passwords and secrets with `go\core\util\Password::hash()`, not `password_hash()`. The tests set a low cost with `passwordHashCost` in `tests/config.php`; the default cost takes 0.2 seconds per hash.
  - Don't call external services. The test bootstrap disables the pwned module for that reason.
  - Find slow tests with `--log-junit <file>`, which records the time of every test.
- Run a single test: `tools/phpunit <path>` (see "Running tests").

### Typescript (GOUI)
- See `www/views/goui/CLAUDE.md`.
- `goui` and `groupoffice-core` are git submodules (see "GOUI and groupoffice-core submodules"): commit the change and its test in the submodule, then the submodule pointer in this repository.

## GOUI frontend

Use the `goui-frontend` skill when converting ExtJS 3.4 views to GOUI, building a module's `views/goui` folder or styling it. Don't use inline styles; use GOUI's classes or a class in the module stylesheet.

### GOUI and groupoffice-core submodules

- `@intermesh/goui` and `@intermesh/groupoffice-core` are git submodules in `www/views/goui/goui` and `www/views/goui/groupoffice-core` (see `.gitmodules`), and npm workspaces in `www/package.json`. npm builds the workspaces in path order, not in the listed order, which is fine: the module builds don't use GOUI's `dist`, as esbuild keeps `@intermesh/*` external and the styles import GOUI's SCSS source. `www/node_modules/@intermesh/goui` links to the submodule, not to a package from the npm registry or a `links` checkout. Don't add them back as registry dependencies or with `npm link`.
- The submodules track `develop` of both repositories. `git submodule update --init` checks out the commits this repository pins; `git submodule update --remote <path>` moves to the newest commit of the branch. Work on a branch in the submodule, not in a detached HEAD.
- Changing GOUI: commit (and test) in the submodule first, then commit the new submodule pointer in this repository in a separate commit. The build checks out the pinned commit, so an unpinned change doesn't end up in a release.
- `npm install` in `www` (or `npm ci`, as `scripts/install-npm.sh` does in the build) builds every workspace through its `prepare` script. Run `npm run build` in a submodule after changing it, or `npm start` there for watch mode. `dist` is ignored by git.
- Publishing to npm is only needed for stable releases or other users of the packages, not for develop builds. Bump the version in the submodule's `package.json` when you publish.

## Encoded business modules

The release build (`build/build.sh`) encodes every PHP file of `go/modules/business/*` and the pro modules with SourceGuardian, except `Module.php`. Without the loader, loading an encoded file ends PHP: it isn't an exception, so `try`/`catch` can't stop it, and an upgrade or cache rebuild fails. Dev checkouts aren't encoded, so you won't see this locally.

- Code outside a business module must not load its classes until it has checked the module, through its unencoded `Module.php`: `class_exists(...\Module::class) && ...\Module::get()->isAvailable()` (see `GO\Email\EmailModule::defineListeners()`). `class_exists()` on any other class of the module loads the file. Using `Foo::class` as a string or in a `use` statement is safe.
- Take extra care in `defineListeners()`: it runs for every enabled module on every cache rebuild, including the one at the end of an upgrade. `tests/go/core/event/ListenersTest.php` rebuilds the cache with the business modules unavailable and fails when one of their other classes is loaded.

## Static analysis

- PHPStan (level 3) runs in CI against a baseline: new code should not add errors. Fix an error instead of adding it to the baseline, and never regenerate the baseline with plain `phpstan` locally. Use the `static-analysis` skill for running it and updating the baseline.
- Semgrep and Qodana run on the codebase as well. Don't introduce findings such as SQL built from user input, and don't commit secrets.
- Don't analyse or edit vendored code, `activesync` or Z-Push (excluded in the configs).

## PHP style

- Indent with tabs, not spaces. Opening brace placement follows the file you're editing (existing code mixes styles, so don't reformat lines you aren't changing).
- Use namespaced `go\...` classes with PSR-4 style paths matching the namespace, and `go()` instead of `GO::`.
- Add parameter and return types to new methods (the minimum supported PHP version is 8.4, so no 8.5+ features such as the pipe operator `|>`, `clone()` with properties, `#[\NoDiscard]` or `array_first()`/`array_last()`). Write a short docblock for public methods, as in `go\core\util\IpAddress`.
- Don't make unrelated formatting changes. They hide the real change in diffs.
