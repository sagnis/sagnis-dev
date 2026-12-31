# Sagnis Early Bootstrap v1 contract

Sagnis's early bootstrap is the first half of the delivery framework for Sagnis ideas (the other half being minimal, cleanly re-applyable core patches). **Bootstrap v1** names and tests the load-order and load-time guarantees of the existing bootstrap arrangement so future modules and patches can rely on it instead of depending on accidents of ordering.

## 1. Exact load point in `src/wp-settings.php`

Sagnis runtime modules are loaded by patch `patches/core/0001-load-sagnis-bootstrap.patch`, which adds one `require` in `src/wp-settings.php`:

```php
// Attach the default filters.
require ABSPATH . WPINC . '/default-filters.php';

// Sagnis: load distribution identity and beta policies (patches/core/0001-load-sagnis-bootstrap.patch).
require ABSPATH . WPINC . '/sagnis/bootstrap.php';

// Initialize multisite if enabled.
if ( is_multisite() ) {
```

Exact order relative to WordPress startup (`src/wp-settings.php` line numbers approximate on WP `7.2.0`):

| Order | Stage | Approx. line | Implication for Sagnis modules |
| --- | --- | --- | --- |
| 1 | Object cache started (`wp_start_object_cache()`) | ~151 | Cache/drop-in functions exist, though DB tables are not assumed yet. |
| 2 | Core `default-filters.php` loaded | ~154 | WordPress default filters exist; Sagnis hooks attach **after** them and can set explicit priorities to run before or after core defaults. |
| **3** | **Sagnis `wp-includes/sagnis/bootstrap.php` (`0001`)** | **~157** | **Sagnis runtime modules load and register hooks.** |
| 4 | `is_multisite()` branch (`ms-settings.php` etc.) | ~160+ | Sagnis bootstrap already ran before multisite DB/bootstrap initialization. Modules must not assume network tables/site options are populated at require time. |

**Pre-object-cache constant restoration (added for #300, does not change the v1 module load point):** patch `0001` also requires `src/wp-includes/sagnis/ms-layout.php` immediately after `wp_set_wpdb_vars()` and before `wp_start_object_cache()`. That small module restores the persisted `MULTISITE` constants and site-table prefix filter from the network marker (using raw `$wpdb` reads and `add_filter()` only) so `WP_Object_Cache` and external `object-cache.php` drop-ins initialize with `is_multisite()` accurate. Main `bootstrap.php` module load order remains `default-filters < Sagnis < multisite init` as in the table above.
| 5 | Multisite `ms-functions.php`, `ms-default-filters.php`, `ms-deprecated.php` | ~507–512 | Multisite default filters attach **after** Sagnis hooks (see §3 on coexistence). |
| 6 | Must-use plugins, then active network/single-site plugins | ~590–640 | Plugins can still filter Sagnis filters using standard WordPress hook priorities. |
| 7 | `pluggable.php` and `pluggable-deprecated.php` | ~643–644 | **Pluggable functions (`wp_mail`, `get_userdata`, `wp_set_auth_cookie`, etc.) do not exist yet at Sagnis require time** and must never be called during module load. |

What `src/wp-includes/sagnis/bootstrap.php` does at require time:
- `require_once` of runtime modules under `src/wp-includes/sagnis/`, each ending in hook registrations.
- `if ( is_admin() && file_exists( ABSPATH . 'wp-admin/sagnis/admin-bootstrap.php' ) )` — loads the admin-only Sagnis bootstrap (which requires `about.php`, `privacy.php`, `info-pages.php`, `calls-home.php`), registering admin hooks.

## 2. Load-time rules (v1 guarantees and obligations)

1. **Registration-only at require time (no side effects):**
   - Modules may call `require_once`, `defined()`/`define()`, `add_filter()`, `add_action()`, and pure PHP computations (such as `md5( PHP_VERSION )`) at file scope.
   - Modules must **not** perform HTTP requests, write options/transients to the database, echo output, or call `pluggable.php` functions at require time.
   - Automated test `tests/sagnis/bootstrap-v1-tests.php` spies on HTTP and option/transient writes during `bootstrap.php` require and asserts **zero** calls.
2. **Hook behavior executes later, when WordPress is ready:**
   - Callbacks may use WordPress APIs appropriate to their hook (`init`, `admin_init`, `admin_notices`, `gettext`, `pre_http_request`, `wp_mail`, etc.).
   - Filter callbacks attached to `gettext` must **never** call `__()`, `_e()`, `esc_html__()`, etc. (infinite recursion guard enforced in `brand-tests.php`).
   - Strings formatted by upstream `printf`/`sprintf` via `gettext` (e.g. on `update-core.php`) must preserve exact `%s` placeholder counts.
3. **Hook naming:**
   - All Sagnis-defined hook tags (filters and actions, in PHP modules or patches — and future JS hooks) use the **`sagnis.`** prefix (e.g. `sagnis.version`, `sagnis.replace_about_body`).
   - PHP function and callback names use `sagnis_` underscores and are never renamed as a side effect of hook tags.
   - Native WordPress hook names subscribed to by Sagnis remain unchanged for ecosystem compatibility.
4. **Update-policy invariants:**
   - `update_core` site transient remains `updates => array()` with `sagnis_manual_only => true` (WordPress.org core offers can never overwrite Sagnis).
   - Core auto-update filters (`auto_update_core`, `allow_*_auto_core_updates`) remain `false`.
   - Plugin and theme update checks/downloads and manual updates remain enabled.

### Context-gated module loading (added in #331, contract unchanged)
`bootstrap.php` itself still loads at the exact `0001` Early Bootstrap v1 point and still eagerly
registers distribution policy hooks (update policy in `core-updates.php`, plugin activation policy,
table identifier preflight in `site-table-limits.php`, URLs, errors, installer/Multisite hooks).
Pure admin-screen modules (`settings.php`, `updates-ui.php`, `dashboard.php`, `admin-help.php`,
`site-creation.php`, `release-check.php`) load only when `is_admin()` is true; `core-upgrader.php`
loads in `core-updates.php` only on admin, cron, WP-CLI, or `WP_INSTALLING` contexts; unused
`language-packs.php` is not eagerly loaded (callers `require` it directly). Site Health sodium checks
load `core-upgrader.php` on demand if needed. None of these gates moves the `ms-layout.php` or
`bootstrap.php` `require` lines in `wp-settings.php` or weakens non-admin policy filters.

## 3. Multisite coexistence (Bootstrap v1 and future multisite foundation)

Current Alpha 8 sites use a one-site Multisite foundation, with native MySQL/MariaDB activation during setup and Playground/SQLite activation after schema creation. Bootstrap v1 loads **before** `is_multisite()` initialization and `ms-default-filters.php`, so it must coexist cleanly when multisite is enabled:

- `tests/sagnis/bootstrap-v1-tests.php` runs with WordPress's **real `plugin.php` / `WP_Hook` engine**, loads Sagnis `bootstrap.php`, and then includes the real `src/wp-includes/ms-default-filters.php` afterwards.
- It verifies that:
  - `admin_init` callbacks from both multisite defaults and Sagnis (Sagnis admin color scheme registration on priority 2, privacy policy section on priority 2, welcome panel hook replacement on priority 5, core version-check unscheduling) all execute together without fatal errors.
  - Sagnis core update protections and `wp_mail_from_name` continue to resolve as intended.
- Notes on multisite hooks (`ms-default-filters.php` facts on WP `7.2.0`):
  - Multisite hooks most overlapping with Sagnis modules are `admin_init` (priority 10 default for `wp_schedule_update_network_counts`; Sagnis uses priorities 2, 5, 10 — compatible) and mail hooks (`wpmu_welcome_notification`, `wpmu_welcome_user_notification` on activation — Sagnis mail identity hooks `wp_mail` / `wp_mail_from_name` / `site_option_site_name` run downstream without conflicting).
  - `ms-default-filters.php` attaches `http_request_host_is_external` at priority 20 (`ms_allowed_http_request_hosts`); Sagnis HTTP blocks use `pre_http_request` and `http_request_args`, not `http_request_host_is_external`, so no collision.

## 4. Versioning this contract

- **v1** covers the `0001` single-require placement in `src/wp-settings.php` and the load-time/coexistence guarantees above.
- Changing the load point, introducing lifecycle phases, or replacing module `require_once` order is a **Bootstrap v2** decision and must update `docs/bootstrap.md`, the contract test, and the PR description explicitly — never as a drive-by change.

## 5. Patch re-application contract (companion framework rule)

All files in `patches/core/` must be **direct diffs from pristine upstream WordPress** (at our pinned baseline commit `790d8bafc313b3d151e7bb8f0e87749a56c2038e` for `7.2.0`) to the current patched files under `src/` (and root `wp-config-sample.php`).

- Never generate a patch by diffing against an **intermediate Sagnis draft** in git history — round-trip `patches.sh verify` would still pass because it reverse-applies to that draft instead of upstream. (`0002` had this exact defect and was fixed in #50.)
- CI runs `bash tools/sagnis/patches.sh check-apply <pristine-checkout> --exact` on every PR, which forward-applies all patches in numeric order to an unpatched checkout and asserts byte-identical output to our tree.
- Before rebasing onto a newer WordPress tag, run `bash tools/sagnis/patches.sh rebase-probe <newer-tag-checkout>` to get a non-gating per-patch report of which patches apply cleanly cumulatively and which need refresh.
