<?php
/**
 * Early Sagnis Multisite table layout and constant restoration.
 *
 * Loaded from wp-settings.php by patches/core/0001-load-sagnis-bootstrap.patch
 * immediately after wp_set_wpdb_vars() (so $wpdb->base_prefix is initialized)
 * and before wp_start_object_cache() (so WP_Object_Cache and any object-cache
 * drop-in initialize with is_multisite() accurate). Also required from
 * installer.php for unit tests and code paths loading installer.php directly.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the naming policy for an installation's persisted table layout.
 *
 * This callback also handles site 1 during the initial, single-site phase of
 * the installer. Site ID zero remains reserved for early bootstrap.
 *
 * @param int $width Minimum width of a site ID in a table prefix.
 */
function sagnis_site_table_register_prefix( $width ) {
	add_filter(
		'wpdb_blog_prefix',
		static function ( $prefix, $site_id, $base_prefix ) use ( $width ) {
			if ( $site_id < 1 ) {
				return $prefix;
			}

			return $base_prefix . str_pad( (string) $site_id, $width, '0', STR_PAD_LEFT ) . '_';
		},
		10,
		3
	);
}

/**
 * Reads the layout before touching any site-scoped table.
 *
 * The network metadata is also available on hosts such as Playground where
 * the installer may not be able to persist its generated config file.
 *
 * @return int Minimum width, or zero for the legacy layout.
 */
function sagnis_get_site_table_width() {
	global $wpdb;

	if ( defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ) {
		return (int) SAGNIS_SITE_TABLE_WIDTH;
	}

	if ( ! isset( $wpdb ) || defined( 'MULTISITE' ) ) {
		return 0;
	}

	$sitemeta = $wpdb->base_prefix . 'sitemeta';
	$suppress = $wpdb->suppress_errors();
	$width    = $wpdb->get_var(
		$wpdb->prepare(
			'SELECT meta_value FROM %i WHERE site_id = 1 AND meta_key = %s ORDER BY meta_id LIMIT 1',
			$sitemeta,
			'sagnis_site_table_width'
		)
	);
	$wpdb->suppress_errors( $suppress );

	return (int) $width;
}

/**
 * Rebinds site 1 before Core writes or reads its site-scoped tables.
 */
function sagnis_site_table_bind_primary_tables() {
	global $wpdb, $blog_id;

	$blog_id = 1;
	$wpdb->set_blog_id( $blog_id );
}

/**
 * Assigns network table names when Core started the request in single-site mode.
 */
function sagnis_site_table_bind_network_tables() {
	global $wpdb;

	foreach ( $wpdb->tables( 'ms_global' ) as $table => $prefixed_table ) {
		$wpdb->$table = $prefixed_table;
	}
}

/**
 * Restores multisite constants for a freshly-created Sagnis network.
 *
 * Playground keeps wp-config.php in its virtual filesystem, so a generated
 * config file is not necessarily visible through the mounted package. The
 * database marker lets the early Sagnis bootstrap restore the same constants
 * before wp-settings.php enters its multisite initialization branch.
 */
function sagnis_multisite_bootstrap_constants() {
	global $wpdb;

	if (
		defined( 'MULTISITE' )
		|| ( defined( 'SHORTINIT' ) && SHORTINIT )
		|| ( defined( 'WP_INSTALLING' ) && WP_INSTALLING )
		|| ! isset( $wpdb )
		|| ! method_exists( $wpdb, 'suppress_errors' )
	) {
		return;
	}

	// Network population is deliberately left to post-load hooks (install or
	// init) where $wp_rewrite and core classes are initialized. Early bootstrap
	// only restores constants for a network that is already recorded. Read the
	// marker silently so an unready options table never prints SQL errors during
	// Playground's boot-time database connection checks.
	$suppress = $wpdb->suppress_errors( true );
	$raw      = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT option_value FROM $wpdb->options WHERE option_name = %s LIMIT 1",
			'sagnis_multisite_network'
		)
	);
	$last_error = $wpdb->last_error;
	$wpdb->suppress_errors( $suppress );
	if ( $last_error ) {
		return;
	}
	$network = $raw ? maybe_unserialize( $raw ) : false;
	if ( ! is_array( $network ) || empty( $network['domain'] ) || empty( $network['path'] ) ) {
		return;
	}

	sagnis_site_table_bind_network_tables();
	define( 'WP_ALLOW_MULTISITE', true );
	define( 'MULTISITE', true );
	define( 'SUBDOMAIN_INSTALL', false );
	define( 'DOMAIN_CURRENT_SITE', $network['domain'] );
	define( 'PATH_CURRENT_SITE', $network['path'] );
	define( 'SITE_ID_CURRENT_SITE', 1 );
	define( 'BLOG_ID_CURRENT_SITE', 1 );
}

$sagnis_had_multisite_at_ms_layout_start = defined( 'MULTISITE' ) && MULTISITE;

// This runs before wp-settings.php initializes its multisite branch.
if ( ( $sagnis_site_table_width = sagnis_get_site_table_width() ) > 0 ) {
	if ( ! defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ) {
		define( 'SAGNIS_SITE_TABLE_WIDTH', $sagnis_site_table_width );
	}
	sagnis_site_table_register_prefix( $sagnis_site_table_width );
	if ( ! is_multisite() ) {
		sagnis_site_table_bind_primary_tables();
	}
	sagnis_multisite_bootstrap_constants();
}
if ( function_exists( 'is_multisite' ) && ! is_multisite() ) {
	sagnis_multisite_bootstrap_constants();
}
unset( $sagnis_site_table_width );

// Some database drop-ins (e.g. LudicrousDB TCP cache calls) call wp_start_object_cache()
// during require_wp_db(), before MULTISITE is restored above. In that case the default
// non-persistent WP_Object_Cache was built with multisite=false and must be rebuilt so
// per-site cache key prefixes apply; wp-settings.php immediately runs wp_start_object_cache()
// afterwards, which registers global groups on the fresh instance.
if (
	! $sagnis_had_multisite_at_ms_layout_start
	&& defined( 'MULTISITE' ) && MULTISITE
	&& function_exists( 'wp_using_ext_object_cache' )
	&& ! wp_using_ext_object_cache()
	&& isset( $wp_object_cache )
	&& is_object( $wp_object_cache )
	&& get_class( $wp_object_cache ) === 'WP_Object_Cache'
	&& function_exists( 'wp_cache_init' )
) {
	wp_cache_init();
}
unset( $sagnis_had_multisite_at_ms_layout_start );
