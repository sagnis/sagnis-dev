# Dependency and Build-Tooling Security Policy

Sagnis is a PHP distribution built from WordPress Core and a pinned Gutenberg build artifact, built with Node/npm tooling in `package.json` and `package-lock.json` and PHP dev tooling in `composer.json`.

This policy documents how Sagnis triages dependency vulnerabilities and when automated Dependabot security PRs are enabled (decisions recorded in issue #140 and maintainer direction: **security fixes via Dependabot only on Sagnis-owned code**).

## 1. Shipped code vs. build-time tooling

- **Shipped PHP runtime:** files copied into `build/` and the release ZIP under `wp-includes/`, `wp-admin/`, and root PHP files run on user sites. PHP runtime `composer.json` `require` lists **no packages** (only `php` and core extensions). Security reports affecting shipped code go through private GitHub Security Advisories (`SECURITY.md`).
- **Bundled browser assets:** compiled JS/CSS bundles placed into `build/wp-includes` and `build/wp-admin` (from upstream WordPress / Gutenberg build inputs) ship to browsers. Vulnerabilities inside bundled runtime JavaScript libraries are treated as shipped-code risk and evaluated for affected user roles and data exposure.
- **Build-time npm toolchain:** `node_modules` installed from `package-lock.json` during `npm ci` is **not shipped** to Sagnis sites — it runs only on maintainer machines and CI build runners. Build-time vulnerabilities still matter when CI or local builds process untrusted input (e.g. untrusted PR code, package metadata, or HTTP responses during a build):
  - CI workflows use read-only default `GITHUB_TOKEN` permissions unless explicitly elevated on trusted workflows, and pin GitHub Actions to immutable commit SHAs.
  - Release signing and publication run only inside the protected `release` GitHub environment with required reviewers and branch policy; untrusted PR workflows do not receive release signing credentials.

## 2. Dependabot ownership boundary (decisions)

We distinguish **Sagnis-owned dependency manifests** from dependency sets inherited from upstream WordPress so automation does not churn upstream lockfiles while leaving Sagnis-owned packages exposed:

| Manifest / repository | Ownership today (verified 2026-12-24) | Dependabot policy |
| --- | --- | --- |
| `sagnis-dev` `package.json` / `package-lock.json` | Dependencies, devDependencies, and optionalDependencies are **identical to upstream WordPress `7.2.0`** (0 Sagnis-added, 0 Sagnis-version-changed). All ~120 open npm Dependabot alerts are in this inherited build-time lockfile. | Dependabot alerts stay **enabled** for visibility. Dependabot security-update PRs stay **disabled** — Sagnis does not diverge piecemeal from upstream's tested npm lockfile via automated PRs. Reconcile via deliberate upstream WordPress lockfile/baseline updates and the upstream tracking process (#28), or via reviewed maintainer lockfile updates after CI/build verification. |
| `sagnis-dev` `composer.json` (dev-only PHP tools) | PHP QA tools (`phpstan`, `phpcs`, `wpcs`, `phpcompatibility`, etc.), upstream/dev-oriented. | No Dependabot Composer security PRs configured by default; update deliberately via reviewed PRs with `npm run test:sagnis` / PHP checks. |
| `sagnis-dev` GitHub Actions SHAs | Sagnis-owned workflows plus reviewed upstream reusable workflows pinned to commit SHAs. | Updated deliberately with review of upstream reusable workflow diffs before changing SHA pins (see `SAGNIS.md` PR-preview pin guidance); no unreviewed automatic major/SHA bump merges. |
| `sagnis/website` `package.json` | Sagnis-owned site tooling manifest (e.g. `playwright`). | Dependabot alerts **enabled** and Dependabot security-update PRs **enabled**. Review and merge Dependabot fix PRs after `website` CI passes. |
| Future Sagnis-owned dependencies in `sagnis-dev` | Packages Sagnis itself adds to `dependencies`/`devDependencies` (not inherited unchanged from WP) | Triage promptly via security-update PRs (manual `composer`/`npm` minimal bump PR or scoped Dependabot rule tested before enabling repo-wide auto PRs) and verify against CI and upstream lock compatibility. |

## 3. Triage workflow and dismissal rules

1. **Classify before dismissing or merging:**
   - Is the package **shipped to users** or **executed during build/CI on untrusted input**, or only a dev-only library used in local code generation?
   - Is the dependency **Sagnis-owned** or **inherited unchanged from upstream WordPress**? Prefer aligning upstream lockfile changes over silent drift from upstream's `package.json` constraints.
2. **Fix PR verification:** any lockfile or composer lock change must be generated with the pinned toolchain (`.nvmrc` Node and npm `>=11.16.0` — do not regenerate `package-lock.json` with an older npm that rewrites lock format/metadata) and pass CI build verification, `package.sh` checks, and `npm run test:sagnis`. Never alter the pinned `gutenberg` `sha`/`digest` lock as a side effect of npm updates.
3. **No cosmetic mass-dismissal:** never dismiss an alert solely to make the counter zero. Any dismissed alert must carry a specific reason and justification comment:
   - `not_used` (package code path genuinely not present/used — record evidence),
   - `tolerable_risk` (build-only code not exposed to untrusted input during normal builds — state which CI boundary protects it, and review quarterly),
   - `inaccurate` (false positive in manifest/version mapping),
   - `fix_started` (link the open fix PR).
4. **Backlog status at policy adoption:** the existing ~120 npm alerts in `sagnis-dev` are all on **upstream-inherited build-time lockfile packages**, not Sagnis-owned packages. They are retained for visibility rather than mass-dismissed, and are reconciled through upstream WordPress lockfile alignment (or documented reviewed dismissal per rule 3 by a maintainer with security alert write scope).

## 4. Reporting dependency vulnerabilities privately

If you believe a vulnerability in a dependency **affects Sagnis builds, CI integrity, or shipped bundles**, report it privately via GitHub Security Advisories (see `SECURITY.md`) rather than public Dependabot-derived speculation or public issues.
