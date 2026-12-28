# Plugin and drop-in compatibility

This list tracks known Sagnis compatibility issues and documented WordPress
Multisite restrictions. It is not a list of tested or certified plugins.
An unlisted plugin may still need testing.

## A. Sagnis compatibility issues

The initial entries concern the padded table layout proposed in
[#223](https://github.com/sagnis/sagnis-dev/issues/223) for fresh Sagnis Multisite
installs. Existing WordPress-layout databases keep their original table names.
Each entry indicates whether it was reproduced or identified in source review.

| Plugin or drop-in | Affected configuration and finding | Tracking |
| --- | --- | --- |
| [W3 Total Cache](https://github.com/BoldGrid/w3-total-cache/blob/master/lib/Db/mssql.php) | Source review: the optional legacy MSSQL driver implements its own `get_blog_prefix()` and bypasses the Sagnis hook. The standard driver passed prefix checks without a live database. | [#229](https://github.com/sagnis/sagnis-dev/issues/229) |
| [WP DB Driver](https://github.com/markoheijnen/wp-db-driver/blob/master/inc/db-driver.php#L895) | Source review: the replacement database class overrides `get_blog_prefix()` and bypasses the hook. The legacy drop-in still needs a boot check on the target WordPress and PHP versions. | [#228](https://github.com/sagnis/sagnis-dev/issues/228#issuecomment-8132335929) |
| [SharDB](https://github.com/rrennick/SharDB/blob/master/db.php) | Source review: its routing code hashes the digits from the table name as written, so `2` and `00002` select different shards. Table creation, migration, and routing need to agree on the site ID. | [#228](https://github.com/sagnis/sagnis-dev/issues/228#issuecomment-8132143750) |
| [WP SQLite DB](https://github.com/aaemnnosttv/wp-sqlite-db/blob/master/src/db.php) | Reproduced with 1.3.3 in CLI Playground: calling the drop-in's `wp_install()` directly creates unpadded tables. The browser installer created padded tables and adding site 2 worked. | [#231](https://github.com/sagnis/sagnis-dev/issues/231) |
| [WordPress Databases Support](https://github.com/adamziel/wordpress-databases-support) | Source review: its PostgreSQL backend supplies its own `wp_install()` implementation. Direct/programmatic installation may bypass Sagnis’s pre-schema preparation, as with WP SQLite DB. Verify its `wpdb` prefix resolution and installer paths. | [#235](https://github.com/sagnis/sagnis-dev/issues/235) |
| [All-in-One WP Migration](https://plugins.trac.wordpress.org/browser/all-in-one-wp-migration/tags/7.115/functions.php#L962) | Confirmed source finding in 7.115: `ai1wm_table_prefix()` returns the base prefix for site 1 and concatenates the raw ID for later sites, while fresh Sagnis networks use padded IDs. Sagnis Site Health now warns before export/restore; the Multisite Extension still requires a disposable-network migration test and is not certified compatible. | [#232](https://github.com/sagnis/sagnis-dev/issues/232) |
| [UpdraftPlus](https://plugins.trac.wordpress.org/browser/updraftplus/tags/1.26.17/includes/migrator-lite.php#L880) | Source review of 1.26.17: restore-time URL rewriting looks up options using unpadded table names and may miss site IDs with leading zeros. Verify a changed-domain Multisite restore. | [#232](https://github.com/sagnis/sagnis-dev/issues/232) |
| [WP Migrate](https://plugins.trac.wordpress.org/browser/wp-migrate-db/tags/2.7.12/class/Common/Sql/Table.php#L2095) | Source review of 2.7.12: discovery queries the unnumbered primary posts table before scanning numbered tables. Verify discovery separately from Pro subsite export. | [#232](https://github.com/sagnis/sagnis-dev/issues/232) |
| [Ultimate Multisite (WP Ultimo)](https://wordpress.org/plugins/ultimate-multisite/) | Source review: the bundled MU Migration exporter constructs `$wpdb->base_prefix . $blog_id . '_'`, and its table manager searches the same unpadded form. Site duplication paths use `get_blog_prefix()`, so the affected scope is export/table enumeration rather than the whole plugin. | [#234](https://github.com/sagnis/sagnis-dev/issues/234) |
| [WP Staging](https://wordpress.org/plugins/wp-staging/) | Source review: most site-table paths use `get_blog_prefix()`, but clone recognition and restore logic also parse or synthesize table names directly. Verify network clone and restore with padded prefixes. | [#234](https://github.com/sagnis/sagnis-dev/issues/234) |
| [WPvivid Backup & Migration](https://wordpress.org/plugins/wpvivid-backuprestore/) | Source review: backup and restore paths mix `get_blog_prefix()` with raw prefix comparisons in staging and table classification. Verify network backup, subsite restore, and staging copy before calling it compatible. | [#234](https://github.com/sagnis/sagnis-dev/issues/234) |
| [WP Security Audit Log](https://wordpress.org/plugins/wp-security-audit-log/) | Source review: a legacy multisite options migration constructs an old options table from `$wpdb->prefix . $main_network_id . '_options'` rather than resolving the site prefix. This is a narrow migration path and needs reproduction. | [#234](https://github.com/sagnis/sagnis-dev/issues/234) |

## B. Explicit Multisite restrictions

These are upstream support statements, reviewed in December 2026. They apply
to stock WordPress as well as Sagnis; unsupported does not necessarily mean
the plugin refuses to run.

| Plugin or edition | Upstream policy |
| --- | --- |
| [BeyondSEO](https://wordpress.org/plugins/beyondseo/#faq) | Single-site only; Multisite support is planned. |
| [Content Pilot](https://wordpress.org/plugins/wp-content-pilot/#faq) | Does not support Multisite. |
| [Duplicator Lite](https://wordpress.org/plugins/duplicator/#faq) | The free edition does not support Multisite networks. Duplicator Pro adds Multisite backup and migration support. |
| [MainWP](https://docs.mainwp.com/advanced/miscellaneous/mainwp-and-wordpress-multisite-compatibility-test) | No official Multisite support. Some features can work when individual subsites are connected to the Dashboard. |
| [WPGlobus](https://wordpress.org/plugins/wpglobus/#description) | Multisite is not tested or officially supported. |
| [WXD Backup Lite](https://wordpress.org/plugins/wxd-backup-lite/#faq) | Single-site only; the plugin remains inactive on Multisite. |

Some plugins support Multisite with narrower limits. [Site Kit by Google](https://sitekit.withgoogle.com/documentation/troubleshooting/known-limitations/#wordpress-setups)
supports per-site activation, not network-wide use. [Jetpack](https://jetpack.com/support/multisite/#unsupported-features)
supports Multisite, but VaultPress Backup, Scan, and its Web Application
Firewall do not. Keep these limits scoped to the affected feature or mode.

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
