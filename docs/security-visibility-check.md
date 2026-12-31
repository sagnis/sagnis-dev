# Site Health security visibility checks (hidden admins and filtered plugin lists)

Sagnis adds two on-demand **direct Site Health tests** (issue #29) on **Tools → Site Health** (`wp-admin/site-health.php`):

| Test key (`site_status_tests` → `direct`) | Callback | Test field (`result.test`) |
| --- | --- | --- |
| `sagnis_hidden_admin_accounts` | `sagnis_site_health_hidden_admin_accounts_test()` | `sagnis_hidden_admin_accounts` |
| `sagnis_hidden_plugins` | `sagnis_site_health_hidden_plugins_test()` | `sagnis_hidden_plugins` |

Implementation lives in `src/wp-admin/sagnis/security-visibility.php`, required via `require_once` from `src/wp-admin/sagnis/admin-calls-home.php`. No core patches and no custom REST or admin-ajax endpoints are needed: `site-health.php` is an `is_admin()` context, and WordPress runs `direct` tests synchronously during page load, passing complete results into `SiteHealth.site_status.direct` and rendering them in the **Recommended improvements** or **Passed** accordions. Both tests return the full Site Health result structure (`label`, `status`, `badge` with `label` and `color`, `description`, `actions`, `test`) and perform **no remote HTTP requests**.

## What each check compares

### 1. Administrator account visibility (`sagnis_hidden_admin_accounts`)

- **Unfiltered ground truth:** a direct SQL query via `$wpdb->get_col()` on `{$wpdb->users}` joined to `{$wpdb->usermeta}` matching the current blog capability meta key (`$wpdb->prefix . 'capabilities'`) and the serialized role token `s:13:"administrator";` (`LIKE '%s:13:"administrator";%'`). Matching the serialized token avoids false positives from custom capabilities such as `custom_administrator`. The query selects **only `u.ID`** — never `user_login` or `user_email` — and never runs through `WP_User_Query`.
- **Filtered comparisons:**
  1. `get_users( array( 'role' => 'administrator', 'fields' => array( 'ID', 'user_login' ), 'number' => -1 ) )`, which runs through `WP_User_Query` and its hooks (`pre_get_users`, `pre_user_query`, `users_pre_query`).
  2. `get_users()` with the arguments returned by `apply_filters( 'users_list_table_query_args', $base_args )`, mirroring `WP_Users_List_Table::prepare_items()`. The exact argument set is also compared so a filter returning a non-array is flagged.
- **Compared signals:** both **counts** and **exact missing user ID sets** (`array_diff` of raw DB IDs vs each returned ID set), plus duplicate/injected-ID count mismatches.
- **Note on `found_users_query`:** that filter rewrites the `SELECT FOUND_ROWS()` total used for pagination, not the rows returned by `get_users()` (which sets `count_total = false`). `users_pre_query` / `pre_user_query` / `users_list_table_query_args` filters that actually omit administrator rows are caught by the ID/count comparisons.
- **Multisite behavior:**
  - The user-list comparison covers administrator-role members of the **current blog** (a super admin who is only a network super admin and has no administrator role on subsite 2 is not treated as a "missing subsite administrator").
  - Additionally compares the network `site_admins` value from raw `{$wpdb->sitemeta}` against `get_site_option( 'site_admins', array() )` to detect `pre_site_option_site_admins` / `site_option_site_admins` filter tampering. Only entry **counts** are reported for this mismatch — never super admin usernames.

### 2. Plugin list and active plugin visibility (`sagnis_hidden_plugins`)

- **Unfiltered filesystem ground truth:** `get_plugins()`, `get_mu_plugins()`, and `get_dropins()` from `wp-admin/includes/plugin.php`. These functions read directory contents and do **not** apply `all_plugins` or `plugins_list` (they use core's `plugins` object-cache group for memoization).
- **Filtered list comparison mirrors `WP_Plugins_List_Table::prepare_items()`:**
  - `$all_plugins = apply_filters( 'all_plugins', get_plugins() )`.
  - Builds the `all`, `active` (members of raw DB `active_plugins`), `inactive`, `mustuse`, and `dropins` groups (respecting `apply_filters( 'show_advanced_plugins', true, 'mustuse' | 'dropins' )`), then runs `apply_filters( 'plugins_list', $groups )`.
  - Reports omissions separately for `all_plugins` vs `plugins_list` (`all` group), highlights **active plugins missing from the visible plugin list** (running code that does not appear on the Plugins screen), and also checks active plugins removed from the `active` group on single sites, must-use plugins removed from `mustuse`, and drop-ins removed from `dropins`.
  - A filter returning a non-array for `all_plugins` or `plugins_list` is flagged without triggering PHP warnings.
- **Active plugin option integrity (raw DB vs filterable API):**
  - Raw `option_value` for `active_plugins` is read directly via `$wpdb->get_var( ... $wpdb->options WHERE option_name = 'active_plugins' ... )` and unserialized without instantiating classes, then compared as a normalized sorted set of plugin files against `get_option( 'active_plugins', array() )`. This catches both `option_active_plugins` and `pre_option_active_plugins` filters.
  - Distinguishes **plugins removed by filters** (in DB, not returned) from **plugins added at runtime by filters** (returned by `get_option()` but not in the DB — a common persistence-less plugin injection technique).
  - On multisite, also compares raw `sitemeta` `active_sitewide_plugins` (a `plugin-file => timestamp` map, compared by plugin-file keys) against `get_site_option( 'active_sitewide_plugins', array() )`, covering `pre_site_option_active_sitewide_plugins` and `site_option_active_sitewide_plugins` filters.

## False-positive policy (`recommended`, never `critical`)

Both checks return **`good`** (green `Security` badge) when everything matches and **`recommended`** (orange `Security` badge) on any non-allowlisted discrepancy. They **never return `critical`** and never claim malware has been found.

Legitimate software uses these hooks every day:

- **Security and membership plugins** may hide administrator accounts from other administrators or non-super-admin roles via `pre_user_query`, `pre_get_users`, or `users_list_table_query_args`.
- **Hosting and management platforms** commonly hide their own mu-plugins or management plugins from `all_plugins` or `plugins_list` so customers do not deactivate platform tooling.
- **List-preference filters** may hide inactive plugins or reorder/filter `plugins_list` views.

To keep false positives actionable and explain them clearly:

1. Filters that only touch non-compared views (such as `plugins_list['search']`) or metadata are ignored and stay `good`.
2. Setting `show_advanced_plugins` to `false` via the documented WordPress filter intentionally disables the must-use/drop-in sections on the Plugins screen and is **not** flagged as hidden mu-plugins/drop-ins.
3. When plugin lists omit plugins but none of them are in the raw DB `active_plugins` list (and `active_plugins` itself matches), the warning explicitly notes that the discrepancy is **consistent with a benign UI filter hiding inactive plugins** rather than concealed running code. Active plugins missing from visible lists are called out in a prominent separate bullet.
4. Site owners with a **verified intentional self-hiding plugin** (for example a host's management agent) can explicitly suppress its list-omission warnings via a filter (using Sagnis's `sagnis.*` hook namespace):

   ```php
   add_filter(
       'sagnis.security_visibility_allowed_hidden_plugins',
       static function ( array $files ): array {
           $files[] = 'my-host-agent/my-host-agent.php'; // regular plugin file, or mu-plugin filename like 'host-agent.php'
           return $files;
       }
   );
   ```

   This filter **only** suppresses `all_plugins` / `plugins_list` / `mustuse` / `dropins` list omissions for the listed files. It never suppresses `active_plugins` or `active_sitewide_plugins` option tampering mismatches, because active-list tampering cannot be explained by hiding a plugin from a table view.

There is **no periodic/scheduled delta alerting** in this implementation: both tests set `skip_cron => true` and run on demand on the Site Health Status screen. Because they live in an admin-only module (`is_admin()`), they are not registered on non-admin REST requests or WP-Cron requests, and core's `wp-site-health/v1/tests/...` REST namespace only exposes fixed core async test routes (not arbitrary `direct` tests). Running the check on `wp-admin/site-health.php` covers the full administrator-facing Site Health flow.

## Investigation guidance when a warning appears

1. **Read the evidence bullets:** check whether missing items are active plugins (higher urgency — code is running) or inactive plugins, and whether `active_plugins` or `site_admins` option filters are involved.
2. **Review the Users and Plugins screens** using the action links in the test result, plus the **Info** tab (`site-health.php?tab=debug`) for environment details.
3. **Inspect must-use plugins and drop-ins manually on the filesystem:** open `wp-content/mu-plugins/` and `wp-content/` (`object-cache.php`, `db.php`, `advanced-cache.php`, `sunrise.php`, etc.). Must-use and drop-in code runs before regular plugins and is a frequent hiding mechanism.
4. **Look for the hook callbacks:** search custom themes (`functions.php`), custom plugins, and mu-plugins for `users_list_table_query_args`, `pre_user_query`, `pre_get_users`, `all_plugins`, `plugins_list`, `option_active_plugins`, `pre_option_active_plugins`, or `add_action( 'query'` / `add_filter( 'query'`. The SQL filter `query` can also explain why a check fails or reports anomalous raw results.
5. **Check raw database values directly (host database console / WP-CLI SQL)** to compare outside PHP filters: `SELECT option_value FROM wp_options WHERE option_name = 'active_plugins'` and administrator rows in `wp_usermeta`.
6. **Audit recent changes** to `wp-config.php`, `functions.php`, mu-plugins, plugin files, and recent filesystem modification times. If you allowlist a plugin via `sagnis.security_visibility_allowed_hidden_plugins`, only do so after reading and verifying its code.

## Capabilities and privacy rules

- **Detailed evidence requires `manage_options`.** On multisite, detailed evidence additionally requires `is_super_admin()` (a site administrator with `manage_options` for their blog only receives the redacted summary of network-wide plugin checks).
- **Viewers without permission for details still get a status** (`good` or `recommended`), so Site Health behaves consistently, but their `description` and `actions` contain **no missing-item counts, no user IDs, no `<code>` evidence lists, and no plugin file paths**.
- **Administrator emails are never read or displayed.** The raw administrator query selects only `u.ID`; the check never queries `user_email` or `user_login` from the database and never copies `user_login` from `WP_User` results into its output. Even a full `manage_options` administrator only sees **counts and numeric user IDs** — never raw email addresses or logins.
- **Plugin file names/paths** are only included in `description` for `manage_options` viewers (and super admins on multisite). They never appear in action URLs or extra debug fields. `site_admins` mismatches only report counts, never usernames.

## Limitations of hook-based self-checking (threat-model honesty)

A Site Health test running inside WordPress is a **self-check executed on a potentially compromised PHP runtime**. It raises the cost of casual hiding and catches common rogue plugins/mu-plugins, **but it is not tamper-proof**:

- **SQL / `$wpdb` query filtering:** `$wpdb->get_col()` and `$wpdb->get_var()` still execute SQL through `wpdb::query()`, which runs the `query` filter. Malware that hooks the `query` filter (or an early loader) can inspect our `SELECT DISTINCT u.ID ...` or `SELECT option_value FROM ...` SQL and return falsified results for both ground truth and filtered queries.
- **Custom `db.php` drop-in:** a malicious `wp-content/db.php` can replace or extend `wpdb` and intercept all queries at a lower level than PHP filters, making raw ground-truth queries lie.
- **Suppressing Site Health itself:** malicious code can remove or re-prioritize our `site_status_tests` filter (`remove_filter( 'site_status_tests', 'sagnis_filter_security_visibility_site_status_tests' )`), attach a later `site_status_test_result` or `site_status_tests` filter to hide/downgrade our results, block access to `site-health.php`, or suppress the rendered accordions with JavaScript/CSS. The check itself does not currently detect whether its own registration has been removed from a page it isn't running on.
- **Plugin discovery scope:** `get_plugins()` only scans top-level `.php` files and one-level-deep plugin folders (`plugins/foo/bar.php`) in `wp-content/plugins/`. Code loaded via `require` from deeper directories, `uploads/`, or outside `wp-content`, or injected into existing active plugin files, is not a separate `get_plugins()` entry and won't be flagged by inventory comparison (though if it hooks `option_active_plugins` or user queries it may still be caught). `get_mu_plugins()` likewise only lists top-level `.php` files in `mu-plugins/`.
- **Object-cache poisoning of `get_plugins()`:** core caches `get_plugins()` in the `plugins` cache group. A malicious persistent object cache drop-in or early code priming that cache could theoretically serve a filtered plugin map to `get_plugins()` as well. `get_mu_plugins()` and `get_dropins()` are not cached by `get_plugins()`'s cache path.
- **Total-count-only filters (`found_users_query`):** filters that only falsify `FOUND_ROWS()` pagination totals without changing which IDs are returned do not change the returned ID set compared here.

For independent verification when compromise is suspected, compare the database and plugin/mu-plugin files from a **clean external environment** (database console, WP-CLI with `--skip-plugins --skip-themes`, or a fresh Sagnis release checkout) rather than relying solely on in-process Site Health checks.
