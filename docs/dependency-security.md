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
| `sagnis-dev` `package.json` / `package-lock.json` (plus unmodified bundled theme lockfiles and inherited `composer.json` lint dev tools) | Dependencies, devDependencies, and optionalDependencies in root `package.json` are **identical to upstream WordPress `7.2.0`** (0 Sagnis-added, 0 Sagnis-version-changed). | Dependabot alerts stay **enabled** so **new Sagnis-owned** packages still alert, and Dependabot security-update PRs stay **disabled**. Non-owned upstream package noise is silenced via **repository-scoped auto-dismissal rules** listing explicit upstream package names (see below). Reconcile underlying packages via upstream WordPress lockfile/baseline updates (#28). |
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
4. **Non-owned code noise suppression (implemented per maintainer decision):**
   - Dependabot auto-dismissal rules **cannot filter by manifest path** and org-wide rules apply across public repos — so rules are created at **repository level on `sagnis/sagnis-dev` only**, never on `sagnis/website`.
   - Rules match **explicit upstream package names**, never blanket `scope: development` or `ecosystem: npm` alone, so adding a **new Sagnis-owned** dependency with a new name still raises alerts normally:
     - `Dismiss non-owned upstream npm lockfile alerts` — matches the 34 upstream npm package names present in non-owned alerts (`adm-zip`, `axios`, `basic-ftp`, `brace-expansion`, `compression`, `cross-spawn`, `css-what`, `domutils`, `extract-zip`, `fast-uri`, `glob`, `http-proxy-middleware`, `immutable`, `ip-address`, `joi`, `js-yaml`, `launch-editor`, `linkify-it`, `lodash`, `markdown-it`, `minimatch`, `node-forge`, `postcss`, `postcss-selector-parser`, `proxy-addr`, `qs`, `semver`, `serialize-javascript`, `shell-quote`, `svgo`, `terser`, `webpack-dev-middleware`, `webpack-dev-server`, `websocket-driver`) — auto-dismiss **indefinitely** while those packages belong to non-owned upstream manifests.
     - `Dismiss non-owned upstream PHP lint dev-tool alerts` — matches `package:squizlabs/php_codesniffer` (upstream dev lint tool) — auto-dismiss **indefinitely**.
   - **Existing backlog cleared:** all **121** existing open alerts on `sagnis-dev` (118 root `package-lock.json`, 2 unmodified `twentytwenty` theme `package-lock.json`, 1 `composer.json` dev tool) were dismissed with `dismissed_reason: tolerable_risk` and a documented explanation comment. Verified `openCount: 0` on GitHub Dependabot. Every dismissal is reversible (`state: open`) and rules live under repo **Settings → Advanced Security → Dependabot rules**.
   - **Review trigger:** when Sagnis rebases onto a new WordPress baseline or changes lockfiles, re-check dismissed alerts for any package that becomes Sagnis-owned, and review Dependabot's **Dismissed** tab quarterly. If an upstream package becomes a Sagnis-modified direct dependency, remove it from the rule's package list.

## 4. Reporting dependency vulnerabilities privately

If you believe a vulnerability in a dependency **affects Sagnis builds, CI integrity, or shipped bundles**, report it privately via GitHub Security Advisories (see `SECURITY.md`) rather than public Dependabot-derived speculation or public issues.
