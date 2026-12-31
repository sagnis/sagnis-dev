# Sagnis code architecture and conventions

This document is the canonical developer reference for Sagnis-owned module layout, naming, hook, internationalization (i18n), error-handling, and escaping conventions (maintained since issue #333). Links from `SAGNIS.md` and `CONTRIBUTING.md` point here.

## 1. Contract boundaries and frozen public interfaces

- **Early Bootstrap v1:** `src/wp-settings.php` loads `ms-layout.php` before `wp_start_object_cache()` and `wp-includes/sagnis/bootstrap.php` after `default-filters.php` via `patches/core/0001-load-sagnis-bootstrap.patch` (see [`bootstrap.md`](bootstrap.md)). Neither file path nor load point changes without a Bootstrap v2 contract.
- **Frozen Sagnis public contracts:** `sagnis.*` hook names and hook callback argument/return contracts, constants (`SAGNIS_*`), option/transient/meta key names, and documented `sagnis_*` function names stay stable. Renaming or removing a documented or patch/tool-boundary function requires explicit case-by-case maintainer approval and a reviewed migration note in release notes. Internal-only functions can be renamed cleanly with all in-repo callers and tests updated in the same PR — **no leftover wrapper shims**.
- **Public/boundary function keep set:** 102 runtime functions are currently in the keep set (documented in `docs/**` or root/branding/patches READMEs, called from `patches/core/*.patch` or non-Sagnis core `src/` files, or called by `tools/` CLI scripts). All 5 core-patch boundary functions are protected (`sagnis_resolve_request_site`, `sagnis_initialize_multisite_on_install`, `sagnis_new_site_form_defaults`, `sagnis_handle_network_add_site`, `sagnis_render_new_site_address_fields`).

## 2. Directory layering and module loading

- **`src/wp-includes/sagnis/`** holds cross-context modules: code that runs on front-end, login, uninstalled installer, early bootstrap, HTTP filters, cron, or CLI, and pure shared services (including mixed shared-service modules required by non-admin code like `core-upgrader.php`, such as `release-check.php`).
- **`src/wp-admin/sagnis/`** holds pure admin UI modules: admin screen `gettext` callbacks, dashboard/help/privacy/about rendering, Add Site form handler/validators/renderer.
- **Admin module loading (Option B, applied in #333 Wave 3):**
  - `src/wp-includes/sagnis/bootstrap.php` loads core cross-context modules at its fixed position and loads the admin module bundle once at the bottom via `if ( is_admin() ) { require_once ABSPATH . 'wp-admin/sagnis/admin-bootstrap.php'; }` (keeps `release-check.php` admin gate with `core-upgrader.php` cross-context load working).
  - `src/wp-admin/sagnis/admin-bootstrap.php` loads pure admin modules via `__DIR__` `require_once` (including moved admin modules `site-creation.php`, `settings.php`, `updates-ui.php`, `dashboard.php`, `admin-help.php`, `editor.php`) and the admin screens/partials (`about.php`, `privacy.php`, `info-pages.php`, `admin-calls-home.php`, `news.php`, plus `security-visibility.php` via `admin-calls-home.php`).
  - All 6 pure admin modules are loaded from `admin-bootstrap.php` (Option B); the current paths in the table below always match the actual tracked files (enforced by `tests/sagnis/issue333-structure-tests.php`).
- **Context gates (#351):** pure admin modules must never load on front-end requests; cross-context policy filters in `core-updates.php`, `plugin-activation-policy.php`, `site-table-limits.php`, and HTTP `calls-home.php` stay eager on front-end/cron. `site-health.php` must load on non-admin Site Health REST (`is_admin()` is `false` there).
- **Module `require` rules inside modules:** modules in `src/wp-includes/sagnis/` requiring sibling files use `__DIR__ . '/<file>.php'`. Modules in `src/wp-admin/sagnis/` requiring shared runtime modules in `wp-includes/sagnis/` use `ABSPATH . 'wp-includes/sagnis/<file>.php'` (not `__DIR__` for cross-directory targets).

## 3. Naming conventions

### Function prefixes
All runtime named functions start with `sagnis_` (0 exceptions; 402 functions audited). Canonical **domain-first** prefixes apply to internal domain helpers:

| Domain family | Canonical function prefix |
| --- | --- |
| Update trust / schema / crypto verify | `sagnis_update_` (with `update_verify_` / `update_validate_` sub-stems) |
| Update discovery client | `sagnis_update_client_` |
| Core-update blocking / auto-update policy | `sagnis_core_update_` |
| Signed upgrade apply / rollback execution | `sagnis_core_upgrade_` |
| Release check / release status helpers | `sagnis_release_` |
| Release channel selection | `sagnis_channel_` |
| Multisite constants / domain helpers | `sagnis_multisite_` |
| Multilingual registry, site groups, topology & cross-blog links | `sagnis_multilingual_` |
| Site table layout / width / identifiers | `sagnis_site_table_` |
| Add Site form / validation | `sagnis_site_creation_` |
| Branding themes/mode & brand tokens | `sagnis_branding_` and `sagnis_brand_tokens_` |
| Runtime i18n / language packs | `sagnis_i18n_` and `sagnis_language_pack_` |
| Web installer helpers | `sagnis_installer_` |
| Plugin activation policy | `sagnis_plugin_activation_policy_` |

**Role-callback exemption:** WordPress hook callbacks named `sagnis_filter_<hook>...` (or `sagnis_rest_*` route callbacks) keep recognizable role prefixes. Grandfathered public frozen names in the keep set are unchanged by design (some modules intentionally mix frozen public stems with normalized internal stems). All PHP class methods use normal class method names (`unpack_package`, `update`, etc.).

### Hooks, constants, and keys
- **Hook tags:** Sagnis-specific hooks use dot-namespaced **`sagnis.*`** (never `sagnis_` underscore hook tags). Core-compatible generic hooks (`wpdb_blog_prefix`, `pre_wp_insert_site`, `wp_before_install_schema`) keep their core names. Use named function/method callbacks on `add_action`/`add_filter` with explicit priority and accepted args so `remove_filter` works. **One documented exception:** `ms-layout.php` `wpdb_blog_prefix` uses `static function (...) use ( $width )` to bind the configured table-prefix width during early pre-plugin bootstrap; no other anonymous closures are allowed (enforced by test).
- **Constants / options:** `SAGNIS_*` constants, `sagnis_*` options/transients/meta keys. Renaming a function must never rename an option or hook string — use identifier/token-aware replacement.

## 4. Internationalization and `gettext` override conventions

- **Text domains:** `sagnis` for visitor-facing strings (login, public error screens, public starter content saved into posts/comments); `sagnis-admin` for admin/installer strings.
- **Non-recursive lookup inside `gettext`:** `sagnis_i18n_t()` / `sagnis_i18n_n()` are safe inside `gettext` filter callbacks because they read POMO catalogs directly and never call `__()`/`translate()` (preventing infinite recursion). Normal PHP templates use `__()`, `esc_html__()`, `esc_attr__()`, `_n()` with `sagnis` or `sagnis-admin` domains.
- **Brand/URL token strategy (`brand-tokens.php`):** reuse official language-pack translations and apply scoped `'brand'` or `array( 'url' => ... )` rules on allowlisted msgids rather than replacing whole translated sentences. Full-sentence overrides are reserved for strings whose meaning/copy genuinely differs.
- **Shared `gettext` helpers (Wave 1):**
  - `sagnis_i18n_translate_map( $translation, $text, $map, $domain = 'sagnis-admin' )` — non-recursive map translation fallback (`i18n.php`).
  - `sagnis_apply_token_rules_or_map( $translation, $text, $token_rules, $map = array(), $domain = 'sagnis-admin' )` — standard pipeline for screen-gated callbacks: token rules first (returns token result directly), then translated map fallback (`brand-tokens.php`).
  - New screen-gated callbacks following the standard order must call `sagnis_apply_token_rules_or_map()` rather than duplicating the pipeline. Callbacks with intentional non-standard ordering (map-before-tokens, or translating token results through the `sagnis` catalog as in `errors.php`/`sample-data.php`) may use `sagnis_i18n_translate_map()` or explicit logic — preserve documented semantics and cover with tests.

## 5. Error handling, escaping, and PHPDoc

- **Return types:** fallible service functions that distinguish errors from values return `WP_Error` (and callers check `is_wp_error()`); boolean predicates return strict `bool`. Avoid returning inconsistent `false|WP_Error` from new APIs without a documented contract.
- **Escaping:** escape at the latest point (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post` for intentional HTML), and sanitize on input (`sanitize_text_field`, `absint`, strict allowlists, `$wpdb->prepare()`/`%i`). Never call `__()` inside `gettext` callbacks.
- **Guards & docs:** every Sagnis PHP module starts with `if ( ! defined( 'ABSPATH' ) ) { exit; }` after its docblock. All Sagnis hooks (`apply_filters`/`do_action`) carry PHPDoc docblocks with `@param` tags (or reference a documented location per WordPress PHPStan `hookDocMissing` rules).

## 6. Module map

Column 1 is the exact current tracked path (parity-tested in `test:sagnis`). Column 2 records Wave 3 status (all 8 approved moves/renames applied in #333 Wave 3).

| Module (current path) | Wave 3 target path |
| --- | --- |
| `src/wp-admin/sagnis/about.php` | unchanged |
| `src/wp-admin/sagnis/admin-bootstrap.php` | unchanged |
| `src/wp-admin/sagnis/admin-calls-home.php` | unchanged |
| `src/wp-admin/sagnis/admin-help.php` | unchanged |
| `src/wp-admin/sagnis/dashboard.php` | unchanged |
| `src/wp-admin/sagnis/editor.php` | unchanged |
| `src/wp-admin/sagnis/info-pages.php` | unchanged |
| `src/wp-admin/sagnis/multilingual-admin.php` | added in Alpha 11 (#336) |
| `src/wp-admin/sagnis/news.php` | unchanged |
| `src/wp-admin/sagnis/privacy.php` | unchanged |
| `src/wp-admin/sagnis/security-visibility.php` | unchanged |
| `src/wp-admin/sagnis/settings.php` | unchanged |
| `src/wp-admin/sagnis/site-creation.php` | unchanged |
| `src/wp-admin/sagnis/updates-ui.php` | unchanged |
| `src/wp-includes/sagnis/avatar.php` | unchanged |
| `src/wp-includes/sagnis/bootstrap.php` | unchanged |
| `src/wp-includes/sagnis/brand-tokens.php` | unchanged |
| `src/wp-includes/sagnis/brand.php` | unchanged |
| `src/wp-includes/sagnis/branding-themes.php` | unchanged |
| `src/wp-includes/sagnis/calls-home.php` | unchanged |
| `src/wp-includes/sagnis/color-scheme.php` | unchanged |
| `src/wp-includes/sagnis/core-updates.php` | unchanged |
| `src/wp-includes/sagnis/core-upgrader.php` | unchanged |
| `src/wp-includes/sagnis/defaults.php` | unchanged |
| `src/wp-includes/sagnis/errors.php` | unchanged |
| `src/wp-includes/sagnis/i18n.php` | unchanged |
| `src/wp-includes/sagnis/identity.php` | unchanged |
| `src/wp-includes/sagnis/installer.php` | unchanged |
| `src/wp-includes/sagnis/language-packs.php` | unchanged |
| `src/wp-includes/sagnis/legacy-ajax.php` | unchanged |
| `src/wp-includes/sagnis/ms-layout.php` | unchanged |
| `src/wp-includes/sagnis/multilingual-integrations.php` | added in Alpha 11 (#338) |
| `src/wp-includes/sagnis/multilingual-links.php` | added in Alpha 11 (#335-B) |
| `src/wp-includes/sagnis/multilingual-routing.php` | added in Alpha 11 (#337) |
| `src/wp-includes/sagnis/multilingual.php` | added in Alpha 11 (#335-A) |
| `src/wp-includes/sagnis/multisite-membership.php` | unchanged |
| `src/wp-includes/sagnis/plugin-activation-policy.php` | unchanged |
| `src/wp-includes/sagnis/release-check.php` | unchanged |
| `src/wp-includes/sagnis/resolver.php` | unchanged |
| `src/wp-includes/sagnis/sample-data.php` | unchanged |
| `src/wp-includes/sagnis/site-health.php` | unchanged |
| `src/wp-includes/sagnis/site-icon.php` | unchanged |
| `src/wp-includes/sagnis/site-table-limits.php` | unchanged |
| `src/wp-includes/sagnis/update-manifest-client.php` | unchanged |
| `src/wp-includes/sagnis/update-verify.php` | unchanged |
| `src/wp-includes/sagnis/urls.php` | unchanged |
| `src/wp-includes/sagnis/versioning.php` | unchanged |

Multilingual public keep-set functions introduced in #335-A (`src/wp-includes/sagnis/multilingual.php`, shared contract with #336/#337/#338): `sagnis_multilingual_get_languages`, `sagnis_multilingual_get_site_groups`, `sagnis_multilingual_get_language_by_blog`, `sagnis_multilingual_find_language`, `sagnis_multilingual_get_group_default_locale`, `sagnis_multilingual_get_group_default_blog_id`, `sagnis_multilingual_get_blog_permalink`, `sagnis_multilingual_get_blog_home_url` (plus registry read/validation and topology/cookie helpers consumed by the later #335 slices and documented on the issue). Lookup public keep-set functions introduced in #335-B (`src/wp-includes/sagnis/multilingual-links.php`, shared contract with #336/#337/#338): `sagnis_multilingual_get_translations`, `sagnis_multilingual_batch_get_translations` (alongside the link service contract `sagnis_multilingual_link_posts`, `sagnis_multilingual_link_post_to_cluster`, `sagnis_multilingual_link_into_cluster`, `sagnis_multilingual_unlink_post`, `sagnis_multilingual_sync_post_mirror` and `sagnis_multilingual_ensure_links_table` consumed by #336/#338). Provisioning/lifecycle/public keep-set functions introduced in #335-C (`src/wp-includes/sagnis/multilingual.php`, shared contract with #336 settings UI and #337 lifecycle redirects): `sagnis_multilingual_provision_language`, `sagnis_multilingual_set_language_active`, `sagnis_multilingual_set_group_default`, `sagnis_multilingual_create_group`, `sagnis_multilingual_rename_group`, `sagnis_multilingual_reorder_groups`, `sagnis_multilingual_reorder_languages`, `sagnis_multilingual_delete_group`, `sagnis_multilingual_move_language_to_group`, `sagnis_multilingual_update_language_domain`, `sagnis_multilingual_get_default_member_role`, `sagnis_multilingual_save_default_member_role`, `sagnis_multilingual_acquire_provisioning_lock`, `sagnis_multilingual_release_provisioning_lock`, `sagnis_multilingual_verify_wplang_consistency`, `sagnis_multilingual_resync_language_wplang`, `sagnis_multilingual_check_language_reachability` (all `manage_network`-gated write APIs use plain-English `WP_Error` strings; reachability is admin-only non-blocking diagnostics with `redirection => 0` and strict public-IP prechecks, never mutating `active`). Subdomain SSO cookie domain sharing on `SUBDOMAIN_INSTALL=false` scopes `COOKIE_DOMAIN` to `.<network-domain>` on the main host and its subdomains only (custom domains, IP literals and localhost stay host-only); this is standard WordPress subdomain-Multisite cookie scope and can be disabled with the `sagnis.multilingual_subdomain_cookie_sso` filter when untrusted sibling subdomains exist. Front-end language URL/switcher public keep-set functions introduced in #337 (`src/wp-includes/sagnis/multilingual-routing.php`, documented in `docs/multilingual.md`): `sagnis_multilingual_switcher_items` and `sagnis_multilingual_render_switcher`.

Additional Wave 2 keep-set functions from #338 integrations: `sagnis_multilingual_reconcile_wxr_groups`, `sagnis_multilingual_rest_get_language_field`, `sagnis_multilingual_rest_get_translations_field`.
