# Site-table width migration plan (#253)

Status: **approved design plan; implementation deferred** until Alpha 9 compatibility verification is complete. This document defines the supported migration design, entry points, preflight invariants, resumable execution and recovery protocol, rollback boundaries, and future validation matrix.

Related: [#253](https://github.com/sagnis/sagnis-dev/issues/253) · width-as-minimum policy in [#252](https://github.com/sagnis/sagnis-dev/issues/252) (`docs/multisite-table-layout.md`) · persisted layout in `wp_sitemeta` (`sagnis_site_table_width`) and `wp-config.php` (`SAGNIS_SITE_TABLE_WIDTH`).

## 1. Scope and approved principles

Approved planning decisions:

1. **Width changes are explicit, authenticated migrations only.** Setting `SAGNIS_SITE_TABLE_WIDTH` in `wp-config.php` or editing `sagnis_site_table_width` by hand on a live network is **not** a supported migration. `ms-layout.php` and #252 keep treating width as a read-only layout invariant during ordinary requests and site creation.
2. **First implementation surface is WP-CLI.** An admin UI may follow later in a separate ticket and must wrap the same engine and preflight rules rather than reimplementing them.
3. **Unknown or plugin-created tables do not block migration by default**, but they are **inventoried, reported, and excluded from silent renaming**. Renaming a plugin table happens only through an explicit, reviewed table map supplied by the operator or plugin.
4. **A verified backup is required before execution.** Dry-run/plan is read-only and needs no backup; execution refuses to start without a backup manifest that passes checksum and structural verification.
5. **Rollback restores table names and layout metadata only.** Application-data rollback (posts, users, options written outside migration metadata) is backup-based, never reverse-SQL-improvised.
6. **Implementation is deferred** past Alpha 9 compatibility verification; Alpha 9 delivers this plan and the #252 pre-write identifier safety guard. No width-changing code is shipped as an ordinary setting in Alpha 9.
7. **Persisted layout marker and generated configuration are updated only after verification.** `wp_sitemeta` (`sagnis_site_table_width`) and `wp-config.php` (`SAGNIS_SITE_TABLE_WIDTH`) are never updated until all planned table renames and `usermeta` rewrites have completed and passed physical/checksum/count verification.

## 2. Definitions and layout invariants

- **Base prefix**: `$wpdb->base_prefix` (for example `wp_`). Shared network/global tables (`$wpdb->tables('global')`, `users`, `usermeta`, `blogs`, `site`, `sitemeta`, `blogmeta`, `signups`, `registration_log`) are **never renamed** by a width migration.
- **Site-scoped tables**: the 10 Core blog tables (the suffixes in `$wpdb->tables('blog', false)`, such as `posts`, `postmeta`, `options`, `term_relationships`) plus plugin site tables. Their names derive from `$wpdb->get_blog_prefix( $blog_id )`, which on Sagnis is `<base_prefix><padded blog_id>_` for `SAGNIS_SITE_TABLE_WIDTH > 0` and `<base_prefix>` (site 1) or `<base_prefix><blog_id>_` (other sites) for legacy width `0`.
- **Why width changes touch every site**: changing minimum width from `W_old` to `W_new` changes the prefix of **every** site ID whose decimal length or zero-pad width differs between widths (for width 5→7 even site 1 changes `wp_00001_` → `wp_0000001_`). A legacy↔padded transition (`0 ↔ N > 0`) also changes site 1's prefix (`wp_` ↔ `wp_00001_`).
- **Unsupported target widths / no-ops rejected before any write**:
  - Non-integer, negative, or width outside installer bounds (`1..(max_length - B - 1 - max_suffix_len)` for width > 0; `0` reserved for legacy-layout transition only when explicitly requested via `--allow-legacy-target`).
  - Target width identical to persisted width (no-op is rejected as unsafe/meaningless).
  - Any candidate target table name exceeding the 64-character identifier limit (`strlen` byte length), including plugin explicit-map targets.
  - Multi-network installations: first implementation operates on the current network ID's sites only if all sites sharing site tables belong to the migration scope; cross-network shared site tables are blocked in v1 unless all networks on that blog set are included in the plan.

## 3. WP-CLI command surface (v1)

All commands live under the existing `sagnis` WP-CLI command group (matching `wp sagnis plugin-activation-policy` in `plugin-activation-policy.php`):

| Command | Writes? | Purpose |
| --- | --- | --- |
| `wp sagnis table-width status [--format=json]` | Read-only | Prints persisted width (`sitemeta` + constant), minimum-width policy summary, site count, max site ID, identifier digit headroom, and active lock / interrupted journal state. |
| `wp sagnis table-width plan <new_width> [--allow-legacy-target] [--table-map=<json-file>] [--out=<plan.json>]` | Read-only (writes plan file only to operator-specified path) | Runs full preflight inventory and identifier/FK/view checks, produces deterministic dry-run plan with `plan_hash` (SHA-256 of canonical JSON inventory + config snapshot hash). |
| `wp sagnis table-width verify-backup --manifest=<backup-manifest.json>` | Read-only | Validates backup file(s) exist, SHA-256 digests match manifest, table inventory covers all source site/global tables, and manifest records a successful verification restore (or operator-attested checksum check with explicit `--allow-untested-restore` refusal by default). |
| `wp sagnis table-width run --plan=<plan.json> --backup-manifest=<backup-manifest.json> --yes [--batch-sites=<n>]` | **Writes** | Authenticated execution entry point. Refuses without `--yes`, valid unexpired plan hash matching live DB state, verified backup manifest, free advisory + file locks, and `wp-config.php` writability. |
| `wp sagnis table-width resume --yes` | **Writes** | Resumes an interrupted migration from its journal and current physical table state. Refuses if live `GET_LOCK` is still held by another live process. |
| `wp sagnis table-width rollback --yes` | **Writes** | Reverses completed/verified table renames and metadata changes to restore the pre-migration table names and layout metadata from the journal. Never rolls back application data rows. |
| `wp sagnis table-width unlock --force --yes` | **Writes** | Break-glass removal of stale on-disk/sitemeta lock records **only after** verifying MySQL `GET_LOCK` is not held by any other connection and no migration process is running. Requires journal consistency check first. |

**Authentication and authorization model:**
- WP-CLI runs as an authenticated OS user with write access to the database and `wp-config.php` (checked before any write). No unauthenticated HTTP endpoint or public AJAX/REST route is registered for width migration.
- Plan files and manifests carry a SHA-256 digest (`plan_hash`) over canonical JSON. `run` recomputes the live site inventory (`wp_blogs` blog IDs/domains/paths, per-site table list, `wp_blogs` `AUTO_INCREMENT` after disabling `information_schema_stats_expiry` for session) and refuses if any drift occurred since `plan` (preventing stale-plan renames after a new site was added).
- `--yes` is mandatory for all write subcommands; interactive confirmation (`WP_CLI::confirm`) required unless `--yes` is passed. `--allow-legacy-target` requires explicit flag in both `plan` and `run`.

## 4. Dry-run inventory and preflight report (`plan`)

`plan <new_width>` produces a complete, machine-readable report with **zero database writes**:

1. **Current layout snapshot**: persisted `sitemeta` `sagnis_site_table_width`, `SAGNIS_SITE_TABLE_WIDTH` constant in `wp-config.php`, base prefix `$wpdb->base_prefix`, table prefix `$table_prefix`, multisite domain/path constants, and checksum of `wp-config.php`.
2. **Core site table inventory**: for every site in `wp_blogs` on scope network(s), list all 10 Core blog tables resolved through `$wpdb->get_blog_prefix( $blog_id )`, verify existence in physical schema (`information_schema.TABLES` after disabling stats cache for session), and compute exact target name under `<base_prefix><str_pad(blog_id, new_width)>_` (or legacy target format).
3. **Plugin / unknown table inventory**: scan `information_schema.TABLES` for tables in the database matching site-prefix patterns (`<base_prefix>\d+_` and `<base_prefix><digits>_` for legacy IDs, or matching any known site's old/new prefix) that are **not** Core blog tables and **not** global tables. Each is listed with:
   - schema/table name, engine, approximate or exact row count (exact `COUNT(*)` for small tables, `information_schema` estimate labeled as estimate for large tables),
   - matched site ID (if unambiguous) or `unknown_site` classification,
   - disposition: **`excluded` by default** (never silently renamed), or **`mapped`** only if explicitly present in a reviewed `--table-map` JSON file (`{ "old_table": "new_table", ... }`).
   - Ambiguous names matching multiple sites or no known blog ID are always `excluded` and flagged for manual review.
4. **Usermeta and per-site capability/role artifacts** (non-table side effects of prefix changes):
   - In shared `<base_prefix>usermeta`, rows with `meta_key` equal to `<old_site_prefix>capabilities` or `<old_site_prefix>user_level` move to `<new_site_prefix>capabilities` / `<new_site_prefix>user_level` (table rename alone does not move `meta_key` strings).
   - Plugin usermeta meta keys prefixed with old site prefix can be added to the rewrite map via the future engine filter `sagnis.width_migration_usermeta_key_suffixes` (default suffixes `capabilities` and `user_level` only — plugin meta suffixes never guessed silently).
   - Record exact row counts per `(old_meta_key, new_meta_key)` and pre-check that no target `meta_key` collision exists (`old` != `new` and per-user `(user_id, meta_key)` collision count checked before run).
5. **Views, triggers, routines, and foreign keys**:
   - Query `information_schema.VIEWS` and `information_schema.ROUTINES` / `TRIGGERS` in the schema for definitions referencing any source table name; report all references.
   - Query `information_schema.KEY_COLUMN_USAGE` / `REFERENTIAL_CONSTRAINTS` for foreign keys touching source tables. WordPress core has no FKs; if any FK constraint references affected tables, **preflight blocks migration** with an explicit report rather than risking implicit constraint renaming failures.
   - Views referencing source tables are inventoried with their `VIEW_DEFINITION` saved into the plan for recreation; default policy requires operator `--view-policy=recreate` confirmation in the plan manifest before `run` if dependent views exist (otherwise blocks with instruction to drop/recreate views after migration or exclude view-referencing tables explicitly).
6. **Identifier length & width bound validation**: every source and target table name is checked for `<= 64` byte length (or `sagnis.site_table_identifier_max_length` value, never above 64 on MySQL/MariaDB), and `new_width` is validated against the installer's formula (`new_width <= 64 - strlen(base_prefix) - 1 - max_suffix_length`). Any violation fails `plan` before a plan file can be used for `run`.
7. **Writability and disk checks**: `wp-config.php` writable by the WP-CLI PHP user; free disk space estimate vs table sizes (`DATA_LENGTH` + `INDEX_LENGTH` sum) sufficient for backup/log growth; no active `sagnis_migration_lock` journal from a prior run.

## 5. Verified backup requirement

Before `run` can begin, the operator must provide `--backup-manifest=<path>` referencing a JSON manifest produced by `verify-backup` (or an external backup tool plus `verify-backup` inspection). Manifest fields:

- `format_version` (1), `created_at` (UTC timestamp), `generator` (`mysqldump --single-transaction` / `mariadb-dump` / physical snapshot tool name & version),
- `database_name`, `server_version` (MySQL/MariaDB version string),
- `files`: array of backup file paths + relative sizes + `sha256` digests,
- `inventory`: sorted list of all `schema.table` names present in the backup, asserted by `verify-backup` to be a superset of all current network tables (global + every site table),
- `restore_verified_at` + `restore_target` (disposable verification database name or attestation record): default policy requires evidence that a test restore into a scratch database completed successfully and matched table list/counts; for very large sites where test-restore is operator-attested externally, an explicit documented flag with human confirmation is required — never silent skip.

`run` re-hashes every backup file and re-verifies manifest integrity immediately before acquiring the migration lock and before the first DDL. If verification fails, exit non-zero with **zero database writes** (journal/sidecar table is only created after backup verification succeeds, or created inside lock after backup check — design choice: run backup verification **first**, then create lock/journal state so a failed backup check leaves literally nothing in the database).

## 6. Maintenance mode, traffic draining, and locking

Migration must never run concurrently with site creation or normal front-end traffic that writes site tables:

1. **Exclusive database advisory lock**: `SELECT GET_LOCK( 'sagnis_site_table_width_migration', 0 )` on a dedicated long-lived PDO/mysqli connection held open for the duration of the `run`/`resume` process. MySQL/MariaDB `GET_LOCK` is session-scoped and automatically released by the server if the PHP process crashes or is killed — preventing stale permanent DB locks. If lock acquisition fails (0 or NULL), abort immediately with zero writes.
2. **Persistent migration journal + bootstrap guard**: a Sagnis-owned network sidecar table `<base>sagnis_migration_state` (global/shared name, never site-prefixed, never renamed by migration) stores one row per migration (`migration_id` UUID, `plan_hash`, `old_width`, `new_width`, `phase`, `current_site_id`, `last_completed_site_id`, `status` in `planned|running|paused_error|rollback_running|completed|rolled_back`, `started_at`, `updated_at`) and a per-site step table `<base>sagnis_migration_steps` (`blog_id`, `source_names` JSON, `target_names` JSON, `status` in `pending|in_progress|renamed_unverified|verified|rolled_back`, `checksum_before`, `checksum_after`, `attempts`, `last_error`).
   - During `status` in `running` or `paused_error`, Sagnis's early bootstrap guard (hooked in a future Core patch alongside `ms-layout.php`, before site queries execute) **rejects normal web traffic** with HTTP 503 maintenance response (and disables WP-Cron HTTP spawning) unless an authenticated resume context/flag is active. This prevents mixed-layout requests between table renames and the final metadata switch.
   - Also place a standard WordPress `wp-content/maintenance.php` file (with `.sagnis-width-migration` marker so only Sagnis-created maintenance files are removed automatically) before first rename and keep it until metadata verification and cache flush complete. Remove maintenance marker only on verified `completed` or verified `rolled_back`.
3. **Operator preconditions**: document stopping external queue workers, cron containers, and long-running CLI imports pointing at the same DB, and disabling `DISABLE_WP_CRON` / cron loops during `run`. Sagnis preflight checks for active long-running queries (`information_schema.PROCESSLIST` / `performance_schema` where permitted) touching site tables and warns/blocks on active `INSERT/UPDATE/DELETE` transactions on site tables.

## 7. Resumable, verifiable execution protocol (`run` / `resume`)

### Why not one big transaction?
MySQL and MariaDB DDL (`RENAME TABLE`, `ALTER TABLE`) performs an **implicit commit** and cannot be rolled back by `ROLLBACK`. A single multi-table transaction is therefore not achievable. Instead Sagnis uses:

- **Write-ahead per-site state machine** (journal rows committed before and after each DDL),
- **One atomic `RENAME TABLE` statement per site** for all of that site's Core (and explicitly mapped plugin) tables (`RENAME TABLE t1 TO s1, t2 TO s2, ...` — MySQL executes multi-table `RENAME TABLE` atomically as a group: if any target name is invalid/busy or any source is missing, the statement fails and none of the listed tables are renamed), and
- **Deterministic physical-state reconciliation on `resume`** (never blindly re-running recorded SQL).

### Phases and per-site steps

0. **Phase `lock_and_maintenance`** (after backup verification): acquire `GET_LOCK`, open journal tables, write migration row (`running`), record `old_width`/`new_width`/`plan_hash`, write `wp-content/maintenance.php` marker, flush object cache.
1. **Phase `validate_plan_live`**: re-verify plan hash against current physical table inventory and `wp-config.php` hash. Refuse and roll back lock if drifted (leaves zero table renames).
2. **Phase `rename_sites`** (iterating sites in ascending `blog_id` order):
   - Write step row (`in_progress`) with exact source & target name arrays **before DDL** (transactional commit on sidecar journal table).
   - Compute `CHECKSUM TABLE <source tables>` before rename (stored in step row; for tables with 0 rows or checksum unsupported, also record exact `COUNT(*)` per table).
   - Execute single `RENAME TABLE src1 TO dst1, ...` statement for that site's mapped tables.
   - Mark step `renamed_unverified`.
   - **Per-table verification** immediately after rename: all target names exist, zero source names from that step's batch remain in schema, `CHECKSUM TABLE` / `COUNT(*)` for every target matches the recorded pre-rename values (data and indexes preserved by `RENAME TABLE`; column/index metadata compared via `information_schema.COLUMNS` + `STATISTICS` counts before vs after). On mismatch, mark step `paused_error` and stop before any metadata change (system remains in maintenance mode; `resume` re-checks or `rollback` reverses verified sites).
   - Mark step `verified` and update `last_completed_site_id`.
3. **Phase `rewrite_usermeta_keys`** (only after all site table renames `verified`):
   - Inside a single InnoDB transaction on `<base>usermeta` (DML, transactional — unlike DDL), for each site apply `UPDATE <usermeta> SET meta_key = <new_meta_key> WHERE meta_key = <old_meta_key>` for each core/plugin suffix in the rewrite map, verifying affected row count equals preflight count (plus collision pre-check ensuring `new_meta_key` rows didn't already exist for those users). Commit and verify total row counts per new key match plan.
   - Flush WordPress user/role cache keys after metadata switch.
4. **Phase `metadata_update`** (only after all renames and usermeta rewrites verified):
   - Record metadata pre-values in journal (`old_width`, `wp-config.php` pre-hash and backup copy of original `wp-config.php` stored in protected migration backup directory outside webroot or operator-specified path with mode `0600`).
   - Update `wp_sitemeta` row (`site_id = 1, meta_key = 'sagnis_site_table_width'`) to `new_width` (and also ensure no stale duplicate `sagnis_site_table_width` rows for site 1 exist — preflight checks count = 1).
   - Atomically update `wp-config.php` `define('SAGNIS_SITE_TABLE_WIDTH', <new_width>);`: read current config, replace existing `SAGNIS_SITE_TABLE_WIDTH` define (regex covering `define('SAGNIS_SITE_TABLE_WIDTH', ...)` and `define( 'SAGNIS_SITE_TABLE_WIDTH', ... )`) or insert via `sagnis_insert_multisite_config_constants()` before the stop-editing marker, write to `wp-config.php.tmp.<random>` with mode `0600`, `fsync` if available, `rename()` atomically into place. Never append after `require wp-settings.php` (reuses invariant from #305).
   - Flush object cache (`wp_cache_flush()`), clear opcache for `wp-config.php` and layout files (`opcache_invalidate`).
5. **Phase `post_verify_and_complete`**:
   - Verify `$wpdb->get_blog_prefix( $blog_id )` for sample/all blog IDs equals expected `new_width` prefixes by loading layout resolver fresh (or comparing computed strings from width function), verify all target tables exist and no Core source tables for migrated blogs remain, verify roles (`get_role('administrator')` non-empty per site after `switch_to_blog`/`restore_current_blog` — run in a fresh sub-request/CLI subprocess that bootstraps with new config!), and admin login/membership capability meta keys resolve.
   - Mark migration row `completed`, remove migration maintenance marker (only if no other WP maintenance file active), release `GET_LOCK` (or let process exit release it). Keep journal tables for audit/recovery until explicit cleanup in a later `status`/cleanup command.

### Interruption recovery (`resume`) — deterministic state reconciliation

If the process is killed at any step, a later `wp sagnis table-width resume --yes` (run after verifying `GET_LOCK` is free):

- Reads the migration row and per-site step rows.
- For each step in `in_progress` or `renamed_unverified`, **queries physical `information_schema.TABLES` directly** (bypassing cached stats):
  - All sources exist and no targets exist → DDL never committed → set step back to `pending` and execute cleanly from `pending`.
  - All targets exist and no sources exist → DDL committed atomically before journal update → run checksum/row-count verification and advance step to `verified` (never rename twice).
  - Mixed existence (only possible for non-atomic external intervention, not single-statement MySQL `RENAME TABLE`) → **refuse automatic continue** and print exact per-table state for manual recovery from backup; never guess.
- If journal `phase` is `metadata_update` (`sitemeta` updated, `wp-config.php` write possibly interrupted): compares `sitemeta` width and `wp-config.php` constant against `new_width`; if `sitemeta` already updated and `wp-config.php` still old, finishes atomic `wp-config.php` update from journal target value and runs `post_verify_and_complete` (consistent state guaranteed by maintenance lock throughout).
- If all sites verified and metadata already updated, `resume` only runs `post_verify_and_complete` and marks `completed`.

## 8. Rollback and recovery boundaries (`rollback`)

Per approved decision: **rollback restores table names and layout metadata only; data rollback remains backup-based.**

### Engine rollback (`wp sagnis table-width rollback --yes`)

Valid when migration status is `running`/`paused_error` (before `completed`) or for operator-requested post-completion structural reversal (explicitly warned that data written under the new layout is preserved structurally by reverse renames, not reverted):

1. Acquire `GET_LOCK` and keep bootstrap 503/maintenance lock active.
2. Reverse `usermeta` meta_key rewrites **only if** that phase was committed (inside one InnoDB transaction, mapping `new_meta_key` back to `old_meta_key` for keys rewritten by this migration ID and verifying counts; refuse automatic reverse if conflicting `old_meta_key` rows were independently created after switch — report for manual review).
3. For each site step in reverse `blog_id` order where physical target tables exist and sources do not:
   - Single atomic reverse `RENAME TABLE dst1 TO src1, ...` and verify table existence + row-count/checksum match to pre-migration baseline.
   - Mark step `rolled_back` in journal.
4. Only after all tables physically restored and verified: restore `sitemeta` `sagnis_site_table_width` to `old_width` and atomically restore `wp-config.php` from the saved pre-migration `wp-config.php` copy (verifying SHA-256 of restored config matches journal `pre_config_sha256` — except for the width define line itself if config had external unrelated edits, in which case edit only the width define line atomically).
5. Run `post_rollback_verify` in a fresh bootstrap child to confirm old prefixes resolve and roles/site options load, flush caches, remove Sagnis maintenance marker, mark journal `rolled_back`, release `GET_LOCK`.

### Backup-based data recovery

- If data corruption, bad SQL, or partial-state inconsistency outside the journal's invariants is found, **do not attempt engine rollback** — keep maintenance mode active and follow disaster recovery: restore the verified pre-migration backup into the database (documented procedure: drop/recreate database from backup after snapshotting current broken state for forensics, or point-to-point restore on a replacement instance), and restore the matching pre-migration `wp-config.php` saved in the migration backup manifest.
- Because rollback of names/metadata never restores overwritten user data, migration commands and docs state plainly: **table renames preserve data; metadata rollback is structural; full recovery from logical corruption is backup-based.**

## 9. Interaction with existing invariants and tooling

- **Site creation during migration**: #252's `pre_wp_insert_site` preflight also refuses site creation whenever a width migration journal is in non-terminal state (defense in depth alongside 503 maintenance guard), preventing auto-increment allocation during rename steps.
- **Third-party plugins and drop-ins**: plugins resolving prefixes through `$wpdb->get_blog_prefix()` / `$wpdb->prefix` / `wpdb_blog_prefix` automatically pick up `new_width` on next request after metadata switch and cache flush. Hardcoded table names, cached `wpdb->prefix` values in long-running daemon processes (object cache Redis daemon, RoadRunner/Swoole/ePHPm worker processes), or fixed-width regexes (`\d{5}` instead of `\d{5,}`) require restarting application workers after completion — listed as an explicit post-migration step in command output. Excluded (unmapped) plugin tables stay at their old names: their owners must either use the explicit reviewed `--table-map` for full rename or migrate them via plugin tooling before sites query them; `run` prints a prominent warning listing every excluded plugin table that may still be expected at old/new prefixes.
- **64-character identifier limit**: preflight enforces `<= 64` bytes on every target table name (Core and mapped plugin tables). With default `wp_` base prefix (`max_suffix_len` 18), max decimal digits of site IDs that fit is `64 - (3 + 1 + 18) = 42`; with custom longer base prefixes `D = 64 - (strlen(base_prefix) + 1 + max_suffix_length)`. Width changes that would push **any existing site's** Core or mapped table beyond 64 are blocked in `plan` before any DB write. Headroom warnings (#252's 5% filterable rule) remain active at the new width after completion.
- **SQLite / Playground**: MySQL/MariaDB is the target engine for v1 (`RENAME TABLE`, `GET_LOCK`, `information_schema` semantics and `mysqldump` verification are MySQL-specific). On SQLite/Playground backends `run` refuses cleanly with `unsupported backend for width migration` rather than applying partial dialect-specific SQL. Legacy width `0` networks follow the same rules (including site 1 `wp_` ↔ `wp_00001_` rename and usermeta `wp_capabilities` ↔ `wp_00001_capabilities` rewrite).

## 10. Future implementation & validation matrix (when deferral lifts)

Implementation lands only after Alpha 9 compatibility verification is complete. Required tests on GitHub Actions native Docker **MySQL 8.4** and **MariaDB 11.4** (PHP 8.3 `mysqli`/`pdo_mysql`, disposable databases only):

1. **Width `5 → 7` and `5 → 3` happy paths** (includes site 1 prefix change `wp_00001_` ↔ `wp_0000001_` and `wp_0001_`): all Core tables physically renamed, 0 old tables left, `CHECKSUM TABLE` identical before/after, `usermeta` capability and user_level keys rewritten, `sitemeta` and `wp-config.php` updated last and consistent, roles/admin login/site switching verified in fresh bootstrap.
2. **Legacy `0 ↔ 5` transitions**: site 1 `wp_options` ↔ `wp_00001_options` and site 2 `wp_2_options` ↔ `wp_00002_options` with capability key rewrite (`wp_capabilities` ↔ `wp_00001_capabilities`), `sagnis_get_site_table_width()` / constant behavior verified after reload.
3. **Exact identifier-limit preflight failures**: width/prefix combination yielding a 65-character target table fails in `plan` with zero journal/DDL writes; exact 64-character target succeeds.
4. **Stale plan / new site drift**: create site after `plan` → `run` refuses plan-hash mismatch before any write.
5. **Backup manifest enforcement**: missing manifest, altered backup sha256, incomplete table list in manifest, or failed verification attestation all refuse before lock/journal creation; valid manifest proceeds.
6. **Fault-injection interruption & `resume`**: inject exit/kill at (a) right after step journal `in_progress` before DDL, (b) after `RENAME TABLE` before step `verified`, (c) after usermeta commit before metadata, (d) after `sitemeta` write before `wp-config.php` rename, (e) after `wp-config.php` write before `completed`. In every case a new process `resume` reconciles physical state and completes cleanly with checksums and roles intact, never double-renaming or double-rewriting meta keys.
7. **`rollback` verification**: interrupt mid-rename after 2 of 4 sites renamed → `rollback` restores exact pre-migration table names, usermeta keys, `sitemeta` width, and byte-exact pre-migration `wp-config.php` define, with site 1/site 2 data rows intact (row counts/content checksums equal pre-migration).
8. **Plugin/unknown table policy**: unknown site-prefixed tables appear in plan report as `excluded`, remain physically untouched (not silently renamed) on default run, and are renamed only via explicit reviewed `--table-map` (also preflighted for 64-char limit).
9. **Views and FK detection**: dependent view inventoried and handled per view policy; table with foreign key reference blocks in preflight before any write.
10. **Maintenance & lock safety**: concurrent HTTP request during `running` receives 503 maintenance (never queries mixed prefixes); `wp site create` / `wpmu_create_blog` during migration is refused; two concurrent `run` invocations result in only one acquiring `GET_LOCK`; crash simulation releases `GET_LOCK` automatically so `resume` can proceed.
11. **Existing regression suites**: `npm run test:sagnis`, #228 native matrix, #252 width-boundary tests (after migration width changes, #252 boundary preflight uses the new minimum width from `sitemeta`/`wp-config.php` consistently).

## 11. Future admin UI boundary (post-v1, separate ticket)

Any future admin UI must:
- live in Network Admin (super admin + `manage_network_options` capability + nonce + re-authentication password/confirmation token),
- present the exact dry-run `plan` JSON diff summary (Core renames, excluded plugin tables, explicit mapped plugin tables, usermeta key rewrites, views, estimated duration, maintenance-mode warning) and require typed confirmation of target width,
- require uploading or verifying a backup manifest attestation before enabling the execute button,
- never expose width as a plain settings field saved by a normal options form, and never run renames synchronously inside one long PHP web request (queue/resumable batches driven by the same engine state machine).
