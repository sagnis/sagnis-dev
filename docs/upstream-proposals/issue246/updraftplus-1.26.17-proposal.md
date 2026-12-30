# UpdraftPlus 1.26.17 Multisite prefix proposal (Sagnis #246)

Target: **UpdraftPlus (free edition) 1.26.17**, distributed officially via WordPress.org SVN (`https://plugins.svn.wordpress.org/updraftplus/tags/1.26.17/`).

## 1. Summary of verified findings

Validation was performed natively on GitHub Actions Ubuntu runners with real MySQL 8.4.13 and MariaDB 11.4.14 Docker services and Sagnis built from `main` (padded site-table layout `wp_00001_*`, `wp_00002_*` with global tables `wp_blogs`, `wp_users`, `wp_usermeta`, etc. on base prefix `wp_`), against stock-layout Multisite (unpadded `wp_*`, `wp_2_*`).

UpdraftPlus 1.26.17 is called through the same code path as its admin UI restore (`admin.php` `restore_backup()`, around line 6203):

- global `$updraftplus_restorer = new Updraft_Restorer( new Updraft_Restorer_Skin(), $backup_set, false, $restore_options );`
- `$updraftplus_restorer->perform_restore( array( 'db' => 'db' ), $restore_options );`
- `$restore_options['updraft_restorer_replacesiteurl'] = 1` (so `UpdraftPlus_Migrator_Lite` performs post-restore search/replace).

Sources were real UpdraftPlus DB backups (`boot_backup( false, '1', false, false, false )`) of 2-site Multisite networks containing site 1 and site 2 posts, serialized URL options (`ud_test_urls` with nested arrays), `user_roles` options, role/capability `wp_usermeta` rows, and plugin-owned tables (`<site_prefix>ud_plugin_table`). Restores were run in isolated child PHP processes and verified by independent `mysqli` snapshots of physical tables.

### Full-network restore matrix (free 1.26.17)

| Source → Destination | Engine | `perform_restore` return | Physical result |
| --- | --- | --- | --- |
| Stock (`wp_`, `wp_2_`) → Stock (`wp_`, `wp_2_`) | MySQL 8.4.13 | `true` | Site 1 and site 2 posts, options, plugin rows, and capability meta keys in expected `wp_` / `wp_2_` tables; `home`/`siteurl` and serialized URLs rewritten to destination domain. **Compatible.** |
| Padded (`wp_00001_`, `wp_00002_`) → Padded (`wp_00001_`, `wp_00002_`) | MySQL 8.4.13 | `true` | All rows and capability keys in `wp_00001_*` and `wp_00002_*`; URLs rewritten to destination; 0 SQL errors. **Compatible.** |
| Padded → Padded | MariaDB 11.4.14 | `true` | Same compatible result on MariaDB. |
| Stock (`wp_`, `wp_2_`) → Padded (`wp_00001_`, `wp_00002_`) | MySQL 8.4.13 | `true` (silent) | **Blocking defect.** Site tables imported as unpadded `wp_posts`/`wp_2_posts` (invisible to live network reading `wp_00001_posts`/`wp_00002_posts`); global `wp_usermeta` overwritten with source capability meta keys `wp_capabilities` / `wp_2_capabilities` instead of destination `wp_00001_capabilities` / `wp_00002_capabilities` (live users lose role assignments on destination). |
| Padded → Stock | MySQL 8.4.13 | `true` (silent) | **Blocking defect.** Mirror image: site tables imported as `wp_00001_*` / `wp_00002_*` (invisible to stock network reading `wp_*` / `wp_2_*`); `wp_usermeta` capability keys mismatch live `wp_` / `wp_2_` tables. |

### Subsite-selective restore path (`updraft_restore_ms_whichsites`)

In the **free** package, `UpdraftPlus_Addons_Migrator` and `UpdraftPlusAddOn_MultiSite` do not exist. `updraft_restore_ms_whichsites` sets `ud_multisite_selective_restore`, which is only consulted for upload folder filtering and `restore_this_table()` via the `updraftplus_restore_this_site` filter — and **no free callback registers that filter**, so it defaults to `true`. Verified live: passing `updraft_restore_ms_whichsites = 2` in free 1.26.17 restored the **entire database**, not only site 2.

Selective subsite import (and importing a non-multisite backup into Multisite) is therefore an **UpdraftPlus Premium** feature (`restorer.php` line ~3362 explicitly returns `WP_Error( 'missing_addons', ... requires UpdraftPlus Premium )` for non-multisite → multisite DB imports). This paid-package path is recorded as an explicit untested gap (`unsupported_path`), not a Sagnis-specific defect.

## 2. Root causes and exact code locations

### A. Destination options-table lookups in `includes/migrator-lite.php` (minimal tested diff below)

1. **Line ~883 (`updraftplus_restored_db`)**:
   `$this->base_prefix` is set in `updraftplus_restore_db_pre()` from `$updraftplus->get_table_prefix( false )`, which calls `$wpdb->get_blog_prefix( 0 )` (or `base_prefix`). That returns the **base prefix** `wp_` on both stock and Sagnis padded Multisite.
   `$options_table = empty($this->new_blogid) ? 'options' : $this->new_blogid.'_options';`
   - On a padded destination, line 887 runs `SELECT option_value FROM wp_options WHERE option_name='siteurl'`. `wp_options` is not site 1's table (`wp_00001_options` is), so this lookup queries a missing table (and in PHP 8 dereferences `->option_value` on `null`, producing a warning) or stale data left over from a prior unpadded install.
   - Reproduced deterministically in the standalone regression test below: unpatched code on padded layout queries missing `wp_options` for site 1.

2. **Lines ~1051–1058 (`updraftplus_restored_db_dosearchreplace`)**:
   - Table matching does `substr($tablename, strlen($import_table_prefix))` and extracts `$tmatches[1]` as a string. On padded tables (`wp_00002_options` with `import_table_prefix = 'wp_'`), `$tmatches[1]` is `'00002'`. `$this->restored_blogs` and `$nblogs` are keyed by integer blog ID `2` (or string `'2'`), and in PHP the string key `'00002'` is **not** equivalent to `'2'` — so `!empty($this->restored_blogs[$tmatches[1]])` fails and site 2's post-import URL reconciliation is silently skipped.
   - Line ~1058 builds `$import_table_prefix.$blog_id.'_options'`. When `import_table_prefix` is `wp_`, site 2 becomes `wp_2_options`, which does not exist on a padded destination (`wp_00002_options`).
   - The same string-vs-int key mismatch occurs in `updraftplus_restored_db_table()` (around line ~604: `$blog_id = $tmatches[1];` used against `$this->restored_blogs[$blog_id]`). Optional one-line hardening there: `$blog_id = (int) $tmatches[1];`.

### B. Cross-layout table-name mapping in `restorer.php` (pseudodiff below — blocking native failure)

Full-network SQL import maps every table name with a **single** string prefix replacement:

- `old_table_prefix` = `'wp_'` (from `# Table prefix: wp_` header, or `/^([a-z0-9]+)_/i` on first table).
- `final_import_table_prefix` = `$updraftplus->get_table_prefix(false)` = `'wp_'` on both stock and padded networks.
- Consequently `str_replace_once('wp_', 'wp_', $table_name)` is the identity function: source site table prefixes (`wp_`/`wp_2_` or `wp_00001_`/`wp_00002_`) are written verbatim into the destination database instead of being mapped to the destination's resolved per-blog prefixes (`$wpdb->get_blog_prefix($blog_id)`).
- Global tables (`blogs`, `site`, `sitemeta`, `users`, `usermeta`, `blogmeta`, `registration_log`, `signups`) happen to share `base_prefix` (`wp_`) on both layouts — so `wp_usermeta` rows are restored with the **source** blog's serialized capability meta keys (`meta_key` column values like `wp_2_capabilities`), not rewritten to destination capability prefixes.

This is also why the existing public hook `updraftplus_restore_table_prefix` **cannot** fix it: replacing the single string `import_table_prefix` applies uniformly to global tables and site 1/2 tables and cannot turn `wp_2_options` into `wp_00002_options` without turning `wp_blogs` into `wp_00001_blogs` or `wp_2_options` into `wp_00001_2_options`.

## 3. Minimal source diff (tested) — `includes/migrator-lite.php`

File: `migrator-lite-resolved-prefixes.patch` (same directory).

```diff
--- a/includes/migrator-lite.php
+++ b/includes/migrator-lite.php
@@ -880,8 +880,9 @@
 // if (isset($this->new_blogid)) restore_current_blog();
 
 		// Until 1.12.25, we just used the main options table, which resulted in wrong results when importing a single site into a multisite
-		$options_table = empty($this->new_blogid) ? 'options' : $this->new_blogid.'_options';
-		$escaped_table_name = UpdraftPlus_Database_Utility::escape_table_name($this->base_prefix.$options_table);
+		$options_blog_id = empty($this->new_blogid) ? (int) get_current_blog_id() : (int) $this->new_blogid;
+		$options_prefix = is_multisite() ? $wpdb->get_blog_prefix($options_blog_id) : $this->base_prefix;
+		$escaped_table_name = UpdraftPlus_Database_Utility::escape_table_name($options_prefix.'options');
 		
 		$db_siteurl_thissite = $wpdb->get_row("SELECT option_value FROM ".$escaped_table_name." WHERE option_name='siteurl'")->option_value; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Table name is safely escaped via escape_table_name(), table name is a dynamic identifier placeholders cannot be used.
 		
@@ -1049,13 +1050,13 @@
 					$still_needs_doing = empty($this->tables_replaced[$tablename]);
 
 					// Looking for site tables on multisite
-					if ($examine_siteurls && $is_multisite && !empty($this->restored_blogs) && preg_match('/^(\d+)_(.*)$/', substr($tablename, strlen($import_table_prefix)), $tmatches) && is_numeric($tmatches[1]) && !empty($this->restored_blogs[$tmatches[1]]) && !empty($nblogs[$tmatches[1]]) && (preg_match('#^((https?://)([^/]+))#i', $this->home, $matches) || preg_match('#^((https?://)([^/]+))#i', $this->siteurl, $matches))) {
+					if ($examine_siteurls && $is_multisite && !empty($this->restored_blogs) && preg_match('/^(\d+)_(.*)$/', substr($tablename, strlen($import_table_prefix)), $tmatches) && is_numeric($tmatches[1]) && !empty($this->restored_blogs[(int) $tmatches[1]]) && !empty($nblogs[(int) $tmatches[1]]) && (preg_match('#^((https?://)([^/]+))#i', $this->home, $matches) || preg_match('#^((https?://)([^/]+))#i', $this->siteurl, $matches))) {
 						// If the database file was not created by UD, then it may be out of order. Specifically, the 'blogs' table might have come *after* the tables for the individual sites. As a result, the tables for those sites may not have been fully searched + replaced... so we need to check that.
 						// What are we expecting the site_url to be?
-						$blog_id = $tmatches[1];
+						$blog_id = (int) $tmatches[1];
 						if (empty($multisite_processed_sites[$blog_id])) {
 							$multisite_processed_sites[$blog_id] = true;
-							$escaped_table_name = UpdraftPlus_Database_Utility::escape_table_name($import_table_prefix.$blog_id.'_options');
+							$escaped_table_name = UpdraftPlus_Database_Utility::escape_table_name($wpdb->get_blog_prefix($blog_id).'options');
 							$site_url_current = $wpdb->get_var("SELECT option_value FROM ".$escaped_table_name." WHERE option_name='siteurl'"); // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared -- Table name is safely escaped via escape_table_name(), table name is a dynamic identifier placeholders cannot be used.
 							if (is_string($site_url_current)) {
 								$bpath = $this->restored_blogs[$blog_id]['path'];

```

Source vs destination separation: `$wpdb->get_blog_prefix( $blog_id )` is used **only** to look up options tables **already imported into the destination database**. Source/archive matching (`substr($tablename, strlen($import_table_prefix))`) and per-table search/replace still operate on the imported table names.

## 4. Cross-layout table mapping — pseudodiff (`restorer.php`, not yet applied upstream)

The remaining blocking defect for stock↔padded network restores is in `restorer.php`'s table renaming (`str_replace_once($this->old_table_prefix, $import_table_prefix, $this->table_name)` and the atomic final rename). Below is a focused **pseudodiff** illustrating the per-blog mapping helper and its call points (pseudocode — identifier context and constraint-name replacement must be wired into the class properties):

```diff
--- a/restorer.php
+++ b/restorer.php
@@
+	// Map a table from the backup's prefix layout to the destination's resolved prefix layout.
+	// $old_base_prefix: source base prefix (e.g. 'wp_'), derived from dump header / first global table.
+	// Destination base prefix and per-blog prefixes come ONLY from $wpdb->base_prefix / get_blog_prefix().
+	private function map_source_table_to_destination($table_name, $old_base_prefix) {
+		global $wpdb;
+		// 1. Source global tables stay on the destination global (base) prefix.
+		$global_tables = array('blogs', 'site', 'sitemeta', 'users', 'usermeta', 'blogmeta', 'registration_log', 'signups', 'blog_versions');
+		if ($old_base_prefix !== '' && 0 === strpos($table_name, $old_base_prefix)) {
+			$after_base = substr($table_name, strlen($old_base_prefix));
+			if (in_array($after_base, $global_tables, true)) {
+				return $wpdb->base_prefix . $after_base;
+			}
+			// 2. Padded subsite prefix right after base prefix: e.g. '00002_posts'.
+			if (preg_match('/^(\d+)_(.+)$/', $after_base, $m)) {
+				return $wpdb->get_blog_prefix((int) $m[1]) . $m[2];
+			}
+			// 3. Stock site 1 prefix ('wp_options' -> after_base 'options'): map to resolved site 1 prefix
+			//    only for known site-1 table suffixes or by comparing against source backup table list.
+			//    (Keep plugin-owned non-site tables under base prefix unless verified per-site.)
+			return $wpdb->get_blog_prefix(1) . $after_base; // when confirmed a site-1 table of source layout
+		}
+		return $table_name;
+	}
```

(For atomic temp-prefix renames, apply `map_source_table_to_destination()` to compute `$original_table_name` and final table names rather than a single `str_replace_once($import_table_prefix, $final_import_table_prefix, ...)`, and map serialized capability `meta_key` values in `usermeta` from source site prefixes to destination `$wpdb->get_blog_prefix($site_id) . 'capabilities'`.)

## 5. Runnable regression test (plain PHP, no MySQL required)

Test script (in Sagnis repo): `tests/sagnis/issue246-updraft-prefix-regression.php`.
Patch file: `docs/upstream-proposals/issue246/migrator-lite-resolved-prefixes.patch`.

Run locally:

```sh
php tests/sagnis/issue246-updraft-prefix-regression.php \
  --plugin-dir=/path/to/updraftplus \
  --patch=docs/upstream-proposals/issue246/migrator-lite-resolved-prefixes.patch
```

It executes the real `UpdraftPlus_Migrator_Lite::updraftplus_restored_db()` method in isolated child PHP processes with minimal WordPress/`$wpdb` stubs modeling stock (`wp_`, `wp_2_`) and padded (`wp_00001_`, `wp_00002_` with global `wp_blogs`/`wp_site`) table layouts, recording every options table queried and any query against a non-existent table.

Verified local output:

```text
UpdraftPlus destination site-prefix regression test (Sagnis #246)

[PASS] stock layout unpatched 1.26.17 must keep working
       variant=unpatched layout=stock behavior=correct missing_tables=[] site1_checked=yes site2_checked=yes
[PASS] padded layout unpatched 1.26.17 must reproduce the defect
       variant=unpatched layout=padded behavior=wrong-table/skip missing_tables=["wp_options"] site1_checked=no site2_checked=no
[PASS] stock layout patched must keep stock behavior unchanged
       variant=patched layout=stock behavior=correct missing_tables=[] site1_checked=yes site2_checked=yes
[PASS] padded layout patched must resolve destination site prefixes
       variant=patched layout=padded behavior=correct missing_tables=[] site1_checked=yes site2_checked=yes

ALL 4 CASES PASSED (unpatched reproduces on padded; patch fixes padded and preserves stock)
```

## 6. Sagnis-side policy

No Sagnis compatibility shim, patched plugin package, or Core patch is added for UpdraftPlus in Alpha 9. Public restore hooks are insufficient to remap per-site table names during SQL import (verified in the adapter audit on #246). Per maintainer decision on #246, downstream patched packages are not an option; emergency fallback (only if upstream declines) is preflight detection of cross-layout restores before DB changes, or an explicit standalone converter — never a silent MU-plugin shim.

## 7. Contribution channel and draft post

- UpdraftPlus official distribution is WordPress.org SVN; there is no official TeamUpdraft GitHub repository, CONTRIBUTING guide, or public PR workflow for the free plugin.
- First contact channel: UpdraftPlus WordPress.org support forum (`https://wordpress.org/support/plugin/updraftplus/`), asking whether maintainers prefer a forum patch, developer ticket, or specific repository.
- Any LLM assistance must be disclosed, with a human taking responsibility for the GPLv3-compatible patch and tests.

### Ready-to-post draft for WordPress.org support forum

> **Title:** Multisite restore prefix patch: resolved destination site prefixes + cross-layout table mapping (1.26.17)
>
> Hello UpdraftPlus team,
>
> We tested UpdraftPlus 1.26.17 full-network Multisite database restores on MySQL 8.4 and MariaDB 11.4 and found two prefix issues that affect custom/padded Multisite table layouts and stock↔custom prefix imports:
>
> 1. In `includes/migrator-lite.php`, `updraftplus_restored_db()` looks up the options table via `$this->base_prefix . $options_table` (which resolves to `wp_options` even when site 1's resolved table is `wp_00001_options`), and `updraftplus_restored_db_dosearchreplace()` matches `/^(\d+)_(.*)$/` into `$tmatches[1]` without integer-casting (`'00002'` misses integer key `2` in `$this->restored_blogs`) and builds `$import_table_prefix.$blog_id.'_options'` instead of the destination's `$wpdb->get_blog_prefix($blog_id).'options'`. Attached is a small unified diff against 1.26.17 that resolves destination options tables via `$wpdb->get_blog_prefix()` and integer-casts the matched blog ID, preserving stock `wp_`/`wp_2_` behavior. We have a runnable PHP regression test covering stock and padded prefixes (passes patched, reproduces on unpatched).
> 2. In `restorer.php`, full-network SQL import maps table names with a single `str_replace_once($this->old_table_prefix, $import_table_prefix, $this->table_name)`. Since `import_table_prefix` is `get_table_prefix(false)` (base prefix on Multisite), importing a backup with site table prefixes `wp_`/`wp_2_` into a network whose site prefixes are `wp_00001_`/`wp_00002_` (or vice versa) writes site tables to the source names while `wp_usermeta` capability meta keys retain source prefixes. Would you be open to mapping restored site tables per blog ID to `$wpdb->get_blog_prefix($blog_id)` while keeping global tables on `$wpdb->base_prefix`?
>
> Also, is `updraftplus_restore_this_site` intended only for Premium Multisite selective restore? We confirmed free 1.26.17 restores the full DB even when `updraft_restore_ms_whichsites` is set.
>
> What channel do you prefer for patches and regression tests (forum patch here, developer ticket, or repository)? Disclosure: AI tooling assisted with test harness drafting and initial code location; a human maintainer reviewed and takes responsibility for the GPLv3-compatible patch and tests.
