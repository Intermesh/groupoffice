#!/usr/bin/env python3
"""Checks that databases of an old GroupOffice branch upgrade correctly to a new one.

The database stores per module how many updates have run, not which ones. The installer sorts the updates by timestamp
and skips that number. So the sorted updates of the old branch must be the start of the list of the new branch. If not,
an upgrade silently skips an update or runs one twice.

Usage, from the root of the groupoffice checkout: check-updates.py <old ref> <new ref>
For example: check-updates.py origin/master origin/develop

Checks this repository, business and promodules. Exits with 1 when the order differs.
"""
import os
import re
import subprocess
import sys

REPOSITORIES = [".", "www/go/modules/business", "www/promodules"]
UPDATES_FILE = re.compile(r"(^|/)install/updates(\.inc)?\.php$")
UPDATE = re.compile(r"^\s*\$updates\[\s*['\"]?(\d+)['\"]?\s*\]\s*\[\s*\]\s*=", re.M)


def git(repo, *args):
	return subprocess.run(["git", "-C", repo, *args], capture_output=True, text=True, errors="replace")


def timestamps(source):
	return sorted(UPDATE.findall(re.sub(r"/\*.*?\*/", "", source, flags=re.S)))


def main():
	if len(sys.argv) != 3:
		sys.exit(__doc__)

	old, new = sys.argv[1:]
	failed = False

	for repo in REPOSITORIES:
		if not os.path.exists(os.path.join(repo, ".git")):
			sys.exit(f"{repo} is not a git checkout. Run this from the root of a complete groupoffice checkout.")

		for ref in (old, new):
			if git(repo, "rev-parse", "--verify", "--quiet", f"{ref}^{{commit}}").returncode:
				sys.exit(f"{repo} has no {ref}. Fetch it first.")

		for path in git(repo, "ls-tree", "-r", "--name-only", old).stdout.splitlines():
			if not UPDATES_FILE.search(path):
				continue

			target = git(repo, "show", f"{new}:{path}")
			if target.returncode:
				print(f"GONE   {repo}/{path}: removed or moved, compare it by hand if the module was renamed")
				continue

			before = timestamps(git(repo, "show", f"{old}:{path}").stdout)
			after = timestamps(target.stdout)
			if after[:len(before)] == before:
				continue

			failed = True
			i = next((i for i, (a, b) in enumerate(zip(before, after)) if a != b), min(len(before), len(after)))
			print(f"SHIFT  {repo}/{path}: differs from update {i + 1}, {old}: {before[i:i + 3]}, {new}: {after[i:i + 3]}")

	print("Order differs, see SHIFT" if failed else "Order of the updates is the same")
	sys.exit(1 if failed else 0)


if __name__ == "__main__":
	main()
