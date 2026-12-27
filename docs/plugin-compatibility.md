# Plugin and drop-in compatibility

This list tracks known Sagnis compatibility issues and documented WordPress
Multisite restrictions. It is not a list of tested or certified plugins.
An unlisted plugin may still need testing.

## A. Sagnis compatibility issues

The initial entries concern the padded table layout proposed in
[#223](https://github.com/sagnis/sagnis-dev/issues/223) for fresh Sagnis Multisite
installs. Existing WordPress-layout databases keep their original table names.
The entries below are source findings; live backend verification is pending.

| Plugin or drop-in | Affected configuration and finding | Tracking |
| --- | --- | --- |
| [W3 Total Cache](https://github.com/BoldGrid/w3-total-cache/blob/master/lib/Db/mssql.php) | The optional legacy MSSQL driver implements its own `get_blog_prefix()` and bypasses the Sagnis hook. The standard driver passed prefix checks without a live database. | [#229](https://github.com/sagnis/sagnis-dev/issues/229) |
| [WP DB Driver](https://github.com/markoheijnen/wp-db-driver/blob/master/inc/db-driver.php#L895) | The replacement database class overrides `get_blog_prefix()` and bypasses the hook. The legacy drop-in still needs a boot check on the target WordPress and PHP versions. | [#228](https://github.com/sagnis/sagnis-dev/issues/228#issuecomment-8132335929) |
| [SharDB](https://github.com/rrennick/SharDB/blob/master/db.php) | Its routing code hashes the digits from the table name as written, so `2` and `00002` select different shards. Table creation, migration, and routing need to agree on the site ID. | [#228](https://github.com/sagnis/sagnis-dev/issues/228#issuecomment-8132143750) |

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
