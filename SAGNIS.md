# Sagnis development and packaging

Sagnis is an enhancement layer on top of WordPress Core, packaged as a complete WordPress-compatible release. It improves WordPress in ways not reachable through hooks and filters alone — while maintaining compatibility with the broader WordPress ecosystem. This repository owns the source snapshot, dependency integration, build automation, and packaging logic used to produce its installable ZIP files.

**Current status:** early Alpha prerelease on the `1.0.0` version train. Current published Alpha build `1.0.0-build.20261231084507` (tag `v1.0.0-build.20261231084507`, Alpha 10) ships on the `alpha` channel with Ed25519-signed native updates (#6), the one-site Multisite foundation on native and Playground/SQLite installs with Multisite setup/prefix/Add Site hardening and the Alpha 10 security/performance/patch/cleanup review gate, and a live signed Alpha pointer at `https://sagnis.org/updates/channels/alpha.json`. The first Alpha build `1.0.0-build.20261223202905` was manual-only for installed clients (its signed manifest is now backfilled so newer signed clients can verify and roll back to its immutable ZIP). Packages produced by CI or `npm run package:test` are test builds, not official releases. Alpha builds are not production-ready. Canonical version-train rules are in [`docs/versioning-and-release-strategy.md`](docs/versioning-and-release-strategy.md) §3.5–3.6, and update security/runbooks in [`docs/core-updates.md`](docs/core-updates.md).
> **Developer architecture and conventions:** [`docs/architecture.md`](docs/architecture.md) is the canonical module map and naming/hook/i18n/error/escaping convention reference (#333).

## Fixed baseline

| Component | Version or identity |
| --- | --- |
| WordPress source | `WordPress/wordpress-develop` tag `7.2.0` |
| WordPress source commit | `790d8bafc313b3d151e7bb8f0e87749a56c2038e` |
| Production WordPress compatibility version | `7.2` |
| Gutenberg source commit | `616b106293ce00eda335743991c001e58e8f3db3` |
| Gutenberg artifact SHA-256 | `sha256:2e154b7bbd746924678ca38aba4428b1caab61c9d6df7a444d4cc71abb73887c` |
| Node | Version in `.nvmrc` |
| npm | `>=11.16.0` |

There is no automatic upstream synchronization running today (automated upstream detection/branch fan-out is roadmap **#28**). WordPress and Gutenberg updates are integrated deliberately through reviewed PRs: upstream patches on an unreleased active train stay in the same base `X.Y.Z` version train (new Build IDs on Alpha/Beta); post-Stable upstream patches open a new patch train on `main` (see version-train lifecycle below).

## Build-time dependency boundary

All Sagnis integration and packaging code is stored here. A clean build requires network access only for declared build-time inputs:

- npm packages locked by `package-lock.json`.
- The core-specific Gutenberg build artifact configured in `package.json`.
- GitHub-hosted Actions when the optional CI workflow is used.

The Gutenberg downloader resolves the configured OCI manifest and rejects it unless its blob digest exactly matches `gutenberg.digest`. The downloaded bytes are hashed again before extraction. The extracted source commit and artifact digest are recorded in the ignored `gutenberg/` directory and checked on later builds.

Gutenberg is integrated into the WordPress build. It is not a separate plugin requirement, and an installed Sagnis site does not need GitHub, GHCR, npm, or another source repository.

## Local build

Prerequisites:

- The Node version from `.nvmrc` and npm `>=11.16.0`.
- `tar`, `zip`, and `unzip` on `PATH`.

From the repository root:

```bash
npm ci
npm run build
```

The first build downloads and verifies the pinned Gutenberg artifact. Later builds reuse `gutenberg/` when both its source commit and digest match the lock. Delete that directory to force a fresh download.

The production WordPress installation is written to `build/`.

## Package a test ZIP

After building:

```bash
npm run package:test
```

This creates:

```text
dist/sagnis-test.zip
dist/sagnis-test.zip.sha256
```

To use a different non-release label:

```bash
npm run package:zip -- test-001
```

The packaging script verifies required WordPress files, rejects development `-src` versions, tests the ZIP, and verifies its checksum. Every archive entry is contained under a top-level `wordpress/` directory. `build/`, `dist/`, `gutenberg/`, and `node_modules/` are not committed.

To install a test package, extract the ZIP and serve the resulting `wordpress/` directory as a WordPress installation, then open it in a browser to run the installer. These packages are for validation until the rebrand gate is complete.

### Test a pull request ZIP in WordPress Playground

With `gh` (authenticated), `unzip`, and `npx` installed:

```bash
bash tools/sagnis/playground-pr.sh 10
```

This finds the latest successful CI package artifact for the PR's current commit, downloads it into a temporary directory, auto-installs it with the site title `Sagnis Test Site` (instead of Playground's `My WordPress Website` default), and serves it with `@wp-playground/cli` at `http://127.0.0.1:9400/wp-admin` (auto-logged in). Add `--port 9410` to change the port, `--site-title "My Demo Site"` to customize the test site title in auto-installed mode, `--installer` to skip installation and test the Sagnis installer at `/wp-admin/install.php` (where you enter your own site title), or `--wait` to wait for CI if the current head commit has not finished building yet. Temporary files are removed when the server exits.

## CI

`.github/workflows/package.yml` runs on pull requests to `main`, pushes to `main`, and manual dispatch. It:

1. Uses the repository's Node/npm versions.
2. Caches Gutenberg by its locked digest.
3. Installs locked npm dependencies and builds WordPress.
4. Creates and validates a test ZIP and SHA-256 checksum.
5. Uploads them as a seven-day GitHub Actions artifact.

The workflow has read-only repository permissions and never creates a GitHub Release. Inherited WordPress workflows that call upstream reusable workflows are not part of the Sagnis automation.

### Pull request Playground previews

Sagnis uses WordPress's official Playground PR Preview reusable workflows (`WordPress/action-wp-playground-pr-preview`, pinned to a full commit SHA) to give pull requests a one-click browser preview of Sagnis itself:

- `.github/workflows/pr-preview-build.yml` (`Preview - Build`) runs on `pull_request` to `main` with read-only permissions and no secrets. It builds and validates `dist/sagnis-preview.zip` using the normal Sagnis build/package scripts and hands the bundle to the upstream build workflow.
- `.github/workflows/pr-preview-publish.yml` (`Preview - Publish`) runs via `workflow_run` from `main`, never checks out PR code, and calls upstream `preview-publish.yml` to upload the ZIP as an asset on a single rolling **`ci-artifacts` prerelease** (`release-tag: ci-artifacts`). A `guard` job only publishes when the source run succeeded, its event was `pull_request`, and the PR is still open at the exact run SHA, preventing out-of-order runs from overwriting newer previews. Publishers and cleaners share the serialized `pr-preview-publish` concurrency group. The Playground blueprint runs three steps. First, `unzip` extracts Sagnis's ZIP over `/` on top of stock WordPress `7.2` SQLite baseline (`preferredVersions` `php: "8.3"`, `wp: "7.2"`; Sagnis entries are `wordpress/...` without `wp-config.php`, so Playground's SQLite configuration is kept, and `unzip` uses `UrlResource` with CORS-proxy support because GitHub release download URLs lack direct browser-fetch CORS headers). Second, a `runPHP` step loads `/wordpress/wp-load.php`, activates a one-site Multisite network via `sagnis_initialize_multisite_on_install` with `$allow_sqlite = true` (preserving the installed admin user and existing terms), and sets the initial `Sagnis PR Preview` site title and description. Third, a separate `runPHP` step runs in a fresh PHP request after Playground re-boots so `MULTISITE` constants and Sagnis modules load cleanly from Early Bootstrap (its `HTTP_HOST` and `REQUEST_URI` are derived from `DOMAIN_CURRENT_SITE` and `PATH_CURRENT_SITE` so Playground scoped path prefixes such as `/scope:.../` on `playground.wordpress.net` resolve blog 1 instead of redirecting and exiting): it suppresses outbound mail (`pre_wp_mail` → `__return_true`), provisions the German `de_DE` language site at `/de/` on the subdirectory network (`SUBDOMAIN_INSTALL=false`) on group `default` with `path` topology via `sagnis_multilingual_provision_language`, safely removes the starter sample post/page, and seeds two published page pairs — Home ↔ Startseite (set as each blog's static front page via `show_on_front`/`page_on_front`) and About ↔ Über uns (`/about/` and `/de/ueber-uns/`) — linking both pairs through `sagnis_multilingual_link_into_cluster` in translation metadata so visitors get reciprocal `hreflang`, `x-default` and language-switcher links to each page's linked counterpart. The seeding step also creates a **second site group** (`shop`, label `Shop Brand (Group 2)`) via `sagnis_multilingual_create_group`, provisions **Spanish `es_ES` at `/es/`** and **French `fr_FR` at `/fr/`** inside it (with Spanish linked to French and `es_ES` as group `shop` default locale via `sagnis_multilingual_set_group_default`), and seeds four home blogs in total (`default`: `en_US` at `/` + `de_DE` at `/de/` plus linked About pair; `shop`: `es_ES` at `/es/` + `fr_FR` at `/fr/`). Cross-links on each demo home connect the two groups for easy comparison so reviewers can see group isolation live: switcher and `hreflang` on group `default` list only English/German while group `shop` lists only Español/Français. Demo pages also carry `[sagnis_language_switcher]` at the top of their content alongside the default footer switcher, and a direct link to the Network Admin **Settings → Multilingual** screen (`network/settings.php?page=sagnis-multilingual`) where reviewers can add, rename, reorder groups, set per-group default locale, and manage group languages. Auto-login (`login: true`) and `"landingPage": "/"` open the English front-end demo home page with the admin bar visible. Sagnis interface string catalogs are bundled for `lt_LT`, `es_ES` and `ar` only, so German admin UI strings fall back to English, while German demo page copy is authored in German and the core `de_DE` language pack download is attempted non-fatally (localizing `WPLANG` dates/months when downloaded). Because GitHub triggers `workflow_run` from the default branch, `pr-preview-publish.yml` executes from `main`'s workflow definition — changes to this blueprint take effect on PR bot preview links only after being merged into `main`. A small `annotate` step appends the tested short SHA and SQLite caveats to the single managed bot comment.
- `.github/workflows/pr-preview-cleanup.yml` runs every 4 hours and on manual dispatch (`workflow_dispatch`), deleting preview assets on `ci-artifacts` whose pattern matches `pr-<N>-<sha>-<name>.zip` and whose PR is closed (plus assets older than 14 days during scheduled runs). It never touches official releases or other assets. It uses schedule/dispatch triggers only because fork `pull_request` events receive read-only tokens and GitHub blocks `pull_request_target` by default on public repositories (December 2026 policy). It never touches official releases or any other asset.

**Why `ci-artifacts` is a prerelease:** browser-hosted Playground downloads ZIPs over unauthenticated HTTP, which GitHub Actions artifacts do not allow. A GitHub prerelease provides public asset URLs without GitHub Pages or per-PR releases/tags. `ci-artifacts` is marked prerelease and is never consulted by Sagnis's signed release checker, which reads only signed `channel_pointer`/`release_manifest` JSON envelopes from `sagnis.org/updates/` and the fixed `update-metadata` GitHub mirror release (never GitHub Releases tag listings). The CI-only fixture selector `sagnis_release_find_latest_manual()` lives in `tests/release/manual-discovery-fixtures.php` and validates schema-1 release metadata payloads for post-publish checks.

**Permissions trade-off:** the trusted publisher needs `contents: write` (to upload/delete release assets on `ci-artifacts`) and `pull-requests: write` / `issues: write` (for the bot comment). GitHub's `contents: write` scope is repository-wide, so isolation from official releases relies on trusted workflow code from `main`, never executing PR code, and restricting release workflows (#6 / #28) to separate tag-protected environments. Upstream's reusable workflows are pinned by full commit SHA; when updating the pin, review upstream `preview-build.yml` and `preview-publish.yml` changes first.

**Playground limitations:** Playground runs **SQLite** in-browser with ephemeral content and does not replace MySQL/MariaDB installation or upgrade testing. Note that GitHub only triggers `workflow_run` workflows from the default branch, so the publish step only runs after the publish workflow exists on `main`. To trigger a fresh preview for a PR after changes, push a commit or close and reopen the PR (re-running a `pull_request` workflow run also preserves the `pull_request` event).

## Runtime branding and core patches

Sagnis runtime identity is separated from WordPress API compatibility so upstream patches remain reviewable:

- `src/wp-includes/sagnis/` — Sagnis base product version (`1.0.0` on the current `1.0.0` train), build metadata, channel preference and origin default, product and support URLs, logo/icon assets, login, installer (`gettext` + `style_loader_tag`), metadata hooks, Ed25519 update verification (`update-verify.php`), signed channel discovery (`update-manifest-client.php`, `release-check.php`), and verified native apply/rollback/opt-in auto-updates (`core-upgrader.php`), alongside the WordPress.org core update boundary policy (`core-updates.php`).
- `src/wp-admin/sagnis/` — admin-only hooks for the Sagnis welcome panel, admin styles, and Sagnis palette CSS variables.
- `patches/core/` — numbered `.patch` files for unavoidable direct edits to upstream core files. See [`patches/README.md`](patches/README.md) for the current patch inventory and rationale. Early Bootstrap v1 load-order and load-time rules are documented in [`docs/bootstrap.md`](docs/bootstrap.md).

Rollout-branch versioning (canonical): [`docs/versioning-and-release-strategy.md`](docs/versioning-and-release-strategy.md) defines exact channel subscriptions on protected `alpha`/`beta`/`stable` branches, base SemVer product versions, UTC Build IDs on pre-stable artifacts, and independent upstream fan-out (#28). `release.yml` and manual channel feeds follow this model (#104); protected-branch and environment final verification is tracked in #105.

Version mapping: **Sagnis `1.0.0`** is the current base product version (`SAGNIS_VERSION` / `sagnis_version()`), separate from the **WordPress `7.2`** compatibility version (`$wp_version` / `wp_get_wp_version()`, never modified; source baseline `7.2.0` commit `790d8bafc313b3d151e7bb8f0e87749a56c2038e` for this train). Under `docs/versioning-and-release-strategy.md` (§3.5 **version-train lifecycle**), one base SemVer opens as a train on `main`, propagates via promotion PRs through **multiple Alpha builds** (`<base>-build.<UTC>`, tag `v<base>-build.<UTC>`, `prerelease: true`) and **multiple Beta builds** of the same base version, and publishes **exactly one Stable release** `v<base>` (`prerelease: false`). `alpha`, `beta`, and `stable` are exact rollout subscriptions rather than suffixes in `SAGNIS_VERSION`. `main` CI packages are test builds only; official releases run from protected rollout branches through `release.yml` (#104), and post-Stable synchronization of tag/channel changes back to `main` (§3.6) precedes opening the next train. Milestone names (`alpha 1.0.0 1`, `alpha 1.0.0 2`, `alpha 1.0.0 3`, etc. — planning gates renamed from retired labels `MVP`/`alpha.2`) are **planning labels**, never product versions. The first published Alpha `1.0.0-build.20261223202905` (ticket #67, gate `alpha 1.0.0 1`) was manual-only on installed clients (signed manifest now backfilled); signed native updates with 4-asset releases and live signed `/updates/channels/` + `/updates/builds/` metadata first shipped on this train in `1.0.0-build.20261223233242` (ticket #100, closed by `release.yml` `verify` after publish; gate `alpha 1.0.0 2` closed). The current published Alpha is `1.0.0-build.20261231084507` (Alpha 10: security, performance, core-patch, structure, and simplification review gate, ticket #363, closed by `release.yml` `verify`; Alpha 9 `1.0.0-build.20261230104441` was ticket #325 and prior Playground fix build `1.0.0-build.20261229021425` was ticket #289, and Alpha 8 shipped the Multisite foundation in `1.0.0-build.20261228121011` under ticket #256). Future Alpha builds remain on unchanged base `version=1.0.0` while the train is open, with a fresh Build ID and a new canonical release ticket. Alpha installations **boot as one-site Multisite networks** on fresh installs (native MySQL/MariaDB during setup, Playground/SQLite after schema creation); `en_US` is preselected and standard core language packs/installer language choice are restored (#74). Sagnis-authored interface catalogs are initially bundled for `lt_LT`, `es_ES`, and `ar`; missing entries and unsupported locales use normal English gettext fallback. For brand-only and link-only core strings, Sagnis applies **scoped brand/URL token replacement on allowlisted msgids over localized `$translation`** (`brand-tokens.php`; see `docs/l10n-string-strategy.md`).

### Sagnis text domains and source catalogs (`sagnis` vs `sagnis-admin`)

Sagnis uses **two separate text domains** for its own strings (#75), kept separate from WordPress core (`default`) and plugin/theme domains:

- **`sagnis` (outside / visitor-facing):** strings rendered on public login, public error (`wp_die`) pages, and outside starter/sample content strings. `.mo` filename pattern: `sagnis-<locale>.mo`.
- **`sagnis-admin` (admin panel / installer):** strings rendered inside `wp-admin` screens (dashboard, About admin page, Updates card, Settings, Profile help, help tabs) and installer/setup screens. `.mo` filename pattern: `sagnis-admin-<locale>.mo`.

Details:
- **Module & runtime loader:** `src/wp-includes/sagnis/i18n.php` (loaded via `brand.php`; hooks registered in `bootstrap.php`). `load_textdomain_mofile` + `init` hooks resolve `.mo` files from bundled `wp-includes/sagnis/languages/` (`wp-includes/sagnis/languages/README.txt`), with standard `WP_LANG_DIR` override (`wp-content/languages/<domain>-<locale>.mo`) taking precedence when present. Standard non-`gettext` code calls `__($text, 'sagnis')` or `esc_html__( $text, 'sagnis-admin' )` etc.
- **Non-recursive lookup inside `gettext` callbacks:** `sagnis_i18n_t( $string, $domain )` queries POMO `MO` directly (`MO::translate()`, which never invokes WordPress `gettext` filters), so Sagnis `gettext` override maps can translate Sagnis's own override strings **without** calling `__()` or recursing. Strings in `$token_rules` from #79 continue to use brand/URL token replacement on upstream `$translation` rather than Sagnis catalogs.
- **Fallback behavior:** when a locale has no `.mo` file for a Sagnis domain (or a string is absent from that catalog), `sagnis_i18n_t` and WordPress `gettext` return the source English string — normal WordPress gettext fallback, identical to stock plugins/themes without a translation for that locale. Initial Sagnis-authored interface catalogs (`sagnis` and `sagnis-admin`) shipped for `lt_LT`, `es_ES`, and `ar` in Alpha 4 (`#76`–`#78`); fuller string coverage continues iteratively. **Native multilingual content publishing** (`#49`) is separate from interface catalogs and ships starting in **Alpha 11 builds on the `1.0.0` train** (it is not included in Alpha 10 `1.0.0-build.20261231084507` or earlier builds): content language sites use per-site `WPLANG` and official core packs, while Sagnis interface strings still render from the Sagnis catalogs above (English fallback for locales without a Sagnis catalog, such as German `de_DE`). See [`docs/localization.md`](docs/localization.md), [`docs/multilingual.md`](docs/multilingual.md), and [`docs/multilingual-compatibility.md`](docs/multilingual-compatibility.md).
- **Central domain registry & extensibility:** `sagnis_i18n_core_registry()` (unfiltered) is the single source of truth mapping each domain to `{ scope, override_strings }`. Adding a new Sagnis text domain = one entry in that registry (with `scope` description and optional `override_strings`) plus running `php tools/i18n/make-pot.php` — runtime loading, `<domain>-<locale>.mo` resolution, and `.pot` `--check` CI automatically cover every registered domain. Domain slugs must match **`/^sagnis(?:-[a-z0-9]+)*$/`** (enforced by `sagnis_i18n_is_valid_domain_slug()` on both core and filter-added domains). Runtime code can register additional domains via the `sagnis.i18n_domains` filter, but `make-pot.php` intentionally reads the **unfiltered** core registry so `.pot` output is deterministic in CI. CI tests assert **no duplicate msgids across Sagnis `.pot` files** and no orphaned `<domain>.pot` files.
- **Source `.pot` templates:** `languages/sagnis.pot` and `languages/sagnis-admin.pot` (one per registered core domain — not shipped in `src/` build as runtime code). Regenerate or verify deterministically without `npm` or network calls:
  - Regenerate: `php tools/i18n/make-pot.php`
  - CI freshness check: `php tools/i18n/make-pot.php --check`
  - Generator extracts literal `'sagnis'` / `'sagnis-admin'` calls from Sagnis PHP modules via `token_get_all` plus `sagnis_catalog_override_strings( $domain )` in `i18n.php`. Keep both domains' literal calls and catalog lists clean so the corresponding `.pot` stays fresh.
- **Hooks:** `sagnis.i18n_domains` (`$domains`) registers runtime-only Sagnis domains (namespace-validated); `sagnis.i18n_lang_dir` (`$dir`) overrides the bundled `.mo` directory for tests/relocations; `sagnis.brand_token_rule` (`$rule, $text`) filters scoped brand/URL token rules (#79). **Multisite under the hood for every fresh site** (#48) has shipped since Alpha 8 on fresh native and Playground/SQLite installs. **Native multilingual content publishing** on that foundation (#49) ships starting in **Alpha 11 builds on the `1.0.0` train** (not in Alpha 10 or earlier). **Following the latest stable WordPress core promptly via automated upstream fan-out** (#28) and **template post autosync from a source template into linked language clones** (#368) remain roadmap.

### Native multilingual content publishing (`#49`, Alpha 11+ builds on the `1.0.0` train)

Available starting in **Alpha 11 builds** on the `1.0.0` train — **not** in Alpha 10 (`1.0.0-build.20261231084507`) or earlier builds. Runs as an early Alpha prerelease capability on the standard one-site Multisite foundation (`SUBDOMAIN_INSTALL` stays `false`, 0 new core patches — the 13 surviving patches are unchanged, and Early Bootstrap v1 load points are unchanged).

- **Per-language sites and topology:** each language is a real WordPress Multisite blog with its own posts, options, theme, and `WPLANG` (core language pack downloaded for `WPLANG` for dates/months/plurals/core strings, with non-fatal English fallback if pack download fails). Three topology modes on the main host: subdirectory (`/de/`, default, works immediately without DNS), subdomain (`de.example.com`), and custom domain (`example.fr`). Custom domains, `COOKIE_DOMAIN` scoping (`.<network-domain>` for main-domain subdomains unless disabled by `sagnis.multilingual_subdomain_cookie_sso`; host-only on custom domains), and pure per-blog listings never rewrite core `home_url`/`site_url` or `permalink`.
- **Site groups isolate language sets:** registry groups (`default` and additional groups via Network Admin **Multilingual & Site Groups** at `network/settings.php?page=sagnis-multilingual`) bind translation links, the switcher, `hreflang`, and `x-default` within each group. Two groups can both have `en_US` and `de_DE` on separate blogs with zero cross-group language/URL leaks; `x-default` resolves per group (default-locale published counterpart → group default homepage). Cross-group link calls return `WP_Error` `sagnis_multilingual_cross_group_forbidden`.
- **Manual editorial linking and non-admin safety:** in the native per-blog post editor metabox (`Translations`, `#sagnis-multilingual-translations`) authors with `edit_post` can **Create translation**, **Duplicate from source**, **Link existing post**, and **Unlink** using HTML5 external forms posting to `admin-post.php` (no nested `<form>` tags in block or classic editors). Non-super-admin users auto-join a target language blog they do not belong to only with a role from the allowlist `editor|author|contributor` (default `editor`, configurable on the same settings screen; an `'administrator'` filter value is coerced back to `'editor'` — never grants Administrator or super-admin). Duplicate drafts copy title/content/excerpt once and preserve source author where permitted, then stay independent.
- **Front-end SEO, switcher, fallback, and lifecycle:** reciprocal published-only `<link rel="alternate" hreflang="...">` on linkable singular posts, 3-tier per-group `x-default`, exactly one self-referencing core canonical per language URL, per-blog `<html lang>` and `get_locale()` from `WPLANG`, and an accessible `<nav class="sagnis-language-switcher">` with absolute URLs. Untranslated switcher items obey `sagnis_multilingual_fallback_mode` (`'homepage'` default — never used as a fake `hreflang` target, `'omit'`, or `'archive'`). Switcher placement `sagnis_multilingual_switcher_auto` supports `'footer'` (default), `'menu'`, or `'none'` plus the `sagnis/language-switcher` block and `[sagnis_language_switcher]` shortcode. Deactivating a language sets registry `active => false`, hides it from switcher/`hreflang`, and **301-redirects** its front-end URLs to the group default counterpart or homepage while keeping its blog row (`deleted=0`), posts, and links intact (`wpmu_delete_blog` is never called); reactivation restores the same URLs with 200.
- **REST and WXR:** read-only REST fields `sagnis_language` and `sagnis_translations` (core-schema validated, `{}` on empty, bounded queries on collections, no draft URLs to anonymous users) and WXR export/import reconciliation via `_sagnis_translation_group` postmeta mirrors against the single global unpadded `$wpdb->base_prefix . 'translation_links'` table (singleton-first sequential uploads, cross-group UUID remap, slot-collision skip — Sagnis bundles **zero** plugins/importers). Public keep-set entry points include `sagnis_multilingual_provision_language`, `sagnis_multilingual_set_language_active`, `sagnis_multilingual_get_languages`, `sagnis_multilingual_get_language_by_blog`, `sagnis_multilingual_get_blog_permalink`, `sagnis_multilingual_get_blog_home_url`, `sagnis_multilingual_get_translations`, `sagnis_multilingual_batch_get_translations`, `sagnis_multilingual_link_into_cluster`, `sagnis_multilingual_unlink_post`, `sagnis_multilingual_switcher_items`, `sagnis_multilingual_render_switcher`, `sagnis_multilingual_reconcile_wxr_groups`, `sagnis_multilingual_rest_get_language_field`, and `sagnis_multilingual_rest_get_translations_field`.
- **Known Alpha 11 limits (not shipped in Alpha 11):** no machine translation; no automatic template/sync propagation from a source post into linked drafts after creation (template autosync is roadmap `#368`); Duplicate does not clone featured images, media library items, custom fields, or SEO meta; DNS records, TLS certificates, and web-server vhosts/rewrites for subdomains and custom domains are the administrator's responsibility; do **not** run plugin-based content-multilingual plugins (Polylang/WPML/Weglot/TranslatePress/GTranslate) on the same content or two `hreflang` emitters at once (see [`docs/multilingual-compatibility.md`](docs/multilingual-compatibility.md)); Sagnis interface string catalogs are separate (`lt_LT`, `es_ES`, `ar` bundled — other locales such as German/French fall back to English for Sagnis strings). Rolling back files to Alpha 10 hides the linking UI while language blogs keep serving as ordinary Multisite blogs.

Runbooks: [`docs/multilingual.md`](docs/multilingual.md) (model, topology, `hreflang`, switcher, fallback, 301 lifecycle) and [`docs/multilingual-compatibility.md`](docs/multilingual-compatibility.md) (REST, WXR, third-party plugin/theme boundaries). Interface vs content locales: [`docs/localization.md`](docs/localization.md).

Core update policy (`core-updates.php`, `release-check.php`, `update-manifest-client.php`, `core-upgrader.php`):

- **WordPress.org core boundary stays blocked:** `api.wordpress.org/core/version-check` HTTP is preempted, `update_core` site transient offers are always empty (`sagnis_manual_only = true` is the legacy compatibility flag name marking non-wp.org core offers), WordPress.org `auto_update_core` filters stay `false` and core auto-update options default to `'disabled'`, `wp_version_check` cron is unscheduled, and WordPress.org `/release/` core ZIP downloads are blocked. Plugin and theme update checks and manual updates from WordPress.org remain enabled, and plugin/theme auto-updates default to off on new installs (opt-in per item).
- **Sagnis updates are verified signed native updates + manual ZIP fallback (#92–#95, #128):** effective channel resolves from `SAGNIS_UPDATE_CHANNEL` constant → explicit saved `sagnis_update_channel` option → installed build's origin `channel_origin` default (derived on the fly, never implicitly saved) → unset. Discovery fetches only `https://sagnis.org/updates/channels/<pointer-key>.json` and its signed `manifest_url` (`/updates/builds/<artifact_version>.json`), with full fallback to `update-metadata` GitHub mirror JSON and strict URL/sequence/expiry/yank checks. Unsigned `/updates/manual/<channel>.json` feeds are retained only for first-Alpha manual clients and never produce signed-client offers. Cache TTL is 30 minutes positive / 20 minutes unavailable (`sagnis.update_cache_ttl` bounded 60–86400), and cached envelopes are signature-reverified on every read. Set `sagnis.disable_release_check` filter to `true` to disable release discovery HTTP in `sagnis_get_release_status()`.
- **Native apply, rollback, and opt-in auto-updates:** Updates card renders a signed update card with native 1-click `Update to Sagnis` (nonce + `update_core` capability, target version/build re-resolved from fresh signed pointer+manifest, never from request URLs/hashes) and a manual verified ZIP + SHA-256 link. Staging downloads to a `0700` dir verify exact byte size and `hash_equals` SHA-256 **before unpack**, validate unpacked `build-info.php` and `$wp_db_version` before file copy, and preserve `wp-config.php` and `wp-content/` custom content/branding. Explicit rollback is POST-only with nonce and checks signed manifest, current channel yank policy, and `wp_db_version` DB-schema rollback guard. Sagnis auto-updates (`sagnis_auto_core_updates` or `SAGNIS_AUTO_CORE_UPDATES`) are **opt-in and off by default** (`twicedaily` cron only when enabled; Stable patch-only on the same minor line).
- **Sodium optionality (#136):** native PHP `sodium` extension is recommended for speed (~0.03 ms verify), with WordPress bundled `sodium_compat` fallback supported (~71 ms verify on Playground PHP.wasm) — native extension is not mandatory and signed updates work in Playground.

Full threat model, telemetry/privacy table, yank runbook (`tools/release/update-channel-policy.php`), offline verification CLI (`tools/release/verify-manifest.php`), key custody/recovery, and 14-day pointer refresh cadence: [`docs/core-updates.md`](docs/core-updates.md). Remaining WordPress.org calls: [`docs/calls-home.md`](docs/calls-home.md).

## Branding modes and custom theme directories (`SAGNIS_BRANDING_MODE`)

Sagnis supports three kinds of branding controlled by one constant in `wp-config.php` (loaded before `wp-settings.php` and Sagnis bootstrap):

```php
// Built-in Sagnis branding (default when undefined):
// define( 'SAGNIS_BRANDING_MODE', 'sagnis' );

// Stock WordPress visual appearance with accurate Sagnis versions & policy:
// define( 'SAGNIS_BRANDING_MODE', 'stock' );

// End-user custom branding theme directory slug:
// define( 'SAGNIS_BRANDING_MODE', 'acme-corp' );
```

A commented example block is also included in `wp-config-sample.php`. **There is no legacy `SAGNIS_HIDE_BRANDING` boolean or `sagnis.branding_hidden` filter.**

### Built-in modes

- **`sagnis` (default):** current Sagnis branding (unchanged). Built-in folder `wp-content/sagnis/branding/sagnis/` holds `theme.json` and its brand logo/mark/favicon asset copies.
- **`stock`:** looks visually like a normal WordPress site using stock WordPress chrome and **local assets only**:
  - **Login:** Sagnis `login.css` is not enqueued, so core `wp-admin/css/login.css` renders WordPress's own local logo and standard login styling. `login_title`/`login_headerurl`/`login_headertext` pass through core's stock strings and links. `body.login` gets `login-sagnis-stock` only for context/testing.
  - **Admin chrome:** Sagnis `admin.css` and `.sagnis-admin` body class are skipped; Sagnis admin color scheme and stored `'sagnis'` color choices map to Modern (`get_user_option_admin_color` / `sagnis.default_admin_color_scheme` filters — never writes user options to the DB); admin bar `wp-logo` node and submenu stay untouched stock WordPress nodes; the core `wp_welcome_panel` welcome panel is left in place; browser/admin `<title>` suffixes stay core's.
  - **Titles, footers, email, generator:** `admin_footer_text` uses stock "Thank you for creating with WordPress."; `update_footer` reports `Release X (WordPress Y compatibility)`; At-a-Glance reports release + compatibility versions while preserving `%1$s`/`%2$s` placeholders; `wp_mail_from_name` uses the theme label (`WordPress` in stock mode — core stock sender); generator tags are omitted (`''`, WXR `export` untouched, `sagnis.the_generator` filter still fires with `''` — never falling back to fake upstream version claims).
  - **About / info pages:** `about.php` renders a clean stock About layout (core `about.css` classes without Sagnis promo classes, standard 5-tab nav, no `<img>` and **zero external `s.w.org` image requests**), showing release + compatibility versions, functional differences (verified signed native updates with manual ZIP fallback and opt-in off auto-updates, minimized outbound calls, ecosystem compatibility), and GPL/license links. `privacy.php` and `contribute.php` use core's original local-asset bodies (`sagnis_should_replace_about_privacy_body`/`contribute` return `false` outside `sagnis` mode). Credits/Freedoms first tab label stays stock on stock mode (`What's New`) and `About` on custom modes.
  - **Accurate versions & functional differences still shown:** Updates screen renders the neutral **Core Updates** card (installed/base and WordPress compatibility versions, native `Update core now` button for verified signed channel offers after signature/SHA-256 checks, signed manifest SHA-256 display, and neutral manual verified ZIP fallback text — no `sagnis.org` links, GitHub promo links, or Sagnis logos). Factual Sagnis + WordPress versions remain in Site Health diagnostics and footer version line.

### End-user custom branding themes (`wp-content/sagnis/branding/<slug>/`)

Multiple end-user themes can coexist as sibling directories under `wp-content/sagnis/branding/`. Activate one with `define( 'SAGNIS_BRANDING_MODE', 'your-slug' );` where `<slug>` matches `/^[a-z0-9][a-z0-9-]{0,62}$/` (lowercase letters, digits, hyphens — no dots, slashes, or traversal sequences). Because custom folders live in `wp-content/`, they survive manual Sagnis core ZIP updates that preserve `wp-content/`. Create **your own slug folders** rather than editing built-in `sagnis/` or `stock/` folders (full guide also in `wp-content/sagnis/branding/README.md`).

Each custom theme folder contains:

- **`theme.json`** (required, declarative JSON — **never executes PHP from `wp-content`**) with optional fields:
  - `name` (theme label), `brand_name` (default: site `blogname`), `tagline`, `footer_text` (default: `brand_name`).
  - `logo` (relative path inside the folder such as `"logo.svg"`, or full `http(s)://` URL) and/or `logo_attachment_id` (WP Media Library attachment ID — takes precedence). `logo_width`/`logo_height` ints (16–512, defaults 180×64).
  - `favicon` (optional relative filename inside folder or `http(s)://` URL; when omitted, no fallback favicon is forced — an admin-uploaded site icon always wins).
  - `link_url` (optional `http(s)://` URL for login/admin-bar brand link; default `home_url('/')`).
  - `accent_color` (optional `#RRGGBB` hex accent used on badges/buttons), `stylesheet` (optional local `.css` file inside the folder, enqueued on admin and login screens).
- **Custom theme output & guarantees:** custom themes render their own `brand_name`, logo (custom `<img>` on login via `login_head` CSS or brand text heading when no logo), colors/accent and optional `stylesheet` on login, admin bar (`wp-logo` title, brand link, Sagnis promo child nodes removed), titles/footers, custom About page, custom welcome panel, mail sender name, and favicon. **Custom themes never display Sagnis logos or `sagnis.org`/Sagnis GitHub links.** If a custom theme omits `brand_name` it falls back to site blogname; if it omits `logo` it uses a clean text brand heading (no Sagnis fallback image).

### Security, fallback, and helpers

- **Module & helpers:** `src/wp-includes/sagnis/branding-themes.php` (loaded from `bootstrap.php` right after `brand.php`). Functions: `sagnis_branding_mode()`, `sagnis_branding_theme( $slug = '' )`, `sagnis_branding_is_sagnis()`, `sagnis_branding_is_stock()`, `sagnis_branding_theme_dir()`, `sagnis_branding_slug_is_valid()`.
- **Hooks (all `sagnis.` prefixed per #33):**
  - `sagnis.branding_mode` (`$mode`) — selects mode slug. Validated **after** filtering (`sagnis_branding_slug_is_valid()`) so filters cannot inject `..` or slashes.
  - `sagnis.branding_theme_data` (`$theme, $mode`) — filter normalized theme config array (always escaped at output). Call `sagnis_reset_branding_theme_cache()` after runtime root/filter changes in tests.
  - `sagnis.branding_root_dir` (`$root`) — overrides filesystem root directory (defaults to `WP_CONTENT_DIR . '/sagnis/branding'`).
- **Fallback behavior:** missing directory, unreadable or malformed `theme.json`, or invalid mode slug **falls back safely to `'sagnis'`** (and an in-code last-resort Sagnis fallback array prevents fatals even if JSON files are unreadable). Per-request cache avoids repeated disk reads across filters.
- **Relative asset path containment:** relative `logo`/`favicon`/`stylesheet` values must match safe filename characters, contain no leading `/` or backslashes or `..` segments, exist via `is_file()`, and pass `realpath()` containment inside the theme folder. Custom `stylesheet` is additionally restricted to local `.css` files (no external CSS URLs). Image URLs and link URLs are escaped with `esc_url` and text with `esc_html`/`esc_attr`.

### What never changes in any branding mode

- **Core update and privacy protections stay active:** `sagnis_pre_site_transient_update_core` still returns empty `updates` and `sagnis_manual_only = true`; `sagnis_block_core_version_http_requests()` and `sagnis_block_upstream_core_packages()` still block WordPress.org core checks and upstream core ZIPs; `auto_update_core` and dev/minor/major auto-update filters stay `false`; `calls-home.php` minimization is untouched. Stock mode only changes **display appearance**, never policy.
- **Version and compatibility contracts stay unchanged internally:** `SAGNIS_VERSION`, `sagnis_version()`, `$wp_version` (`7.2`), and `wp_get_wp_version()` keep real values.
- **Diagnostics and licensing:** Site Health `debug_information` still includes `sagnis_version`, and GPL copyright/upstream contributor attribution on Credits, Freedoms, and `license.txt` is preserved.
- **Display-level limitations:** branding themes do not rename `wp-admin`/`wp-login.php` paths, `wp-content` directory names, REST namespaces (`wp/v2`), file names, database options/prefixes, or PHP classes/functions. Bundled themes and WordPress.org plugins/themes keep their own branding.

### Bundled plugins

The Sagnis package bundles **zero plugins**: `build/wp-content/plugins/` and the release ZIP contain only `index.php`. Hello Dolly (`src/wp-content/plugins/hello.php`, excluded in PR #10) and **Akismet** are both excluded from `Gruntfile.js` `buildFiles` and cleaned from `build/wp-content/plugins/` on every `build:files` run, and `package.sh` plus `.github/workflows/package.yml` fail the build/release if `hello.php`, `akismet`, or any plugin entry other than `wp-content/plugins/index.php` appears in `build/` or the ZIP. Administrators who want Akismet, Hello Dolly, or any other plugin can install it normally from **Plugins → Add New** (WordPress.org); user-installed plugins and their update checks keep their unmodified upstream names, branding, and behavior (verified by `issue11-tests.php`). Core's internal special-case handling for `hello.php` and the upstream connectors registry entry for Akismet remain untouched in code for compatibility. Bundled themes remain unmodified for the first Alpha scope.

### Mail From identity and associative `$headers` normalization (`#35`)

Sagnis normalizes `wp_mail()` headers entirely through native hooks (zero core patches):

- **`wp_mail` priority 5 — `sagnis_normalize_wp_mail_headers()`** (`src/wp-includes/sagnis/sample-data.php`): converts associative `$headers` arrays (`['From' => '...', 'Cc' => [...], 'X-Custom' => '...']`) into `'Header: value'` strings so neither core nor `pre_wp_mail` handlers misparse them. It runs before `pre_wp_mail` (`pluggable.php:239`), before core's header loop (`pluggable.php:318`), and before the priority-10 `From` filter below.
  - Non-array `$atts`, missing/`null` headers, newline-delimited string headers, and existing `string[]` arrays pass through unchanged (mixed numeric + associative arrays keep their numeric-keyed string entries in original order).
  - Only non-empty keys matching `/^[A-Za-z0-9-]+$/D` (RFC token characters: letters, digits, hyphens — no spaces, colons, underscores, or CR/LF) are converted to `"{$key}: {$value}"`. Array values expand to one line per valid item (core merges multiple `Cc`/`Bcc`/`Reply-To` lines via `explode( ',', ... )`).
  - Security validation skips empty/whitespace-only values, booleans, `null`, nested arrays, objects, non-scalar items, and any key or value containing `\r` or `\n` — silently, with no PHP warnings. Values such as `'https://example.com'` become `'X-Url: https://example.com'`, so the full URL stays after `'X-Url: '` and is never misparsed as an `https` header name.
- **`wp_mail` priority 10 — `sagnis_filter_wp_mail_args()`:** rewrites a bare or quoted `From: WordPress <addr>` display name to `From: Sagnis <addr>`, which is why priority-5 array normalization runs first: `['From' => 'WordPress <a@b.test>']` becomes `'From: WordPress <a@b.test>'` at priority 5, then `'From: Sagnis <a@b.test>'` at priority 10 (a single `From` header with the original address). Core's `wp_mail_from_name` filter (`sagnis_filter_mail_from_name` in `identity.php`, see Branding modes above) applies the active branding mode's sender display name (`Sagnis` in default mode).

**Documented limitation (repeated custom headers):** full repeated non-special header preservation is **not** possible via this hook alone. PHP associative arrays cannot hold two identical string keys in the first place (`['X-Custom' => '1', 'X-Custom' => '2']` already collapses to one entry before `wp_mail()` is called), and even for newline strings or expanded array values core's `wp_mail()` loop stores custom headers with `$headers[ $name ] = $content` (`pluggable.php:384`), overwriting earlier values with the same header name. (`Cc`, `Bcc`, and `Reply-To` are unaffected because core merges them with `array_merge( ..., explode( ',', $content ) )`.) Full repeated-header support requires upstream WordPress [Trac #30128](https://core.trac.wordpress.org/ticket/30128) / [`WordPress/wordpress-develop#9971`](https://github.com/WordPress/wordpress-develop/pull/9971), monitored in Sagnis [#34](https://github.com/sagnis/sagnis-dev/issues/34) (Sagnis does not carry a core patch for this and #34 remains open).

### Hooks-first rules

1. Implement new behavior with WordPress hooks and filters wherever practical.
2. Keep PHP and shared assets under `src/wp-includes/sagnis/` and admin-only code under `src/wp-admin/sagnis/`. The standard Grunt build copies both directories into `build/` and the installable ZIP.
3. Only edit an upstream file directly when no hook can provide the behavior. Regenerate or add a patch in `patches/core/` with `git diff -- <files> > patches/core/NNNN-description.patch` and document it in `patches/README.md`.

### Patch and brand tests

`npm run test:sagnis` runs brand asset verification, core patch verification (proves patches reverse cleanly to baseline and apply forward to reproduce `src/`), and `tests/sagnis/brand-tests.php`. PHP CLI is required. `npm run patches:apply` applies all core patches idempotently to an unpatched source tree.

## Governance direction

Once Sagnis has gained traction and a contributor community, we plan to move toward **contribution-rooted governance**: making or influencing project decisions will require a **track record of being net-positive to the project**. That means constructive work that leaves the project better off — code, review, testing, triage, security work, documentation, and community care — rather than status, volume of noise, or purchased influence. This is a future intent, not active voting rules in current alpha builds: no voting council, rigid scoring formula, or governance seats exist today.

Funding does not change this direction: sponsorships and donations do not grant governance votes, seats, or priority commitments. See [`docs/funding.md`](docs/funding.md) for Sagnis's public sponsorship and funding policy.

## Custom hook naming convention

All **Sagnis-defined hooks** (both filters and actions, including custom hooks emitted from core patches in `patches/core/`) use the **`sagnis.`** prefix (e.g. `sagnis.version`, `sagnis.replace_about_body`). **This convention also applies to JavaScript hooks** if/when Sagnis introduces custom hooks via `@wordpress/hooks` (`applyFilters` / `doAction` — e.g. `applyFilters( 'sagnis.exampleFilter', ... )`, never custom `sagnis_` tags). PHP function names keep the `sagnis_` underscore prefix and are unchanged. Native WordPress hooks (PHP or JS) subscribed to by Sagnis always keep their upstream names.

## Developer generator hook: `sagnis.the_generator`

Core's `the_generator` filter passes `$type = ''` when invoked through feed hooks (tracked upstream in #23). Sagnis leaves core's hook untouched for compatibility and exposes a consistent developer-facing filter at the end of core's generator pipeline (`the_generator` priority `9999`):

```php
add_filter( 'sagnis.the_generator', function ( $generator, $type, $core_type ) {
    // $type is always resolved: 'html', 'xhtml', 'rss2', 'atom', 'rdf', or 'comment' (never '' on feeds).
    // $core_type is core's raw argument ('' on feed hooks) for reference.
    return $generator;
}, 10, 3 );
```

It receives the generator markup (after Sagnis default branding), returns the string to print, and works for both HTML meta and feed generator elements with no core patches. When a non-Sagnis branding theme is active (`stock` or a custom theme under `wp-content/sagnis/branding/`), Sagnis generator markup is omitted and the hook still fires with `''` as the first argument so developers can explicitly inject their own tag if desired.

## Reporting issues to WordPress upstream

Issues found during Sagnis development that belong to upstream WordPress (not caused by Sagnis changes and best fixed in WordPress itself) are collected under the **`upstream`** label:

https://github.com/sagnis/sagnis-dev/issues?q=is%3Aissue+label%3Aupstream

Use the **Upstream WordPress issue candidate** issue template (`title` prefix `[Upstream]`). Each entry should include a minimal reproduction independent of Sagnis code, evidence checked on WordPress Trac, a small back-compat-aware upstream patch suggestion, and how Sagnis currently works around it locally. Once a maintainer with a WordPress.org account files it on Trac, add the Trac link to the issue and check off **Filed on WordPress Trac**. Do not submit to Trac automatically or on a user’s behalf without explicit approval.

## Admin color scheme: Sagnis (default for new users)

The admin theme work (#9) is implemented as a **new WordPress admin color scheme** registered with `wp_admin_css_color( 'sagnis', 'Sagnis', ... )` on `admin_init` priority `2` (after core's schemes register at priority `1`). It does **not** replace or modify Modern/Default or any other core scheme.

- **Palette and tokens:** Forest `#2F5D3A` (primary buttons, active menu items, links, focus rings), Earth `#3D2D22` (sidebar and admin bar background), Bark `#5A3E2B` (secondary accents/notification bubbles), Moss `#6F8F57` and Cream `#F5F1E8` accents. Contrast for text/menu/button pairs is checked against WCAG AA (4.5:1) in `tests/sagnis/admin-color-tests.php`.
- **Default rule:** new users created via `wp_insert_user()` (`user_register` hook, including fresh installer admins) get `admin_color = sagnis` when the creation payload didn't specify a scheme. Users with no stored value fall back to `sagnis` via `get_user_option_admin_color`. Explicit choices are never overwritten — a user selecting `Default` (Modern) or any other scheme in **Profile → Administration Color Scheme** keeps that choice.
- **Opt out of default:** site owners can `add_filter( 'sagnis.default_admin_color_scheme', fn() => 'modern' );` to default new users to Modern instead.
- **Files:**
  - Registration/default hooks: `src/wp-includes/sagnis/color-scheme.php` (in `wp-includes` so it runs during web, CLI, and Playground installation user creation too).
  - Sass source: `tools/sagnis/color-scheme/colors.scss` (compiles core's `_admin.scss` variables plus `body.admin-color-sagnis` `--wp-admin-theme-color*` custom properties).
  - Compiled CSS (committed and copied into `build/` and ZIP): `src/wp-admin/sagnis/assets/color-scheme/colors.css`, `colors.min.css`, `colors-rtl.css`, `colors-rtl.min.css`.
- **Regenerating CSS:** after changing `tools/sagnis/color-scheme/colors.scss`, run `npm run color-scheme:build` (uses existing devDependencies `sass` and `rtlcss`; deterministic LTR/RTL output). Runtime and CI builds never need Sass to use the scheme.

## Updating Gutenberg

The `gutenberg.sha`, `gutenberg.digest`, and `gutenberg.ghcrRepo` values in `package.json` form the dependency lock. For Sagnis packages, `sha` must be a full immutable commit, not `trunk` or another moving ref.

Update the source commit and expected blob digest together only after reviewing compatibility with the WordPress baseline. The build fails closed if the registry manifest or downloaded bytes do not match the lock. Do not bypass this check to make a build succeed.

## Release gate and release automation

Official non-dry-run releases run only from protected `alpha`, `beta`, or `stable` branches after their target gate milestone has zero open issues and explicit maintainer go-ahead (milestone names are planning labels, never product versions). The broader bootstrap and release plan is tracked in [issue #1](https://github.com/sagnis/sagnis-dev/issues/1).

Official releases are built, smoke-tested, drafted, signed after a maintainer approval gate on the `release` environment, published as immutable 4-asset releases, and post-publish verified by `.github/workflows/release.yml` (never by pushing tags directly, and published releases are never modified). See the complete **[Release runbook (`docs/releasing.md`)](docs/releasing.md)** for the canonical `release` ticket convention (`release_issue`, never closing gate issue #2 or verification issue #97), shared train notes convention (`docs/releases/<base>.md` updated during prerelease on `main` and frozen at Stable, while published GitHub Release notes snapshots are never edited), `dry_run` validation, draft recovery, and post-release website link updates. The current Alpha release is `1.0.0-build.20261231084507` (Alpha 10: security, performance, core-patch, structure, and simplification review on top of the Multisite foundation on native and Playground/SQLite installs plus setup/prefix, object-cache/membership, and Add Site domain/path hardening). Future releases use a new open `release` ticket and an explicitly selected gate. `check_milestone` defaults to `none`. Shared train notes live in [`docs/releases/1.0.0.md`](docs/releases/1.0.0.md); signed update security, yank, verification, and rollback runbooks live in [`docs/core-updates.md`](docs/core-updates.md).
