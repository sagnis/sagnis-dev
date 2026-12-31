# Contributing to Sagnis

By participating in the Sagnis project (issues, pull requests, reviews, and community spaces), you agree to follow our [Code of Conduct](CODE_OF_CONDUCT.md).

Thank you for your interest in Sagnis! Sagnis is an independent, open-source enhancement layer on top of WordPress Core, packaged as a complete WordPress-compatible release under the GNU GPL, version 2 or later (GPL-2.0-or-later).

Sagnis development happens **here on GitHub** (`sagnis/sagnis-dev`), not on WordPress Trac. Issues, pull requests, and merges are handled directly in this repository.

> **Independent project notice:** WordPress is a registered trademark of the WordPress Foundation. Sagnis is an independent project and is not endorsed by, sponsored by, or affiliated with the WordPress Foundation.

---

## Security vulnerabilities: report privately

**Never open a public issue or pull request for a suspected security vulnerability**, and never post proof-of-concept details in public comments.

Report vulnerabilities privately via **GitHub Security Advisories**:
<https://github.com/sagnis/sagnis-dev/security/advisories/new>

See [SECURITY.md](SECURITY.md) for supported versions, response-time goals, coordinated disclosure, and how Sagnis coordinates with upstream WordPress/Gutenberg security teams. Suspected vulnerabilities in build-time npm dependencies are also reported privately via Security Advisories — see [docs/dependency-security.md](docs/dependency-security.md) for how build-time dependencies are triaged.

---

## Requesting a feature or reporting a bug

Use our GitHub issue forms so maintainers get the details needed to triage:

- **[Bug report](https://github.com/sagnis/sagnis-dev/issues/new?template=bug_report.md)** — label `bug`. Please include:
  - Sagnis version / Build ID and WordPress compatibility version (Site Health, or `sagnis_version()` and `$wp_version` / `wp_get_wp_version()`).
  - How you installed or built Sagnis (release ZIP, CI artifact, local build, Playground).
  - PHP, MySQL/MariaDB, web server, single-site vs. multisite, and `SAGNIS_BRANDING_MODE` if customized.
  - Minimal steps to reproduce, expected vs. actual behavior, logs, and active plugins/theme.
  - Whether the problem also happens on **unmodified WordPress** on the same version.
- **[Feature request](https://github.com/sagnis/sagnis-dev/issues/new?template=feature_request.md)** — label `enhancement`. Please include:
  - The real-world problem or use case, and proposed behavior.
  - Why a standard plugin, mu-plugin, or existing WordPress hook/filter cannot deliver it cleanly.
  - Impact on plugin/theme/block compatibility, privacy/calls-home behavior, and upstream alignment.

### Ground rules for issues

All issue and review discussions are covered by our [Code of Conduct](CODE_OF_CONDUCT.md). Community conduct concerns are reported privately as described there, never by naming individuals in public issues.

1. **Search before opening** to avoid duplicates. Add reproduction details to an existing open issue when it matches.
2. **Keep discussions technical and respectful.** Bug reports need reproduction steps and evidence; +1 reactions on GitHub help signal demand without noisy "me too" comments.
3. **Third-party plugin/theme issues** belong with that plugin/theme's support channel unless they fail because of a Sagnis-specific change. General "how do I use WordPress?" questions belong on the [WordPress.org support forums](https://wordpress.org/support/).
4. **Test packages are not official releases.** CI ZIPs and `npm run package:test` builds are for validation; note the exact commit SHA when reporting against them.

### Upstream WordPress bugs (WordPress Trac)

Sagnis tracks upstream WordPress defects separately from Sagnis defects. If a non-security bug reproduces on **unmodified upstream WordPress** and Sagnis does not change its behavior, use the **[Upstream WordPress issue candidate](https://github.com/sagnis/sagnis-dev/issues/new?template=upstream.md)** template (label `upstream`).

- Provide a minimal standalone PHP reproduction, Trac duplicate check, and a back-compat-safe upstream patch suggestion.
- Sagnis maintainers with a WordPress.org account coordinate filing on WordPress Trac. **Do not submit to WordPress Trac on a user's behalf without their explicit approval.** See [SAGNIS.md](SAGNIS.md#reporting-issues-to-wordpress-upstream).

---

## Our engineering principles

Before proposing large changes, please review [SAGNIS.md](SAGNIS.md) and [patches/README.md](patches/README.md). The short version:

1. **Hooks first.** Implement behavior with standard WordPress hooks and filters wherever practical. Sagnis-owned code lives in `src/wp-includes/sagnis/` and `src/wp-admin/sagnis/`.
2. **Minimal, clean core patches.** Only edit upstream WordPress files directly when no hook can provide the behavior.
   - Every direct edit must be tracked as a numbered `.patch` file in `patches/core/`, generated as a **direct diff against a pristine upstream baseline** (never `git diff` of an intermediate Sagnis commit or working tree).
   - Keep `patches/README.md` and the target files in sync. Run `npm run patches:verify` and `npm run patches:check-apply` (or `bash tools/sagnis/patches.sh check-apply <clean-checkout> --exact`).
3. **Compatibility is a contract.** Preserve standard PHP APIs, hook names, REST routes, capabilities, database schema, bundled theme behavior, and `$wp_version` / `wp_get_wp_version()`. Never report a fake upstream WordPress version.
4. **Hook and function naming.** Custom Sagnis hooks (PHP filters/actions and any JS `@wordpress/hooks`) use the **`sagnis.`** prefix (e.g., `sagnis.version`). PHP function names keep the **`sagnis_`** underscore prefix. Hooks subscribed to in native WordPress keep their upstream names.
5. **Branding and privacy.** The package ships **zero bundled plugins** (no Hello Dolly or Akismet). User-installed plugins and themes keep their own upstream names, slugs, branding, and attribution. Branding modes (`sagnis`, `stock`, custom themes under `wp-content/sagnis/branding/<slug>/`) change display appearance, never core-update or privacy policy protections. Preserve GPL attribution and license notices everywhere.
6. **Early Bootstrap v1.** `src/wp-includes/sagnis/bootstrap.php` loads after `default-filters.php` and before multisite init and `pluggable.php`. At require time it must only register hooks and compute pure constants — no HTTP calls, DB option writes, output, or `pluggable.php` calls. See [docs/bootstrap.md](docs/bootstrap.md).

---

## Local development and testing

### Prerequisites

- Node version pinned in [`.nvmrc`](.nvmrc) and npm `>=11.16.0`
- PHP CLI (for Sagnis PHP test scripts)
- `tar`, `zip`, and `unzip` on `PATH`
- Docker and Composer (only if you want the full WordPress PHPUnit local-env stack; optional for `test:sagnis`)

### Build and package

```bash
npm ci
npm run build
npm run package:test
```

This writes the built site to `build/` and a test archive to `dist/`. The first build downloads and verifies the pinned Gutenberg artifact. For details, see [SAGNIS.md — Local build](SAGNIS.md#local-build).

### Tests to run before submitting a PR

```bash
# Core Sagnis brand, patch, bootstrap, update, i18n, and policy checks:
npm run test:sagnis

# Individual patch and brand checks:
npm run brand:verify
npm run patches:verify
```

For changes to core PHP logic or styling, also test a built site manually (or in WordPress Playground) — Playwright-based Playground previews are provided on pull requests. See [SAGNIS.md — CI](SAGNIS.md#ci) for current CI checks.

---

## Pull request workflow

1. **Fork and branch** from the latest `origin/main` (or the target release branch if explicitly requested for a backport). Use descriptive branch names, e.g. `fix/login-title` or `feat/custom-hook`.
2. **Open or link an issue first** for non-trivial features or behavior changes so scope and approach can be agreed before you invest time coding. Small documentation or typo fixes can go straight to a PR.
3. **Keep PRs focused.** One logical change per pull request, with clear commit messages and a description of how you tested it.
4. **Trac ticket is NOT required** for Sagnis PRs. Fill out the Sagnis pull request template instead. If your PR is specifically an upstream fix being carried temporarily by Sagnis, link both the `upstream` tracking issue and (once available) the WordPress Trac ticket, and state when it can be removed.
5. **Disclose AI assistance** using the section in the pull request template. You are responsible for reviewing, testing, and standing behind all code you submit, whether written by hand or with AI tools.
6. **Code style and review:**
   - Follow existing WordPress PHP, JavaScript, and CSS coding conventions in the surrounding files (PHPCS/ESLint configs are inherited from WordPress).
   - Keep Sagnis PHP inside `src/wp-includes/sagnis/` and `src/wp-admin/sagnis/` with matching hooks and tests under `tests/sagnis/` where applicable.
   - Maintainers review on GitHub. Please don't force-push away review history without reason; address review feedback in follow-up commits so reviewers can see incremental changes.

---

## Governance, funding, and licensing

- **Contribution-rooted governance (future direction):** once Sagnis has an established contributor community, we intend to earn project decision-making influence through a track record of constructive, net-positive contributions (code, review, testing, triage, security, docs, community care) — not status, volume of noise, or funding. See [SAGNIS.md — Governance direction](SAGNIS.md#governance-direction).
- **Funding does not buy governance.** Sponsorships via [GitHub Sponsors](https://github.com/sponsors/sagnis) are voluntary and do not grant votes, feature priority, merge guarantees, or early access to non-public security fixes. See [docs/funding.md](docs/funding.md).
- **Licensing:** by contributing code to Sagnis, you agree that your contribution is licensed under **GPL-2.0-or-later**, compatible with WordPress core. Preserve existing copyright headers, third-party license notices, and upstream contributor attribution.

---

## Contributing to WordPress upstream itself

If you want to contribute directly to WordPress Core or Gutenberg rather than Sagnis:

- **WordPress Core:** development and tickets live on [WordPress Trac](https://core.trac.wordpress.org/) and the [WordPress Core Contributor Handbook](https://make.wordpress.org/core/handbook/contribute/) (`WordPress/wordpress-develop` PRs are for code review tied to a Trac ticket).
- **Gutenberg (Block Editor):** development happens on GitHub in [WordPress/gutenberg](https://github.com/WordPress/gutenberg).

Sagnis regularly benefits from upstream work and aims to keep our patches small and forward-compatible with those upstream changes.

## Code architecture and conventions

Before adding or renaming Sagnis modules, hooks, or functions, read [`docs/architecture.md`](docs/architecture.md) — the canonical module map, directory layering, canonical domain-prefix table, and hook/i18n/escaping rules.
