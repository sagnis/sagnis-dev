# Plugin and drop-in compatibility

This list tracks known Sagnis compatibility issues and documented WordPress
Multisite restrictions. It is not a list of tested or certified plugins.
An unlisted plugin may still need testing.

## A. Sagnis compatibility issues

The initial entries concern the padded table layout proposed in
[#223](https://github.com/sagnis/sagnis-dev/issues/223) for fresh Sagnis Multisite
installs. Existing WordPress-layout databases keep their original table names.
Each entry indicates whether it was reproduced or identified in source review.
Reported active sites are WordPress.org active-installation figures, checked
December 28, 2026. Entries not hosted in the WordPress.org directory are marked
as not reported.

| Plugin or drop-in | Reported active sites | Affected configuration and finding | Tracking |
| --- | ---: | --- | --- |
| [All-in-One WP Migration](https://plugins.trac.wordpress.org/browser/all-in-one-wp-migration/tags/7.115/functions.php#L962) | 4,000,000+ | **Confirmed incompatible on fresh padded Multisite for free edition 7.115.** Live native MySQL 8.4.13 / MariaDB 11.4.14 tests: `ai1wm_table_prefix()` returns `wp_` vs resolved `wp_00001_`/`wp_00002_`; free export (both default and `options.sites` subsite request) dumps all sites mixed into `SERVMASK_PREFIX_00001_*`/`SERVMASK_PREFIX_00002_*` table names; importing an unpadded archive into a padded network writes posts/plugin rows into unpadded `wp_posts`/`wp_2_posts` (invisible to Sagnis); even legacy-to-legacy and padded-to-padded restores leave stale source URLs in `home`/`siteurl` or `wp_blogs` domain. Sagnis Site Health now warns at `critical` status on padded networks (verified live). Free edition hides Multisite UI without the paid Multisite Extension (shows extension notice); extension itself remains untested pending package. Do not use on Sagnis padded Multisite networks until fixed upstream. | [#266](https://github.com/sagnis/sagnis-dev/issues/266) · [#232](https://github.com/sagnis/sagnis-dev/issues/232) · [upstream-work#9](https://github.com/sagnis/upstream-work/issues/9) |
| [UpdraftPlus](https://plugins.trac.wordpress.org/browser/updraftplus/tags/1.26.17/includes/migrator-lite.php#L880) | 4,000,000+ | Free 1.26.17 native verification (#246): same-layout full network restore works on padded (MySQL/MariaDB) and stock (MySQL) networks (posts, plugin tables, capabilities, serialized URLs). Cross-layout restores (stock↔padded) silently import into source table prefixes, missing live site tables and mismatching usermeta capability keys — blocking. Post-restore URL check also queries raw `wp_options` and skips leading-zero site IDs. Selective subsite import is Premium-only. Upstream proposal drafted. | [#246](https://github.com/sagnis/sagnis-dev/issues/246) |
| [WPvivid Backup & Migration](https://wordpress.org/plugins/wpvivid-backuprestore/) | 900,000+ | Free 0.9.141 native verification (#247): full network backup (`files+db` and `db`) and staging creation (`create_staging_task` + `run_staging_task`) work on padded and legacy MySQL/MariaDB (staging tables, `wp-config.php` prefix, URLs, live-site isolation all correct). Full network restore on padded is **blocking**: `rename_db` renames temp tables using current global `$wpdb->prefix` (`wp_00001_`) instead of resolved destination per-blog prefix, producing `wp_00001_00001_*`/`wp_00001_00002_*` invisible to live sites (stock `wp_` control passes). Subsite restore also lands in site-1 `$wpdb->prefix` tables (fails on legacy and padded in main-site context). Push staging to live is Pro-only (`unsupported_path`). | [#247](https://github.com/sagnis/sagnis-dev/issues/247) · [#234](https://github.com/sagnis/sagnis-dev/issues/234) |
| [W3 Total Cache](https://github.com/BoldGrid/w3-total-cache/blob/master/lib/Db/mssql.php) | 800,000+ | Source review: the optional legacy MSSQL driver implements its own `get_blog_prefix()` and bypasses the Sagnis hook. The standard driver passed prefix checks without a live database. | [#229](https://github.com/sagnis/sagnis-dev/issues/229) |
| [WP Security Audit Log](https://wordpress.org/plugins/wp-security-audit-log/) | 300,000+ | Free 5.7.0 native verification (#272): clean legacy `wsal_options` main-context migration works on legacy (verified compatible) and on padded transfers/drops data cleanly with version advancing to 5.7.0, but issues SQL queries against non-existent unpadded `wp_options` (`confirmed_non_blocking_defect` when no legacy notifications exist). When legacy notifications exist in main-site options, padded notification migration queries missing `wp_options` (`base_prefix` assumption), skips migrating them, and still advances version (`confirmed_blocking_defect`). Legacy `wsal_options` table naming also uses context `$wpdb->prefix` (misses `wp_wsal_options` base-prefix table or main-site table from subsite context). `WP_Helper::get_global_option` fallback switches to `get_main_network_id()` (network ID) as blog ID (wrong options table when network ID ≠ main blog ID). Shared upstream 5.7.0 bug also reproduced on legacy: missing `Notification_Helper::normalize_query()` throws fatal `Error` when migrating legacy notifications with SQL filter queries. Normal audit logging, roles, admin login, and site switching work before and after migration. | [#272](https://github.com/sagnis/sagnis-dev/issues/272) · [upstream-work#15](https://github.com/sagnis/upstream-work/issues/15) |
| [WP Staging](https://wordpress.org/plugins/wp-staging/) | 100,000+ | Free (Basic) 4.25.0 verified live on native MySQL 8.4.13 / MariaDB 11.4.14 Multisite (stock `wp_`/`wp_2_` and padded `wp_00001_`/`wp_00002_`): staging creation, staging update/push, multisite backup, and multisite restore/rollback all explicitly block Multisite in free (`Basic version doesn't support...`, `Free Version doesn't support restore of multisite backups`) before any table or filesystem changes — `unsupported_path` (WP Staging Pro paid-extension gap). Free `TableScanner` table exclusion recognizes padded site-1 vs site-2 tables correctly. Pro clone/staging/push prefix behavior remains untested. | [#270](https://github.com/sagnis/sagnis-dev/issues/270) · [upstream-work#14](https://github.com/sagnis/upstream-work/issues/14) |
| [Ultimate Multisite (WP Ultimo)](https://wordpress.org/plugins/ultimate-multisite/) | 80+ | Free 2.22.1 native verification (#269): subsite 2 site duplication and site 2 export work on padded and stock; explicit-prefix table import works across layouts. Bundled `get_db_prefix(2)` returns `wp_2_` (vs `wp_00002_`), causing bundled inferred site import (`ImportCommand::all` and `Site_Exporter` import queue) to write into stray unpadded `wp_2_*` tables invisibly to padded site 2 (blocking). `Database\Manager::get_tables(2)` returns 0 tables on padded. Main-site (site 1) duplication breaks serialized URLs on both layouts; network import in 2.22.1 is an upstream validation-only stub that imports 0 sites on both stock and padded. | [#269](https://github.com/sagnis/sagnis-dev/issues/269) · [upstream-work#13](https://github.com/sagnis/upstream-work/issues/13) |
| [WP DB Driver](https://github.com/markoheijnen/wp-db-driver/blob/master/inc/db-driver.php#L895) | 40+ | Source review: the replacement database class overrides `get_blog_prefix()` and bypasses the hook. The legacy drop-in still needs a boot check on the target WordPress and PHP versions. | [#228](https://github.com/sagnis/sagnis-dev/issues/228#issuecomment-8132335929) |
| [SharDB](https://github.com/rrennick/SharDB/blob/master/db.php) | Not reported | Source review: its routing code hashes the digits from the table name as written, so `2` and `00002` select different shards. Table creation, migration, and routing need to agree on the site ID. | [#228](https://github.com/sagnis/sagnis-dev/issues/228#issuecomment-8132143750) |
| [WP SQLite DB](https://github.com/aaemnnosttv/wp-sqlite-db/blob/master/src/db.php) | Not reported | **1.3.3 (`v1.3.3` `6933d83`) confirmed blocking defect on site deletion** on native SQLite (PHP `pdo_sqlite`, tested both on macOS PHP and CI Ubuntu): `wpmu_delete_blog($id, true)` deletes the row from `wp_blogs` and removes blogmeta, but **leaves all 10 site tables (`wp_00002_*` on padded or `wp_2_*` on legacy) and their content orphaned in the SQLite file**. Root cause: `PDOSQLiteDriver::rewrite_query()` in `src/db.php` has no `case 'drop':` for `DROP TABLE`, falling into `default:` where unquoted `defined(WP_DEBUG)` always evaluates false and calls `return_true()` (`SELECT 1=1`), while `query()` `case 'drop':` returns `true` with empty `last_error`. Minimal repro: `$wpdb->query("DROP TABLE IF EXISTS ...")` returns `true` yet table stays in `sqlite_master`. Non-blocking `dbDelta()` drift also reproduced (repeated `Changed type ... INTEGER to bigint(20) unsigned` on identical re-runs). Passing on native tests: fresh browser and direct/programmatic `wp_install()` produce correct padded (`wp_00001_*`) or legacy (`wp_`/`wp_2_`) tables via Sagnis early layout prep (plugin `wp_install` skips `wp_before_install_schema`); site 2 creation, switching/restoration, shared users/roles, and admin auth all work. Prefer **SQLite Database Integration 3.2.1** (verified compatible on all tested browser/programmatic, padded/legacy, lifecycle, and deletion paths) instead. | [#274](https://github.com/sagnis/sagnis-dev/issues/274) · [#231](https://github.com/sagnis/sagnis-dev/issues/231) · [upstream-work#17](https://github.com/sagnis/upstream-work/issues/17) |
| [WordPress Databases Support](https://github.com/adamziel/wordpress-databases-support) | Not reported | **PostgreSQL backend `confirmed_blocking_defect` on fresh installs** (tested `trunk` commit `7ded50e8`, plugin `0.1.0`, native PostgreSQL 16.16 / PHP 8.3, browser and direct/programmatic `wp_install()` on both padded default and `SAGNIS_SITE_TABLE_WIDTH=0` layouts). Its `wp_install()` and `install_network()` replacements (`wp-includes/postgresql/install-functions.php`) call `postgresql_make_db_current_silent()`, which executes non-idempotent raw `CREATE TABLE` statements (no `IF NOT EXISTS`, no `dbDelta`) and calls `wp_die('Database Error!')` on failure: install aborts on `CREATE TABLE wp_users` with `SQLSTATE[42P07] relation "wp_users" already exists` (tables pre-created by Sagnis's pre-schema `ms_global` `dbDelta`, and plugin's own `install_network('global')` would also collide with `wp_users` from its `wp_install('all')` pass). Sagnis's #231 pre-schema layout prep **did run before plugin tables** (persisted `sagnis_site_table_width=5`, site 1 tables created padded `wp_00001_*`), and `WP_PostgreSQL_DB` inherits `wpdb` `get_blog_prefix`/`wpdb_blog_prefix` contract correctly. After abort, `MULTISITE` constants are never written to `wp-config.php` and subsequent requests hit `wp_die` again from the `init` network-activation fallback. On synthetic pre-existing network tables, runtime `wpdb` routing, site 2 creation, switching, shared users/roles, `dbDelta` and site deletion work; plugin `postgresql_make_db_current_silent` re-run is non-idempotent on existing tables. SQLite backend of official v0.1.0 release tested separately on [#274](https://github.com/sagnis/sagnis-dev/issues/274). | [#273](https://github.com/sagnis/sagnis-dev/issues/273) · [#235](https://github.com/sagnis/sagnis-dev/issues/235) · [upstream-work#16](https://github.com/sagnis/upstream-work/issues/16) |
| [WP Migrate](https://plugins.trac.wordpress.org/browser/wp-migrate-db/tags/2.7.12/class/Common/Sql/Table.php#L2095) | Not reported | **Lite 2.7.12 free whole-network export, backup SQL restore, `wpmdb_tables` exclusion, and find/replace verified compatible on native MySQL 8.4.13 / MariaDB 11.4.14** (padded `wp_00001_`/`wp_00002_` tables, posts, roles meta keys, plugin tables, and changed-domain/path `home`/`siteurl` all preserved/rewritten). **Confirmed non-blocking defect on padded networks**: `get_post_types()` queries unpadded `wp_posts` and logs `WordPress database error Table ...wp_posts doesn't exist` (1 error on direct call, ~4 per export) while still returning correct post types. Legacy/unpadded layout (`wp_`/`wp_2_`) runs with 0 SQL errors. Single-subsite standalone export/migration, push/pull, and import CLI are Pro-only (untested pending Pro package). | [#267](https://github.com/sagnis/sagnis-dev/issues/267) · [#232](https://github.com/sagnis/sagnis-dev/issues/232) · [upstream-work#10](https://github.com/sagnis/upstream-work/issues/10) |
| [10up MU Migration](https://github.com/10up/MU-Migration/tree/c6ab6dbd1c1eb7c472a6d8e114f4ccfe5632c664) | Archived | **Archived upstream (2026-03-02) at commit `c6ab6db`.** Live native WP-CLI verification: `get_db_prefix( $blog_id )` concatenates `$wpdb->base_prefix . $blog_id . '_'`, returning `wp_2_` instead of resolved `wp_00002_` on padded networks. `import all` prefix inference writes site tables/plugin tables into unpadded `wp_2_*` (invisible to live padded sites — blocking). Standalone `export tables --blog_id=2` also fails to discover site 2 tables on padded (exports site 1 `wp_00001_*` tables). Explicit-prefix `import tables` with `--new_prefix` and explicit `--tables` list export work correctly on padded; default `export all --blog_id=2` exports clean `wp_00002_*` tables. | [#268](https://github.com/sagnis/sagnis-dev/issues/268) · [upstream-work#12](https://github.com/sagnis/upstream-work/issues/12) |

## B. Explicit Multisite restrictions

These are upstream support statements, reviewed in December 2026. They apply
to stock WordPress as well as Sagnis; unsupported does not necessarily mean
the plugin refuses to run.

| Plugin or edition | Reported active sites | Upstream policy |
| --- | ---: | --- |
| [Duplicator Lite](https://wordpress.org/plugins/duplicator/#faq) | 1,000,000+ | The free edition does not support Multisite networks. Duplicator Pro adds Multisite backup and migration support. |
| [BeyondSEO](https://wordpress.org/plugins/beyondseo/#faq) | 40,000+ | Single-site only; Multisite support is planned. |
| [MainWP](https://docs.mainwp.com/advanced/miscellaneous/mainwp-and-wordpress-multisite-compatibility-test) | 20,000+ | No official Multisite support. Some features can work when individual subsites are connected to the Dashboard. |
| [WPGlobus](https://wordpress.org/plugins/wpglobus/#description) | 8,000+ | Multisite is not tested or officially supported. |
| [Content Pilot](https://wordpress.org/plugins/wp-content-pilot/#faq) | 600+ | Does not support Multisite. |
| [WXD Backup Lite](https://wordpress.org/plugins/wxd-backup-lite/#faq) | Not reported | Single-site only; the plugin remains inactive on Multisite. |

Some plugins support Multisite with narrower limits. [Site Kit by Google](https://sitekit.withgoogle.com/documentation/troubleshooting/known-limitations/#wordpress-setups)
supports per-site activation, not network-wide use. [Jetpack](https://jetpack.com/support/multisite/#unsupported-features)
supports Multisite, but VaultPress Backup, Scan, and its Web Application
Firewall do not. Keep these limits scoped to the affected feature or mode.

## Multisite activation-scope policy filter

By default (`#219`), Sagnis disables stale single-site activation when a plugin is network-activated so a later network deactivation does not unexpectedly reactivate it on individual sites. This is Sagnis product policy; WordPress Core itself intentionally preserves per-site activation state.

Integrations can opt a specific plugin out via the filter `sagnis.plugin_activation.disable_single_on_network` (default `true`):

```php
add_filter( 'sagnis.plugin_activation.disable_single_on_network', function ( $disable, $plugin_basename, $network_wide ) {
    if ( 'example-plugin/example.php' === $plugin_basename && $network_wide ) {
        return false;
    }
    return $disable;
}, 10, 3 );
```

- Returning `false` restores native WordPress activation-scope semantics for Sagnis cleanup only — WordPress's own network activation record is never changed by Sagnis's filter or cleanup.
- It prevents policy marker creation, runtime hiding from `active_plugins`, and cleanup scheduling. If disabled while policy state is already pending, pending state and its scheduled event are cancelled and any orphaned policy lock is cleared without modifying per-site `active_plugins` options.
- Single-site and non-network Multisite activations are untouched. Re-enabling the filter later never recreates an old cleanup generation; a new network activation starts a fresh generation with a new token.

## Compatibility issue resolution criteria

When a compatibility issue is confirmed, use the following order of
preference:

1. **Fix it in Sagnis without a core patch.** Prefer Sagnis-owned hooks,
   filters, compatibility layers, or other isolated changes that preserve
   upstream behavior. This is the preferred solution.
2. **Fix it upstream in the affected plugin or drop-in.** Any upstream change
   must be genuinely useful to that project’s users, not a Sagnis-specific
   workaround. Keep the change as small as practical, make a serious effort to
   limit performance impact, and do not break compatibility with supported
   WordPress versions.
3. **Do both when appropriate.** If an upstream fix is the durable solution but
   sites need an immediate Sagnis workaround, carry the lightest compatible
   Sagnis fix while the upstream change is pending. Remove or retire the Sagnis
   workaround once the upstream fix is available and the supported versions no
   longer require it.
4. **Patch WordPress core only as a last resort.** A core patch is allowed only
   when neither a Sagnis-owned compatibility layer nor an upstream plugin/drop-in
   fix can solve the issue without unacceptable behavior or compatibility
   regressions. Document why the alternatives were ruled out, keep the patch
   minimal and reviewable, and add coverage for the affected upstream behavior.

## Updating the list

For a Sagnis issue, link a [bug report](https://github.com/sagnis/sagnis-dev/issues/new?template=bug_report.md)
and record the plugin version or revision, Sagnis build, affected configuration,
and what happened on stock WordPress when tested. Distinguish runtime
reproduction from a code finding or an untested candidate. When a fix ships,
record the first fixed version.

For an upstream Multisite restriction, link the maintainer’s documentation or
plugin FAQ and record when it was checked. Scope it to the relevant edition,
feature, or activation mode. Missing documentation alone is not evidence that
Multisite is unsupported.
