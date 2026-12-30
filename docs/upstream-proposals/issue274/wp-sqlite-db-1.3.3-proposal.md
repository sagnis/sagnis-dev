# WP SQLite DB 1.3.3: site deletion drops `wp_blogs` row but leaves site tables behind

Sagnis tracking: `sagnis/sagnis-dev#274` (workstream `#235`, `upstream-work#17`).
Tested package: `aaemnnosttv/wp-sqlite-db` tag `v1.3.3` (commit `6933d833c51f06746eb5af2dc8478565c985f957`), `src/db.php` header `Version: 1.3.3`, installed as `wp-content/db.php` drop-in.

## 1. Summary and classification

Overall classification on Sagnis Multisite: **`confirmed_blocking_defect` on site deletion**, plus a **`confirmed_non_blocking_defect` on `dbDelta()` schema-comparison drift**.

- Fresh browser and direct/programmatic `wp_install()` on a fresh Sagnis network work and create the right tables (`wp_00001_*` on Sagnis default padded layout, `wp_` / `wp_2_*` on `SAGNIS_SITE_TABLE_WIDTH=0` legacy layout, 18 WordPress tables, no stray unpadded `wp_options` on padded). Site 2 creation, `switch_to_blog()` / `restore_current_blog()`, shared `wp_users`/`wp_usermeta` and per-site roles/capabilities also work.
- Site deletion with `$drop = true` (`wpmu_delete_blog( $id, true )`) **deletes the site row from `wp_blogs` and blogmeta, but does not drop any site tables**. All 10 site tables (`wp_00002_*` on padded, `wp_2_*` on legacy) and their data remain physically in the SQLite database file. Reproduced on all four install combinations (browser/programmatic × padded/legacy).
- This happens on both `WP_DEBUG=true` and `WP_DEBUG=false`, because the condition guarding the behavior has an unquoted `defined( WP_DEBUG )` bug.

## 2. Root cause in `src/db.php` (v1.3.3)

1. `determine_query_type()` (line ~1852) matches `DROP` and sets `$this->query_type = 'drop'`.
2. In the PDO `query()` dispatch (`switch ( strtolower( $this->query_type ) )` ~line 1343), `'drop'` falls into `default:` (~line 1395) which runs `PDOSQLiteDriver::rewrite_query( $statement, 'drop' )` and then `prepare_query()` + `execute_query()`.
3. `PDOSQLiteDriver::rewrite_query()` (line 2919) has cases for `truncate`, `alter`, `create`, `describe`, `show`, `select`, `insert`, `update`, `delete`, `replace`, `optimize`, `pragma` — **no `case 'drop':` for `DROP TABLE`**. It falls into `default:` (lines 2992–2999):

   ```php
   default:
       if (defined(WP_DEBUG) && WP_DEBUG) {
           break;
       } else {
           $this->return_true();
           break;
       }
   ```

   `return_true()` (line 3658) sets `$this->_query = 'SELECT 1=1';`.

   Two compounding bugs here:
   - `'drop'` (`DROP TABLE`) is not handled explicitly, so a destructive DDL statement falls into a catch-all that replaces queries with `SELECT 1=1`.
   - `defined(WP_DEBUG)` uses an unquoted constant. On PHP 8, `WP_DEBUG` evaluates to boolean `true` or `false`, so `defined()` receives a boolean cast to `"1"` or `""` and always returns `false`. Consequently **even with `WP_DEBUG=true`** it always calls `$this->return_true()` and rewrites `DROP TABLE IF EXISTS \`table\`` into `SELECT 1=1`.
4. `query()`'s `process_results` `case 'drop':` (lines 1755–1763) then sees no PDO error and sets `$this->return_value = true`, so `$wpdb->query()` reports success with empty `last_error`.

## 3. Interaction with WordPress Multisite site deletion

- Core `wp_uninitialize_site()` (`wp-includes/ms-site.php:843`) drops site tables via `$wpdb->query( "DROP TABLE IF EXISTS \`$table\`" );` — which is silently turned into `SELECT 1=1`.
- Core `wp_delete_site()` (`wp-includes/ms-site.php`) then runs `$wpdb->delete( $wpdb->blogs, ... )` unconditionally after `do_action( 'wp_uninitialize_site', $old_site )` (it never checks whether table drops happened).
- Core `wpmu_delete_blog()` (`wp-admin/includes/ms.php:64`) discards `wp_delete_site()`'s return value and returns `null`/`void` on both success and internal failure.
- Net effect: site disappears from the network (`wp_blogs` row gone), all site content tables and files metadata remain orphaned in the database. `PRAGMA integrity_check` still returns `ok` (file is structurally valid, just leaked tables). On subsequent site creations new IDs get new tables, accumulating orphaned tables indefinitely.

## 4. Minimal reproduction (no Multisite or Sagnis required)

With `src/db.php` copied to `wp-content/db.php` and `FQDB` / `FQDBDIR` pointing at a scratch SQLite file:

```php
<?php
// After loading WordPress (or WP bootstrap) with the WP SQLite DB drop-in:
global $wpdb;
$wpdb->suppress_errors( false );
$t = $wpdb->base_prefix . 'drop_repro_test';
$wpdb->query( "CREATE TABLE {$t} (id INT)" );
$wpdb->query( "INSERT INTO {$t} (id) VALUES (1)" );

$wpdb->last_error = '';
$ret = $wpdb->query( "DROP TABLE IF EXISTS `{$t}`" );

$still_exists = $wpdb->get_var(
    $wpdb->prepare( "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name=%s", $t )
);

var_export( array(
    'drop_returned'       => $ret,          // Observed: true
    'last_error'          => $wpdb->last_error, // Observed: "" (empty)
    'table_still_present' => (bool) $still_exists, // Observed: true (table NOT dropped!)
) );
```

Observed on native SQLite (`WP_SQLite_DB\wpsqlitedb`): `drop_returned => true`, `last_error => ""`, `table_still_present => true`. (PDO ground-truth check against the SQLite file directly via `sqlite_master` confirms the table and its rows are still physically present.)

## 5. Recommended upstream fix

1. Handle `'drop'` explicitly in `PDOSQLiteDriver::rewrite_query()` (or in PDO `query()` before `rewrite_query`) so `DROP TABLE` SQL is passed through as real `DROP TABLE` DDL and **never** routed to `return_true()`.
2. Replace `defined(WP_DEBUG)` with `defined( 'WP_DEBUG' ) && WP_DEBUG` (line 2993 — only unquoted `defined(...)` in `src/db.php`, but worth auditing other `defined()` calls).
3. In PDO `query()` `case 'drop':`, derive `return_value` from the actual PDO statement execution result (`exec()` row-count / `false` check) rather than unconditionally `true` when `is_error` is false, and surface `last_error` through `$wpdb->last_error`.
4. Optional secondary cleanup (non-blocking `dbDelta` drift): `DESCRIBE` currently returns SQLite column type `INTEGER` for `bigint(20) unsigned` and normalizes default `''` such that `dbDelta()` re-reports `Changed type ... id from INTEGER to bigint(20) unsigned` and `Changed default value ... from '' to` on every identical re-run. Preserve original MySQL column type/default metadata in the SQLite information schema so `dbDelta()` is idempotent (`[]` on second run, as SQLite Database Integration 3.2.1 achieves).

## 6. Sagnis-side policy / recommendation

- No Sagnis Core patch, drop-in replacement, or plugin-specific shim is added for Alpha 9 (per global drop-in policy: do not claim or replace the database drop-in).
- Pre-schema layout compatibility is already handled by Sagnis's general bootstrap: Sagnis `wp-admin/install.php` fires `sagnis.before_install_schema` before `wp_install()` (browser path), and `sagnis_prepare_layout_on_installing_bootstrap` on `plugins_loaded` priority 1 prepares the persisted `sagnis_site_table_width` layout before `wp_install()` on `WP_INSTALLING` programmatic calls. All three tested SQLite replacements got correct padded or legacy tables without `wp_before_install_schema` firing from the plugin.
- Until fixed upstream, **WP SQLite DB 1.3.3 is not recommended on Sagnis Multisite networks where site deletion is needed**. Users wanting SQLite on Sagnis Multisite should prefer **SQLite Database Integration 3.2.1** (or the SQLite backend bundled in WordPress Databases Support v0.1.0), both verified compatible across the full lifecycle.

## 7. Ready-to-file upstream GitHub issue draft

Channel: `https://github.com/aaemnnosttv/wp-sqlite-db/issues/new` (repository has GitHub Issues enabled; no external submission made yet — prepared for maintainer review).

> **Title:** `DROP TABLE IF EXISTS` silently rewritten to `SELECT 1=1`: Multisite `wpmu_delete_blog(..., true)` deletes `wp_blogs` row but leaves all site tables orphaned
>
> Hi Evan,
>
> While testing WP SQLite DB `v1.3.3` (`src/db.php`, commit `6933d83`) on WordPress Multisite with `pdo_sqlite` (PHP 8.3, SQLite 3.x), I found that dropping tables with `DROP TABLE IF EXISTS` silently succeeds without dropping anything, which breaks `wpmu_delete_blog( $blog_id, true )` / `wp_delete_site()`.
>
> **What happens:**
> - `wp_delete_site()` / `wpmu_delete_blog()` deletes the row from `wp_blogs` and removes blogmeta, so the site disappears from the network.
> - All 10 site tables (e.g. `wp_2_posts`, `wp_2_options`, …) and their content remain physically in the `.sqlite` file (`sqlite_master` still lists them).
> - Reproduces whether `WP_DEBUG` is `true` or `false`, and also on non-multisite `DROP TABLE IF EXISTS` queries.
>
> **Root cause in `src/db.php`:**
> 1. `determine_query_type()` classifies `DROP TABLE ...` as `query_type = 'drop'`.
> 2. In PDO `query()` `default:` branch it calls `PDOSQLiteDriver::rewrite_query( $statement, 'drop' )`.
> 3. `PDOSQLiteDriver::rewrite_query()` (~line 2919) has no `case 'drop':` for `DROP TABLE`, so it lands in `default:` (~line 2992):
>    `if ( defined(WP_DEBUG) && WP_DEBUG )` — `WP_DEBUG` is not quoted, so PHP 8 evaluates the constant to boolean `true`/`false` and `defined(true)` / `defined("")` is always false. It calls `$this->return_true()`, which sets `$this->_query = 'SELECT 1=1'` (line 3658).
> 4. Back in `query()`, `case 'drop':` (~line 1755) returns `true` with no `last_error` because executing `SELECT 1=1` succeeds.
>
> **Minimal repro (just the drop-in active):**
> ```php
> global $wpdb;
> $wpdb->suppress_errors( false );
> $wpdb->query( 'CREATE TABLE wp_drop_test (id INT)' );
> $ret = $wpdb->query( 'DROP TABLE IF EXISTS `wp_drop_test`' );
> $present = $wpdb->get_var( "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='wp_drop_test'" );
> // $ret === true, $wpdb->last_error === '', $present === '1' (table still exists)
> ```
>
> **Suggested fix:** add an explicit `case 'drop':` pass-through in `PDOSQLiteDriver::rewrite_query()` for `DROP TABLE` (never `return_true()`), quote `'WP_DEBUG'` in `defined( 'WP_DEBUG' )`, and return the actual PDO `exec()` outcome from the `drop` branch so `$wpdb->query()` reports failures accurately.
>
> Secondary observation (non-blocking): `dbDelta()` is not idempotent on custom tables — repeated runs keep reporting `Changed type ... from INTEGER to bigint(20) unsigned` and `Changed default value ... from '' to` because `DESCRIBE` reports the SQLite storage type rather than the original MySQL type.
>
> Disclosure: AI tooling assisted with test harness drafting and locating the code path; a human reviewed the reproduction and findings.
