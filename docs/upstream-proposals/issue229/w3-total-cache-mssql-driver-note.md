# W3 Total Cache 2.11.1 legacy MSSQL driver: non-loadable file and unpadded `get_blog_prefix()`

Sagnis tracking: `sagnis/sagnis-dev#229` and `#248` (priority 11 MSSQL tracking ticket — explicitly outside Sagnis's required native MySQL/MariaDB target and not a 1.0 blocker).

Tested source: `BoldGrid/w3-total-cache` tag `2.11.1` (commit `099308dad956054e48f9ff43e8d39818ff387c1d`; plugin header `Version: 2.11.1`).

## 1. Runtime load test on unmodified file (`confirmed` non-loadable in PHP 8.3)

Running plain PHP against the unmodified package file:

```bash
php -r 'require $argv[1];' w3-total-cache/lib/Db/mssql.php
```

Observed result (`tests/sagnis/issue229-mssql-prefix-check.php` catches and records the same error):

```text
Error: Class "SQL_Translations" not found in lib/Db/mssql.php on line 30
```

Why this happens:
- `lib/Db/mssql.php` opens with an unbracketed `namespace W3TC;` (line 2) and never switches back to the global namespace.
- Line 30 declares `namespace W3TC` class `DbCache_WpdbBase extends \SQL_Translations` — with a leading backslash, so PHP looks for **global `\SQL_Translations`** and triggers autoload at line 30, before line 1892 has been parsed.
- The `SQL_Translations` class later in the same file (line 1892) is declared in `namespace W3TC`, so its actual name is **`W3TC\SQL_Translations`**, not global `SQL_Translations`. No file in `lib/` or anywhere else in the plugin defines global `SQL_Translations`, and W3TC's autoloader (`w3tc_class_autoload` in `w3-total-cache-api.php`) only handles `W3TC_`, `W3TCG_Google_`, and `W3TCL\` prefixes — not global `SQL_Translations`.
- Consequently `DbCache_WpdbBase` itself is never defined, and execution never reaches the constructor (`sqlsrv_connect`). Defining `DB_TYPE = 'mssql'` causes W3TC's `wp-content/db.php` drop-in to `require_once lib/Db/mssql.php`, which aborts on this exact load error before any SQL Server connection is attempted.

Conclusion for #229's "confirm whether the optional MSSQL driver is still supported by the tested W3 Total Cache release; do not infer support from source presence alone": **the MSSQL driver in W3 Total Cache 2.11.1 is not functional/bootable in its shipped form** (`unsupported_path` / unsupported driver for live runtime verification without modifying vendor code). No vendor file was modified for these checks.

## 2. Secondary prefix finding in `mssql.php` `get_blog_prefix()` (if the load bug were fixed)

Lines 643–657 of `lib/Db/mssql.php` implement `get_blog_prefix()` as a legacy copy of pre-Sagnis `wpdb::get_blog_prefix()`:

```php
function get_blog_prefix( $blog_id = null ) {
        if ( is_multisite() ) {
                if ( null === $blog_id )
                        $blog_id = $this->blogid;
                if ( defined( 'MULTISITE' ) && ( 0 == $blog_id || 1 == $blog_id ) )
                        return $this->base_prefix;
                else
                        return $this->base_prefix . $blog_id . '_';
        } else {
                return $this->base_prefix;
        }
}
```

If the `SQL_Translations` load failure were fixed upstream, this method would still:
- return `wp_` for site 1 and `wp_2_` for site 2 on a padded Sagnis layout (`wp_00001_`/`wp_00002_`), and
- bypass WordPress's `wpdb_blog_prefix` filter (and any shared Core prefix resolver).

## 3. Sagnis recommendation (per #229 planning decisions, before any downstream patch)

1. **No Sagnis Core patch, no W3 Total Cache-specific hook, and no downstream patched W3 Total Cache package.** Neither site layout generation nor MySQL/MariaDB standard DB caching is affected by this legacy driver.
2. **Standard MySQL/MariaDB driver**: see #229 native live `dbcache` evidence (standard `DbCache_WpdbNew` inherits `wpdb::get_blog_prefix` and the `wpdb_blog_prefix` filter directly).
3. **MSSQL driver (#248)**: document as `unsupported_path` / unsupported driver in W3 Total Cache 2.11.1 (file fails to load at line 30; `get_blog_prefix` also bypasses the prefix filter). Do not list Sagnis MSSQL support. Full live MSSQL verification remains deferred under #248 unless/until upstream restores a working driver.
4. **If upstream revives the driver**: fix `extends \SQL_Translations` vs `namespace W3TC` class ordering/naming and class-name collision with standard `DbCache_WpdbBase`, and have `get_blog_prefix()` delegate to core's resolved prefix contract (apply `wpdb_blog_prefix` or shared resolver) rather than raw concatenation.

## 4. Ready-to-file upstream issue draft (BoldGrid GitHub or WP.org forum)

Channel: `BoldGrid/w3-total-cache` has GitHub Issues enabled (`https://github.com/BoldGrid/w3-total-cache/issues`); external submission left for maintainer authorization.

> **Title:** Legacy MSSQL driver `lib/Db/mssql.php` fails to load (`SQL_Translations` namespace/order) and overrides `get_blog_prefix()` without prefix filter
>
> In W3 Total Cache 2.11.1 (commit `099308d`), `lib/Db/mssql.php` cannot be required without a fatal `Error: Class "SQL_Translations" not found` on line 30:
> - File uses `namespace W3TC;`, declares `class DbCache_WpdbBase extends \SQL_Translations` (global) on line 30, and defines `class SQL_Translations` (`W3TC\SQL_Translations`) only later on line 1892. No global `SQL_Translations` class exists and `w3tc_class_autoload` does not load it.
> - `wp-content/db.php` requires `lib/Db/{DB_TYPE}.php` when `DB_TYPE` is defined, so selecting this driver fails before connecting to SQL Server.
> - Also, `DbCache_WpdbBase` shares its class name with standard `lib/...` `DbCache_WpdbBase` and its `get_blog_prefix()` (~line 643) concatenates `$this->base_prefix . $blog_id . '_'` directly without applying the `wpdb_blog_prefix` filter used by core `wpdb`.
>
> Suggested options: remove the non-functional legacy MSSQL driver in a release (documenting that it is unsupported), or fix namespace/order and route `get_blog_prefix()` through core's prefix filter/contract.
>
> Disclosure: AI tooling assisted with test harness drafting and locating the code path; a human reviewed the reproduction.

## 5. Tracking status and future focused test plan (#248)

- **Upstream-work tracking**: [`sagnis/upstream-work#25`](https://github.com/sagnis/upstream-work/issues/25) (cross-linked from #229 and #248).
- **Alpha 9 status**: tracked compatibility limitation — **not a release blocker**. Alpha 9's required database target stays native MySQL/MariaDB; MSSQL is outside that target. No Sagnis Core patch, plugin-specific hook, or workaround for `lib/Db/mssql.php` is implemented, and the vendor file is never patched downstream.
- **Support status confirmed at runtime**: unmodified `lib/Db/mssql.php` in W3 Total Cache 2.11.1 fails at `require` time (`Class "SQL_Translations" not found`, line 30) — so no live SQL Server deployment of this driver exists in the unmodified release, and a live driver-boot/operation run cannot be meaningfully executed without modifying vendor code.

If a future W3 Total Cache release repairs the MSSQL driver file and claims support, #248's focused verification checklist (not duplicating #228's full native matrix) is:

1. **Driver boot on unmodified package**: on a dedicated SQL Server instance (Docker SQL Server container or external test server) with PHP `sqlsrv` extension and unmodified W3 Total Cache package, define `DB_TYPE='mssql'` and install `wp-content/db.php` drop-in; verify `require`/`wp-load.php` completes without class-not-found or driver mismatch fatal and records exact driver class and SQL Server version.
2. **Focused site-1/site-2 prefix and table resolution**: on a fresh padded Sagnis network (`wp_00001_` / `wp_00002_`) and a legacy-layout network (`wp_` / `wp_2_`), compare `$wpdb->get_blog_prefix(1)`, `get_blog_prefix(2)`, `set_blog_id()` table bindings, and `$wpdb->tables('blog')` against expected prefixes, and confirm `wpdb_blog_prefix` filter is honored (site 1/site 2 table existence and queries on those exact tables, zero queries against stray unpadded `wp_options` on padded layout).
3. **Focused cache/database operations on the driver**: verify driver connects and executes minimal Multisite operations only (options read/write, site 1 vs site 2 post insert/read isolation, `dbDelta`/schema boot check, and DB cache read/hit/write/invalidation on W3TC `file` engine if `DbCache_WpdbNew` supports this driver base) — with direct SQL Server ground-truth table checks independent of the driver. Stop at `unsupported_path` or `confirmed_blocking_defect` classification if the driver still cannot boot or resolves unpadded site prefixes.
