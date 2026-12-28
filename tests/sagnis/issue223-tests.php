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

sagnis_register_site_table_prefix( 5 );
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
sagnis_register_site_table_prefix( 7 );
$equals( 'test_0000002_', $wpdb->get_blog_prefix( 2 ) );

printf( "Sagnis issue #223 site table layout tests passed (%d assertions).\n", $assertions );
