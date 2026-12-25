<?php
/**
 * Standalone tests for Alpha 5 default behavior hardening.
 *
 * Run with: php tests/sagnis/alpha5-defaults-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['tests_run']      = 0;
$GLOBALS['stored_options'] = array();
$GLOBALS['site_options']   = array();

require ABSPATH . 'wp-includes/plugin.php';

function alpha5_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

function __return_true() {
	return true;
}

function get_option( $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['stored_options'] ) ? $GLOBALS['stored_options'][ $option ] : $default;
}

function update_option( $option, $value ) {
	$GLOBALS['stored_options'][ $option ] = $value;
	return true;
}

function get_site_option( $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $option ] : $default;
}

function update_site_option( $option, $value ) {
	$GLOBALS['site_options'][ $option ] = $value;
	return true;
}

function is_multisite() {
	return false;
}

function flush_rewrite_rules( $hard = true ) {
	unset( $hard );
	$GLOBALS['rewrite_flushes'] = ( $GLOBALS['rewrite_flushes'] ?? 0 ) + 1;
}

require ABSPATH . 'wp-includes/sagnis/defaults.php';

alpha5_assert( false === apply_filters( 'enable_post_by_email_configuration', true ), 'Post via Email configuration is disabled by default.' );
alpha5_assert( false === apply_filters( 'enable_update_services_configuration', true ), 'Update Services configuration is disabled by default.' );
alpha5_assert( '' === apply_filters( 'option_ping_sites', 'https://rpc.pingomatic.com/' ), 'Stored ping services are suppressed by default.' );
alpha5_assert( 'closed' === apply_filters( 'default_option_default_comment_status', 'open', 'default_comment_status' ), 'New comments default to closed.' );
alpha5_assert( 'closed' === apply_filters( 'default_option_default_ping_status', 'open', 'default_ping_status' ), 'New pingbacks default to closed.' );
alpha5_assert( 0 === apply_filters( 'default_option_default_pingback_flag', 1, 'default_pingback_flag' ), 'Pingbacks are disabled by default.' );
alpha5_assert( 0 === apply_filters( 'default_option_use_trackback', 1, 'use_trackback' ), 'Trackbacks are disabled by default.' );
alpha5_assert( false === apply_filters( 'wp_enable_random_content_redirect', true ), 'Random content redirects are disabled by default.' );

do_action( 'wp_install', 1 );
alpha5_assert( 'closed' === get_option( 'default_comment_status' ) && 'closed' === get_option( 'default_ping_status' ), 'Fresh-install discussion options are persisted as closed.' );
alpha5_assert( 0 === get_option( 'default_pingback_flag' ) && 0 === get_option( 'use_trackback' ), 'Fresh-install pingback and trackback options are persisted as disabled.' );

do_action( 'init' );
do_action( 'init' );
alpha5_assert( 1 === $GLOBALS['rewrite_flushes'], 'Random rewrite rules are flushed only once.' );

add_filter( 'sagnis.post_by_email_enabled', '__return_true', 20 );
add_filter( 'sagnis.update_services_enabled', '__return_true', 20 );
add_filter( 'sagnis.random_content_redirect_enabled', '__return_true', 20 );
alpha5_assert( true === apply_filters( 'enable_post_by_email_configuration', true ), 'Post via Email can be explicitly re-enabled.' );
alpha5_assert( true === apply_filters( 'enable_update_services_configuration', true ), 'Update Services can be explicitly re-enabled.' );
alpha5_assert( 'https://rpc.pingomatic.com/' === apply_filters( 'option_ping_sites', 'https://rpc.pingomatic.com/' ), 'Explicit Update Services opt-in restores ping services.' );
alpha5_assert( true === apply_filters( 'wp_enable_random_content_redirect', true ), 'Random redirects can be explicitly re-enabled.' );

echo 'Sagnis Alpha 5 defaults tests passed (' . $GLOBALS['tests_run'] . " assertions).\n";
