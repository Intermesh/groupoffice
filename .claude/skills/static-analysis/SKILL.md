---
name: static-analysis
description: Running PHPStan, Semgrep or Qodana on GroupOffice, fixing PHPStan errors, and updating or regenerating the PHPStan baseline (core or a module in its own repository).
---

# Static analysis

- PHPStan (level 3, config `tests/phpstan.neon`, covers `www/api` and `www/go`): from `www/` run `composer go:analyse` (inside the container). It runs in GitHub Actions (`.github/workflows/phpstan.yml`); existing errors are in `tests/phpstan-baseline.neon`, so only new errors fail.
- Fix an error instead of adding it to the baseline. After fixing an old error, lower its count or remove its entry in the baseline by hand.
- Regenerate the baseline only with `scripts/phpstan-baseline.sh` (on the host), which analyses a copy without the modules of other repositories, like CI does; locally the business and customer modules add their own errors (see `tests/phpstan-baselines.php`).
- A module folder in its own repository has its own `phpstan-baseline.neon`; regenerate it in the container from `www/` with `php ../scripts/phpstan-module-baseline.php business`.
- Semgrep (`scripts/semgrep.sh`, security rule sets for PHP, JS/TS and secrets) and Qodana (`qodana.yaml`) run on the codebase as well.
