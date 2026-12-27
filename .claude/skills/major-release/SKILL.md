---
name: major-release
description: Releasing a new major GroupOffice version (like 26.0 to 26.1, or 26.1 to 27.0) - checking that develop is ready, creating the maintenance branch, merging develop into master in all repositories, building, licenses, docs, and reopening develop as the next testing version. Not for minor releases like 26.0.72.
---

# Releasing a new major version

`develop` is the testing version and becomes the new stable version on `master`. The old stable version gets a maintenance branch. The examples are for 26.1.

The first number is the year of the release and the second counts the major releases in that year, starting at 0: 26.0 is the first of 2026, 26.1 the second, 27.0 the first of 2027. Planned in December 2026: 26.1, then 27.0. 26.1 is an exception: it keeps its number when it's released in 2027. For later releases, check that the number still fits the year of the release date. When a release moves to the next year, ask the user whether the number changes, before anything is built: it's also in the codename, the branches, the licenses and the docs. That is how 25.1.x testing became 26.0 in January 2026.

The steps are based on the 26.0 release of January 2026; look at that history when something is unclear (`git log --since=2026-01-12 --until=2026-01-30 origin/master`).

## Before you start

Ask the user for the new version, and confirm the names you derive from it:

| Name | Example | Used for |
| --- | --- | --- |
| `OLD`, `NEW` | 26.0, 26.1 | current and new stable version |
| `FIRST` | 26.1.6 | first stable release of `NEW`, see below |
| `OLD.x` | `26.0.x` | maintenance branch of groupoffice, business and promodules |
| `OLD` | `26.0` | maintenance branch of goui, groupoffice-core, docker-groupoffice and groupoffice-docs |
| codename | `twentysixone` | Debian distribution of `NEW` |
| next testing | 27.0 | version of `develop` after the release. Preferably the number of the next release, so testing and stable count on in one sequence; confirm it. |

`FIRST` depends on how `develop` was numbered:

- **Same number as `NEW`** (26.1.x testing becomes 26.1): continue counting. `FIRST` is higher than the last testing version, in `www/version.php` on `develop` and in the tags (`git tag -l 'v26.1*'`). Never go back to 26.1.0 or 26.1.1: those tags and packages exist, `build.sh` would replace the file of an existing GitHub release, and testing installations wouldn't get the update.
- **Another number** (25.1.x testing became 26.0): `FIRST` is `NEW.1`.

Rules:

- Work through the phases in order. Phase 0 is done well before the release. At the end of each phase, report what you did and what you found, and wait for the user before starting the next one.
- Never push, tag, build a release or publish. Commit locally and give the user the exact push commands. `build.sh` without `--test` publishes to GitHub, the Debian repository, SourceForge and Docker Hub, and Docker users of `latest` get the new major version with their next pull: only the user runs it, on the build server.
- Don't commit `CHANGELOG.md`. Prepare the text and leave it for review.
- Fetch every repository first, and stop when a work tree isn't clean. Compare with `origin/...`, because local branches can be behind.
- The checkouts are `src/master`, `src/develop` and one per maintenance branch (`src/250`) in docker-groupoffice-development. The docker-groupoffice, groupoffice-docs, debian-groupoffice-mailserver and debian-groupoffice-mailserver-antispam checkouts are next to docker-groupoffice-development. Ask when one isn't there.

## Repositories

| Repository | Stable | Testing | Maintenance |
| --- | --- | --- | --- |
| groupoffice, `www/go/modules/business`, `www/promodules` | `master` | `develop` | `26.0.x` |
| `www/views/goui/goui`, `www/views/goui/groupoffice-core` (submodules) | `main` | `develop` | `26.0` |
| docker-groupoffice | `master` | `testing` | `26.0` |
| debian-groupoffice-mailserver (Debian package and Docker image), debian-groupoffice-mailserver-antispam (Debian package) | `master` | `develop` | ask |
| groupoffice-docs | `latest` | ask | `26.0` |

Fixes are merged upwards: oldest maintenance branch, newer maintenance branch, `master`, `develop`. Customer module repositories (`www/go/modules/<customer>`) mostly have one branch; ask which ones need a maintenance branch.

## Phase 0: testing releases

Before a major release, `develop` is released as testing a few times. Only this finds problems with encoded modules, with upgrades of real databases and with the Debian packages. Ask the user which testing releases were done and what came out of them. Recommend another one when `develop` changed a lot since the last.

1. **Release everything together**, on the build server by the user:
   - GroupOffice: `./build.sh` on `develop` (`DISTRO="testing"`), which makes a GitHub prerelease, the Debian package and the Docker tag `testing`.
   - `groupoffice-mailserver` and `groupoffice-mailserver-antispam` in the Debian distribution `testing`, and the Docker image `intermesh/groupoffice-mailserver:testing` with `push.sh`. See phase 4, step 5. Raise `debian/changelog` first when something changed.
2. **Only testing tags.** A testing release never pushes the Docker tags `latest` or `NEW`.
3. **Published database updates are final**, also when they were only in a testing release. The installer counts them, so changing or removing one breaks the next upgrade of the testers. Fix a mistake with a new update.
4. **Release candidate.** Do phase 1, stop adding features and publish a last testing release. Let it run for one or two weeks on the live system of Intermesh and with a few customers. After that, only fixes go in, and a larger fix means a new candidate. The stable release is the same code with other release settings.
5. **Testers.** Tell them that a server on the `testing` repository or Docker tag gets the testing versions of the next major version after the release. To stay on stable they switch to the codename or tag of `NEW`.

## Phase 1: is develop ready?

Change nothing until the user has seen the results.

1. **Merges.** `master` must be merged into `develop` in every repository: `git rev-list --count origin/develop..origin/master` is 0. For the submodules, compare `origin/main` with `origin/develop`.
2. **Order of the database updates.** Run in `src/develop`:
   ```
   .claude/skills/major-release/scripts/check-updates.py origin/master origin/develop
   ```
   The database only stores how many updates of a module have run, and the installer sorts them by timestamp. An update that `develop` has before the last one of `master` is therefore skipped at the upgrade, and a later one runs twice. For each `SHIFT`, work out which updates are skipped and repeated:
   - Existing update entries may not be changed. Repair it with a new update in `develop` that does the skipped work only if it's needed (check for the column or table first).
   - Check whether a later update already repairs it. `registration` is such a case: `202612111000` adds the column of the skipped `202506251400`.
   - `GONE` is a removed or renamed module. A renamed module (`Installer::RENAMED_MODULES`) keeps its counter, so compare the old and new `updates.php` by hand.
3. **Minimum version.** `MIN_UPGRADABLE_VERSION` in `www/go/core/Installer.php` on `develop` must be an `OLD` version that is released, and every `OLD` update that `NEW` depends on must be in it.
4. **Upgrade test.** The database dump in `tests/upgradetest/` must be of version `OLD` and not older than `MIN_UPGRADABLE_VERSION` (`grep -ao "'databaseVersion','[^']*'"`). `tests/bootstrap.php` must import that dump. There are two dumps: the public one in groupoffice, and the one with the professional modules in the business repository (`www/go/modules/business/tests/upgradetest/`), which the tests use when it's there. If they're still of the version before `OLD`, the tests check an upgrade that customers won't do: update it first, see phase 6, step 4.
5. **Tests.** Run the whole suite on `develop` in both modes, from docker-groupoffice-development: `tools/phpunit -c groupoffice-develop -m install -m upgrade`. Also run PHPStan and Semgrep (`static-analysis` skill): the GitHub workflows only run on pushes to `master` and on pull requests, so `develop` may never have been checked.
6. **Requirements.** Compare the PHP version between `master` and `develop` in `www/composer.json`, `build/debian/debian/control` and `www/install/gotest.php`. They must agree with each other, with `--phpversion` of `ENCODER` in `build.sh`, and with the docs. The first build tests in `intermesh/groupoffice:latest`, which is still the `OLD` image, so its PHP version must be enough for `NEW`. A higher minimum belongs in the release notes, because customers must upgrade PHP or Debian first.
7. **Removed and renamed modules.** List modules that `master` has and `develop` doesn't, in all repositories. Upgrading disables a module that isn't available anymore. Each one needs a rename, a migration or a line in the upgrade notes.
8. **"Versions" tab for the licenses.** The versions of licensed articles are entered by hand in the article dialog of the catalog (phase 5, step 1). The tab comes from the module `intermesh/license` (`views/goui`), which extends the GOUI `ArticleDialog` of `business/catalog`. Check in the browser that it's there. `scripts/install-npm.sh` builds it, like all GOUI modules outside the npm workspaces. Those need their own `package-lock.json`.
9. **Release settings.** Search `develop` for the old version and codename: `git grep -nE '26\.0|twentysixzero'`.

## Phase 2: maintenance branch for OLD

Do this before `develop` is merged into `master`; afterwards `master` isn't the old version anymore.

1. Release the last fixes of `OLD` from `master` first, if the user wants to.
2. Create the maintenance branches from the stable branch in all repositories of the table.
3. On `OLD.x` of groupoffice:
   - `.gitmodules`: `branch = OLD` for goui and groupoffice-core.
   - `build/build.sh`: `BRANCH="OLD.x"`, and keep the `DISTRO` of `OLD`. Update the usage text too.
   - `build/build.sh`, `push_docker_image()`: it must not tag the image as `latest`, and must use the `OLD` branch of docker-groupoffice for `update_repo` and `push origin`. Otherwise the next security release of `OLD` replaces `intermesh/groupoffice:latest` with the old version and sets the old version in the Dockerfile on `master`.
   - `build/build.sh`, `github_release()`: add `--latest=false`, so GitHub doesn't show it as the latest release.
   - `build/build.sh`: `TEST_IMAGE="intermesh/groupoffice:OLD"`.
4. On the `OLD` branch of docker-groupoffice: `push.sh` must not push the `latest` tag.

## Phase 3: develop becomes master

1. In both submodules, merge `develop` into `main`.
2. In business and promodules, merge `develop` into `master`.
3. In groupoffice, merge `develop` into `master` with `--no-commit --no-ff`, and check these files before committing. Git often takes the `develop` value without a conflict:

   | File | Must be on `master` |
   | --- | --- |
   | `www/version.php` | not a version that is already released; `FIRST` is set in phase 4 |
   | `build/build.sh` | `DISTRO="<codename>"`, `BRANCH="master"`, `update_repo "$DOCKER_REPO" "$docker_dir" master`, and the usage text |
   | `.gitmodules` | `branch = main` for goui and groupoffice-core |
   | submodule pointers | the merged `main` commits, not the `develop` ones |
   | `CHANGELOG.md` | see phase 5 |

4. In docker-groupoffice, merge `testing` into `master` (it can have a newer PHP version), and check that `push.sh` still pushes `latest` and that `VERSION` in the `Dockerfile` isn't a testing version.
5. In debian-groupoffice-mailserver and debian-groupoffice-mailserver-antispam, merge `develop` into `master`, and check:
   - `debian/changelog`: the codename instead of `testing` (`push.sh` of the mailserver gets the Docker tags from it), a new date, and a version higher than the last testing version. The two packages have their own numbers.
   - `debian/control`: the minimum version of `groupoffice`, and of packages like dovecot. A higher minimum can mean that customers must upgrade Debian first, which belongs in the release notes.
   - Files that moved from one package to the other. The new package needs `Breaks` and `Replaces` with the last version of the other package that had the file, otherwise `dpkg` can stop the upgrade with "trying to overwrite". See `etc/dovecot/rspamd-controller.password` in `debian/control` of the antispam package, which moved there in 26.1. Test the upgrade of a server with both packages.
6. Check the result: `git diff origin/develop master --stat` only shows the files of the table and fixes you know of. Run the updates check again from the maintenance branch to `master`, and run the test suite in both modes in `src/master`.

Merging a maintenance branch into `master` later brings its release settings along. That is how `master` got `branch = 25.0` for goui in `.gitmodules` during 26.0. Check the files of the table after the first merge of `OLD.x`, and keep the values of `master`.

## Phase 4: build

The user does this on the build server. Prepare the commands and explain them.

1. **Debian repository.** `build.sh` only copies the reprepro configuration when the repository doesn't exist yet. Add the codename to `build/deploy/reprepro/conf/distributions` by hand, as a copy of the entry of `OLD`. Without it `reprepro include` fails, when the GitHub release is already published.
2. **Test build.** Use `./build.sh --test`. Install the package on a clean server and upgrade a copy of a real `OLD` database with professional modules. A development checkout isn't encoded, so only this finds problems with SourceGuardian.
3. **Licenses, before publishing.** See phase 5, step 1.
4. **Release.** Set `www/version.php` to `FIRST`, commit, push and run `./build.sh`. Then check the GitHub release, `apt-get install groupoffice` from the new distribution, and the Docker tags `latest`, `NEW` and `FIRST`. When testing releases had the same number, check that the GitHub release isn't marked as a prerelease.
5. **Mailserver.** `build.sh` doesn't build these, so they're easily forgotten. All three are required for a release:
   - The Debian packages `groupoffice-mailserver` and `groupoffice-mailserver-antispam`. In each checkout run `debuild --no-lintian -A`, then add the `.changes` file to the same repository as GroupOffice: `reprepro -b <build>/deploy/reprepro include <codename> ../<package>_<version>_all.changes`. Without them, customers who switch to the new codename get no mailserver updates and new installations can't install them.
   - The Docker image `intermesh/groupoffice-mailserver`: run `./push.sh` in debian-groupoffice-mailserver. It takes the version and distribution from `debian/changelog`: with `testing` it pushes the tags `testing` and the full version, with a codename `latest`, `NEW` and the full version. A maintenance branch would push `latest` too, so remove that tag there.

   Check with `apt-get install groupoffice-mailserver groupoffice-mailserver-antispam` from the new distribution, and by sending, receiving and reading a message with both the packages and the image.

## Phase 5: around the release

1. **Licenses.** A license contains the highest version it is valid for. When it's lower than the installed version, all professional modules stop working (`business/license/model/License.php`). The user adds `NEW` with the release date by hand in the "Versions" tab of every licensed catalog article on the GroupOffice of Intermesh (see phase 1, step 8 when the tab is missing). A contract gets `NEW` when it ends after that date. Verify with one contract that the new key says `NEW`. Customers must install the new key before they upgrade, so it belongs at the top of the release notes.
2. **CHANGELOG.md.** Start with the date, `FIRST` and the link to the blog post, then the highlights and the upgrade notes. Entries of testing releases with the same number stay below it. Fixes that were already released in `OLD` keep their own entries. Leave it uncommitted.
3. **groupoffice.** Update `RELEASE.TXT` (date, version and blog link), `publiccode.yml` (`softwareVersion`, `releaseDate`), `SECURITY.md` (supported versions and the testing version) and `scripts/deploy.php` (the hardcoded `/usr/local/share/groupoffice-26.0` path). Add the last `OLD` version to `scripts/upgrade-old-version.sh`.
4. **groupoffice-docs.** On `latest`: the codename in `install/debian.rst` and `upgrade/debian.rst` (3 places), the list of old manuals in `upgrade/debian.rst`, the upgrade path and license text in `upgrade/upgrade.rst`, the extra step in `upgrade/incremental-upgrades.rst` and the requirements in `install/requirements.rst`. Add `OLD` to `versions.json`, which is not in git, also where the docs are published.
5. **docker-groupoffice-development.** Add `<codename>.Dockerfile` (`FROM intermesh/groupoffice:NEW`) and use it in `compose.yaml` and the examples. Add a service and `src/` checkout for `OLD.x`. kbot works on `master`: tell the user that it makes its fixes for `NEW` from now on, and that its image must match.
6. **Release notes.** Offer a draft for the blog post, based on the changelog: what's new, requirements, license, removed modules, upgrade notes.

## Phase 6: reopen develop

1. Merge `master` into `develop` in all repositories (`main` into `develop` for the submodules).
2. Restore the testing values, which the merge just replaced: `www/version.php` to `<next testing>.0`, in `build.sh` `DISTRO="testing"`, `BRANCH="develop"` and the `testing` branch for `update_repo "$DOCKER_REPO"`, `testing` in `debian/changelog` of the mailserver repositories, and `branch = develop` for both submodules in `.gitmodules`.
3. Set `MIN_UPGRADABLE_VERSION` in `www/go/core/Installer.php` to a released `NEW` version.
4. **Update the upgrade data of the unit tests on `develop`.** `tools/phpunit -m upgrade` imports a database and data folder from `tests/upgradetest/`, and these must be of `NEW` now. Do this before the first testing release, not at the next major release. See commit `d5aff0fe95` for how it was done for 26.0.
   - Install the released `NEW` version, so from `master` and not from `develop`, in an empty database with an empty data folder. Use a temporary container, and never a copy of a real database: the dump is public. As `www-data`, in `www`:
     ```
     php cli.php core/System/install --adminEmail=admin@example.com --adminPassword=adminsecret
     php cli.php core/System/demo
     ```
   - Dump the database with `mariadb-dump` to `tests/upgradetest/go<NEW without dot>.sql` (`go261.sql`). Check that `databaseVersion` in it is at least `MIN_UPGRADABLE_VERSION`.
   - Copy `data`, `users` and `defuse-crypto.txt` from the data folder to `tests/upgradetest/<NEW without dot>data/` (`261data`). The key in `defuse-crypto.txt` belongs to this database, so always replace them together. Leave out `cache`, `log`, `tmp` and `sse-cli-counters.json`.
   - **Professional modules.** Create the second data set in the business repository, on `develop`. The script uses the released commits of a checkout, so check out `master` at the release tag, with the matching business and promodules:
     ```
     www/go/modules/business/tests/upgradetest/create.sh <checkout of NEW>
     ```
     It replaces the old dump and data folder there. Add modules that are new in the package to the list in `install.php` (like `PRO_MODULES` in `build.sh`), and new license products to `license.php`. This data and the license script must stay in the private repository, never in groupoffice: `build.sh` keeps the folder out of the package.
   - Change the file names in `tests/bootstrap.php` (`go260.sql` and `260data`), which apply to both data sets, and remove the old public dump and data folder.
   - Update the lists of removed and renamed modules in `tests/go/modules/business/UpgradeTest.php`. That test fails when the upgrade disables a professional module or skips its updates.
   - Search the tests for the old file name and for `INSTALL_UPGRADE`. Tests like `addressbook/install/UpgradeTest.php` expect rows of the old dump: remove them when they test an upgrade to `NEW` that is no longer possible, or adapt them.
   - Run the whole suite with `-m upgrade`, and again with the public data: `UPGRADE_DATA=/usr/local/share/src/tests/upgradetest`.
5. Tell the user how to keep the next upgrade working. As soon as `develop` has its own update in a module, every later update of that module on `master` causes a `SHIFT`, also when it's merged upwards with the same timestamp. So run `check-updates.py` after merging a schema change from `master` into `develop`, and add the repair update from phase 1 right away, while it's still clear what each update does.

When you're done, update this skill with everything that went differently.
