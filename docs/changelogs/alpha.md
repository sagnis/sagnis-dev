# Alpha changelog

This changelog records user-visible changes in Alpha-channel builds. Alpha
entries are build-specific because the Alpha channel may publish several
immutable builds on the same Sagnis version train.

## Unreleased

Changes intended for the next Alpha build belong here until that build is
published. Move them into a dated build section before release.

## Alpha 11 follow-up build on the 1.0.0 train (build ID assigned at release time)

### Fixed

- Fixed a pre-Multisite bootstrap fatal in Playground `runPHP` starter cleanup
  (and other early bootstrap contexts) where core `ms-network.php` defines
  `get_network()` without loading the `WP_Network` class before Multisite
  `ms-settings.php` runs. Calling `get_network()` from the registry during
  `before_delete_post` deleted starter posts with `Class "WP_Network" not found`;
  all multilingual `get_network()` calls now lazy-load `class-wp-network.php`
  safely via `sagnis_multilingual_safe_get_network()`. Supersedes `1.0.0-build.20270101145214`,
  which was never listed on website feeds.

### Changed

- Added an isolated `issue339` regression scenario simulating core `get_network()`
  with `WP_Network` initially unloaded (`issue339` now 581 assertions across 22
  child processes). Prior published changelog section for `1.0.0-build.20270101145214` is left
  unchanged.

## 1.0.0-build.20270101145214 — 2027-01-01

### Added

- Added native multilingual content publishing with site groups on one-site
  Multisite networks (`SUBDOMAIN_INSTALL=false`), with one WordPress Multisite
  site per enabled language, per-site `WPLANG`, official WordPress core language
  packs downloaded non-fatally, main-site theme inheritance, and main language
  remaining unprefixed at `/` on blog 1 (#49, #335). Upgrades create zero new
  sites and change zero existing URLs until an admin adds a language.
- Added per-language path (`/de/` default), subdomain (`de.example.com`), and
  custom-domain (including IDN/punycode) topologies on native `wp_blogs`
  domain/path with scoped cross-subdomain SSO cookies on main-domain
  subdomains (disable via `sagnis.multilingual_subdomain_cookie_sso`) and
  host-only cookies on custom domains, localhost, and IPs (#335).
- Added Network Admin → Settings → Multilingual management for site groups
  (create, rename, reorder, per-group default locale, delete when empty) and
  languages (add, topology, pack retry, `WPLANG` consistency check/resync,
  active toggles, non-admin default member role restricted to editor/author/
  contributor), all `manage_network` and nonce gated (#335, #336).
- Added per-blog `Translations` metabox with Create translation, Duplicate
  from source, Link existing post, Edit, and Unlink actions via HTML5 external
  forms (no nested `<form>` elements), non-super-admin auto-membership in
  target language blogs with role allowlist, and Posts/Pages list-table
  translation badges plus an unlinked filter (#336).
- Added shared network `translation_links` table with 1:1
  `_sagnis_translation_group`
  postmeta mirror kept in sync transactionally, strict same-group link checks,
  occupied-slot refusal (no auto-retarget on trash), and preserved singletons
  (#335).
- Added published-only reciprocal `hreflang` and per-group 3-tier `x-default`
  on linkable singular posts, accessible language switcher APIs, `sagnis/language-switcher`
  block, `[sagnis_language_switcher]` shortcode, and automatic switcher
  placement (`footer` default, `menu`, or `none`) (#337).
- Added pure per-language listings with configurable switcher fallback
  (`sagnis_multilingual_fallback_mode`: `homepage` default, `omit`, or `archive`),
  non-destructive language deactivation with 301 redirects to linked
  group-default counterpart or homepage and clean reactivation (#337).
- Added read-only REST fields `sagnis_language` and `sagnis_translations`
  (published same-group siblings with batch priming and JSON `{}` on empty)
  and sequential WXR import reconciliation of `_sagnis_translation_group`
  into translation links with UUID remap and slot-collision handling (#338).
- Added informational Network Admin compatibility notice for active
  third-party content-multilingual plugins (never auto-deactivates plugins)
  and opt-in admin reachability checks (#338).
- Added a two-group seeded WordPress Playground PR preview blueprint that
  opens a live multilingual demo with linked English/German pages (group
  `default`) and Spanish/French pages (group `shop`) showing group isolation
  and site-group management UI (#378, #379).

### Changed

- Hardened Alpha 11 multilingual security, performance, and simplicity after
  parallel review: post-type-specific edit/create capabilities on target blogs
  for Create/Duplicate, WXR mirror interception via `wp_import_post_meta` to
  prevent duplicate or non-string mirror rows, expanded special-use CIDR and
  SSRF transport checks on reachability probes, MySQL advisory locking around
  link/unlink transactions and provisioning locks, memoized translation and
  home/admin URL lookups, post-cache priming, and zero link-table SQL on
  single-language groups (#381).
- Added scheduled CI artifact and cache storage cleanup tooling
  (`ci-storage-cleanup.yml` and `tools/sagnis/cleanup-ci-storage.mjs`) (#380).
- Kept all 13 surviving core patches unchanged with Early Bootstrap v1 load
  points and `SAGNIS_VERSION` (`1.0.0`) unchanged across Alpha 11 (#339).

### Fixed

- Fixed false "Session expired" modals on post editor screens caused by the
  legacy `admin-ajax.php` REST compatibility route clearing cookie-authenticated
  users during WordPress REST nonce checks; cookie-authenticated heartbeat
  requests now keep their session while regular REST nonce protection is
  unchanged (#383).
- Fixed silent `issue194` test skipping by defining `ABSPATH` before
  requiring
  `legacy-ajax.php`, so all legacy AJAX behavioral assertions now execute (#383).
- Restored `wp_installing` state after `wpmu_create_blog()` so flash notices
  persist after language provisioning, and escaped HTML `pattern` hyphen input
  for group slugs (#339).

## 1.0.0-build.20261231084507 — 2026-12-31

### Security

- Applied Alpha 10 security-review hardening across legacy AJAX request routing
  and admin constant scoping, Multisite initialization, atomic `wp-config.php`
  persistence, and update HTTP fetch limits, rollback policy parity, and install
  preflight validation (#330). Higher-severity findings are disclosed via GitHub
  Security Advisories after the fixed Alpha build is published and verified;
  deprecation notices for legacy AJAX endpoints now use core `_deprecated_file()`.

### Changed

- Reduced front-end update-path overhead by loading admin-only modules lazily or
  by context while keeping Early Bootstrap v1 load points, 30-minute positive /
  20-minute negative update cache TTLs, and Ed25519 signature/channel policy
  unchanged; removed duplicate front-end SQL queries (#331).
- Reviewed core patches down to 13 surviving patches: retired `0009` without
  renumbering surviving patch numbers, narrowed installer and Add Site patches,
  extracted Add Site address fields markup from `0013` into a Sagnis render
  callback, fixed resolver N+1 mapping queries and path segment boundaries, and
  synced `patches/README.md` with parity testing (#332).
- Normalized internal code structure and naming on top of the #333 layout:
  documented conventions and module map in `docs/architecture.md`, shared
  `gettext` helper tails, 49 internal-only function prefix renames, and 8 file
  moves/renames placing pure admin modules in `wp-admin/sagnis/` with zero
  duplicate basenames and consolidated `admin-bootstrap.php` loading (#333).
- Simplified and deduplicated update predicates, single-URL HTTP JSON decoding,
  Site Health result construction, and About navigation rendering, and removed
  dead internal wrappers, test-only helpers, and three uncalled legacy unsigned-feed
  helpers with their unused filter tags (`sagnis.update_feed_url`,
  `sagnis.update_feed_hosts`, `sagnis.update_include_prereleases`) (#334).

### Added

- Added the Sagnis Verified Compatibility report template and deterministic
  version-scoped SVG badge generator (#343).

### Fixed

- Corrected resolver mapping lookup batching and subdirectory path-segment
  boundary matching under mixed-address routing (#332).

## 1.0.0-build.20261230104441 — 2026-12-30

### Added

- Added a repeatable native MySQL/MariaDB verification matrix for padded and
  legacy layouts with HyperDB, LudicrousDB, and Query Monitor drop-in checks
  (`tests/sagnis/issue228-native-matrix.mjs` plus the `native-db-matrix.yml`
  workflow) (#228).
- Network Admin Add Site now provides editable Domain and Path inputs with
  network-derived defaults, full domain/custom path support, pre-write
  validation, duplicate/reserved path checks, and form error messages instead
  of fixed single-label prefixes (#278).
- Added the `sagnis.plugin_activation.disable_single_on_network` filter (default
  `true`) allowing integrations to preserve native WordPress activation-scope
  semantics for a plugin's network activation cleanup, with safe cancellation
  of pending state (#263).
- Site-table leading-zero width is enforced as a minimum width with pre-write
  64-character table-identifier preflight before any site or table writes, an
  Add Site preflight warning, and a filterable Site Health identifier-headroom
  check (5% threshold by default) (#252).

### Fixed

- Insert persisted Multisite constants before the `wp-settings.php` require
  line in custom `wp-config.php` files that omit the stop-editing comment,
  rather than appending them after WordPress bootstrap (#305).
- Rebuild a default object cache that a database drop-in (such as LudicrousDB)
  started during DB connection before Multisite constants were restored,
  and wire `multisite-membership.php` into runtime bootstrap (#300, #301).
- Resolve the `is_user_member_of_blog()` capability meta key through the site
  prefix filter so membership checks match padded `*_capabilities` keys
  instead of unpadded `base_prefix` keys (#301).
- Restore persisted Multisite constants before `wp_start_object_cache()` on
  fresh Sagnis networks so `WP_Object_Cache` and object-cache drop-ins apply
  per-site cache prefixes (fixes cross-site `get_option()` leakage after
  `switch_to_blog()`) (#300).
- Scoped the Multisite `WP_HOME`/`WP_SITEURL` option filter to the main site so
  subsites use their own configured domain/path options (#278).
- Programmatic `WP_INSTALLING` installs with drop-in replacement `wp_install()`
  implementations now prepare and persist the padded Multisite table layout on
  `plugins_loaded` before tables are created, without altering existing
  databases (#231).
- Updated the plugin and drop-in compatibility matrix from native MySQL/MariaDB,
  PostgreSQL 16, SQLite, and live ePHPm runtime verification (#232, #234, #235,
  #229): documents verified-compatible paths (standard W3 Total Cache DB cache,
  SQLite Database Integration 3.2.1, ePHPm db-wordpress on ePHPm runtime, and
  FluxDB on MySQL/MariaDB) alongside confirmed blocking limitations (All-in-One
  WP Migration, WPvivid restore, WP SQLite DB site deletion, and PostgreSQL
  backend fresh install) and unsupported paid/MSSQL boundaries. Width-migration
  design plan recorded separately without changing live network layouts (#253).


## 1.0.0-build.20261229021425 — 2026-12-29

### Fixed

- Multisite `get_option('home')`/`get_option('siteurl')` now honors `WP_HOME` and
  `WP_SITEURL` on requests where they are defined, so browser Playground emits
  scoped public admin and asset URLs instead of loopback `127.0.0.1:<port>` URLs
  (fixing unstyled Playground demos). Ticket #289.

### Verified

- Website Playground demo boots Multisite with all stylesheets loading from
  scoped URLs and Network Admin Add Site available to super administrators.

## 1.0.0-build.20261229015539 — 2026-12-29

### Fixed

- Synchronizes database `home`/`siteurl` options with `WP_HOME`/`WP_SITEURL`
  during network activation (interim step; superseded by the request-time option
  filter in `1.0.0-build.20261229021425` for browser Playground HTTP requests).
  Ticket #287.

## 1.0.0-build.20261229010049 — 2026-12-29

### Fixed

- Fresh SQLite installs (including WordPress Playground) now load the network
  schema and population dependencies explicitly, preserving the administrator
  role option and capabilities under the padded site-1 table prefix. Ticket #283.
- Multisite constants restore reliably from persisted configuration and the
  database network marker across workers and restarts without test- or
  launcher-injected Multisite constants.
- Release smoke now validates native one-phase Multisite installs through
  `wp-admin/install.php` with persistence across restarts, plus Network Admin
  and Add Site checks.

## 1.0.0-build.20261228121011 — 2026-12-28

### Added

- One-site Multisite foundation for fresh installs.
- Padded site-table layouts, scoped plugin activation policy, mixed-address
  routing, canonical URLs, redirects, and cookie isolation.

### Changed

- Hardened database setup and early bootstrap behavior.
- Native MySQL/MariaDB activates the Multisite foundation during setup.
- Playground/SQLite activates the foundation after schema creation.

### Maintained

- Ed25519-signed native updates with manual ZIP and SHA-256 fallback.
- Exact-channel update subscriptions, rollback protections, and opt-in
  (off-by-default) Sagnis automatic updates.

## 1.0.0-build.20261225121135 — 2026-12-25

### Changed

- Alpha 5 default hardening disabled Post via Email, Update Services, new
  comments, pingbacks, trackbacks, Quick Draft, and random-content redirects
  by default.
- Added the Sodium backend Site Health check.

## 1.0.0-build.20261223233242 — 2026-12-23

### Added

- Signed release manifests and channel pointers.
- Verified native update, rollback, offline verification, and
  `sodium_compat` fallback support.

## 1.0.0-build.20261223202905 — 2026-12-23

### Added

- First published Alpha package with manual verified ZIP and SHA-256 updates.

### Note

- This historical build predates signed native updates for installed clients.
  Its manifest was backfilled only so newer signed clients can verify and
  roll back to the immutable artifact.
