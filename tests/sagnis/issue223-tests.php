<?php
/**
 * Site table naming regression checks without a database connection.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'MULTISITE', true );
define( 'CUSTOM_USER_TABLE', 'shared_accounts' );
define( 'CUSTOM_USER_META_TABLE', 'shared_account_meta' );

function is_multisite() {
	return true;
}

require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wpdb.php';
require ABSPATH . 'wp-includes/sagnis/installer.php';

$wpdb = ( new ReflectionClass( wpdb::class ) )->newInstanceWithoutConstructor();
$wpdb->set_prefix( 'test_' );

$assertions = 0;
$equals     = static function ( $expected, $actual ) use ( &$assertions ) {
	++$assertions;
	if ( $expected !== $actual ) {
		fwrite( STDERR, 'Expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . "\n" );
		exit( 1 );
	}
};

$equals( 'test_', $wpdb->get_blog_prefix( 0 ) );
$equals( 'test_', $wpdb->get_blog_prefix( 1 ) );
$equals( 'test_2_', $wpdb->get_blog_prefix( 2 ) );

sagnis_site_table_register_prefix( 5 );
$equals( 'test_', $wpdb->get_blog_prefix( 0 ) );
$equals( 'test_00001_', $wpdb->get_blog_prefix( 1 ) );
$equals( 'test_00002_', $wpdb->get_blog_prefix( 2 ) );
$equals( 'test_100000_', $wpdb->get_blog_prefix( 100000 ) );
$wpdb->set_blog_id( 1 );
$equals( 'test_00001_posts', $wpdb->posts );
$wpdb->set_blog_id( 2 );
$equals( 'test_00002_options', $wpdb->options );
$equals( 'test_blogs', $wpdb->blogs );
$equals( 'test_sitemeta', $wpdb->sitemeta );
$equals( 'shared_accounts', $wpdb->users );
$equals( 'shared_account_meta', $wpdb->usermeta );

remove_all_filters( 'wpdb_blog_prefix' );
sagnis_site_table_register_prefix( 7 );
$equals( 'test_0000002_', $wpdb->get_blog_prefix( 2 ) );

// Installer/network activation contracts that regressions previously broke silently.
$ok = static function ( $condition, $label ) use ( &$assertions ) {
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Failed contract: {$label}\n" );
		exit( 1 );
	}
};

$installer_src = (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/installer.php' ) . "\n" . (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/ms-layout.php' );
$ok( false !== strpos( $installer_src, 'wp-admin/includes/schema.php' ), 'installer loads schema.php where install_network/populate_network live' );
$ok( false !== strpos( $installer_src, "in_array( 'siteid_exists', \$network->get_error_codes(), true )" ), 'network activation tolerates siteid_exists from concurrent workers' );
$ok( substr_count( $installer_src, 'wp_roles()->for_site( 1 );' ) >= 2, 'roles object rebinds to the padded prefix after layout and after network activation' );
$ok( false !== strpos( $installer_src, '( defined( \'SHORTINIT\' ) && SHORTINIT )' ), 'early bootstrap constants skip SHORTINIT probes' );
$ok( false !== strpos( $installer_src, '( defined( \'WP_INSTALLING\' ) && WP_INSTALLING )' ), 'early bootstrap constants skip WP_INSTALLING probes' );

preg_match( '/function sagnis_multisite_bootstrap_constants\(\).*?\n\}/s', $installer_src, $bootstrap_match );
$bootstrap_fn = isset( $bootstrap_match[0] ) ? (string) $bootstrap_match[0] : '';
$ok( false === strpos( $bootstrap_fn, 'sagnis_initialize_multisite_on_install' ), 'early bootstrap constants never populate a network mid-wp-settings' );
$ok( false !== strpos( $bootstrap_fn, '$wpdb->suppress_errors( true )' ), 'early bootstrap reads the marker with SQL errors suppressed' );

$pr_script_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/tools/sagnis/playground-pr.sh' );
$ok( false !== strpos( $pr_script_src, '--mount-dir-before-install' ), 'playground-pr.sh mounts Sagnis before install via mount-dir-before-install' );
$ok( false !== strpos( $pr_script_src, '/wp-admin/install.php?step=2' ), 'playground-pr.sh default mode installs via HTTP wp-admin/install.php instead of auto-mount internal installer' );
$ok( false !== strpos( $installer_src, "update_option( 'home', untrailingslashit( WP_HOME ) )" ) && false !== strpos( $installer_src, "update_option( 'siteurl', untrailingslashit( WP_SITEURL ) )" ), 'network activation syncs home/siteurl options to WP_HOME/WP_SITEURL constants for Multisite Playground' );
$ok( false !== strpos( $installer_src, "add_filter( 'pre_option_home', 'sagnis_multisite_constant_home_option', 1 )" ) && false !== strpos( $installer_src, "add_filter( 'pre_option_siteurl', 'sagnis_multisite_constant_siteurl_option', 1 )" ), 'Multisite home/siteurl pre_option filters honor WP_HOME/WP_SITEURL on HTTP requests' );
$equals( false, sagnis_multisite_constant_home_option( false ), 'Multisite home filter returns pre value when WP_HOME undefined or single-site' );

printf( "Sagnis issue #223 site table layout tests passed (%d assertions).\n", $assertions );
