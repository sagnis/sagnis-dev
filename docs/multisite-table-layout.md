# Multisite table layout

Fresh Sagnis multisite installations use the site's numeric blog ID, padded to
at least five digits, in every site-scoped table name. For example, with a
`wp_` base prefix, sites 1 and 2 use `wp_00001_posts` and `wp_00002_posts`.
Shared tables such as `wp_users`, `wp_usermeta`, `wp_blogs`, and `wp_sitemeta`
keep their existing names. Existing WordPress and Sagnis databases retain
their original layout, including for newly added sites.

To choose a different minimum width, register `sagnis.site_table_width` before
running the installer. For example, add this before `wp-settings.php` is
loaded in `wp-config.php`:

```php
$GLOBALS['wp_filter']['sagnis.site_table_width'][10][] = array(
	'function'      => static function () {
		return 7;
	},
	'accepted_args' => 1,
);
```

The installer validates the width against the base prefix and the database
identifier limit. Site IDs longer than the width aren't truncated. This filter
doesn't change the layout of an existing database or rename any tables.

Back up and restore the database and `wp-config.php` together. The saved
`SAGNIS_SITE_TABLE_WIDTH` config value must agree with the database, including
if you recreate the file. Sagnis also records the width in shared network
metadata for bootstrap when no multisite configuration has been generated.
Do not delete that metadata or change the saved width on a running network.

Plugins and database drop-ins should use `$wpdb->posts`, `$wpdb->prefix`, or
`$wpdb->get_blog_prefix( $site_id )` for site tables and `$wpdb->base_prefix`
for shared tables. Audit imports, backups and custom routing rules for
hardcoded table names or a special case that expects site 1 to be unnumbered.
