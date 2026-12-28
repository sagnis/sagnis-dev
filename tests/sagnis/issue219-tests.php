<?php
/**
 * Standalone tests for the Sagnis Multisite plugin activation policy.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
require ABSPATH . 'wp-includes/plugin.php';

$GLOBALS['wp_plugin_paths']          = array();
$GLOBALS['issue219_multisite']     = true;
$GLOBALS['issue219_site_options']  = array();
$GLOBALS['issue219_blog_options']  = array(
	1 => array( 'active_plugins' => array( 'demo/demo.php', 'keep/keep.php' ) ),
	2 => array( 'active_plugins' => array( 'demo/demo.php' ) ),
);
$GLOBALS['issue219_current_blog']  = 1;
$GLOBALS['issue219_sites']         = array( 1, 2 );
$GLOBALS['issue219_scheduled']     = array();

function is_multisite() {
	return $GLOBALS['issue219_multisite'];
}
function wp_normalize_path( $path ) {
	return str_replace( '\\', '/', $path );
}
function wp_generate_uuid4() {
	return 'issue219-token';
}
function get_site_option( $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['issue219_site_options'] ) ? $GLOBALS['issue219_site_options'][ $option ] : $default;
}
function update_site_option( $option, $value, $autoload = null ) {
	unset( $autoload );
	$GLOBALS['issue219_site_options'][ $option ] = $value;
	return true;
}
function add_site_option( $option, $value, $autoload = null ) {
	unset( $autoload );
	if ( array_key_exists( $option, $GLOBALS['issue219_site_options'] ) ) {
		return false;
	}
	$GLOBALS['issue219_site_options'][ $option ] = $value;
	return true;
}
function delete_site_option( $option ) {
	unset( $GLOBALS['issue219_site_options'][ $option ] );
	return true;
}
function get_option( $option, $default = false ) {
	$value = $GLOBALS['issue219_blog_options'][ $GLOBALS['issue219_current_blog'] ][ $option ] ?? $default;
	return apply_filters( "option_{$option}", $value, $option );
}
function update_option( $option, $value, $autoload = null ) {
	unset( $autoload );
	$current = $GLOBALS['issue219_blog_options'][ $GLOBALS['issue219_current_blog'] ][ $option ] ?? false;
	$current = apply_filters( "option_{$option}", $current, $option );
	if ( $current === $value ) {
		return false;
	}
	$GLOBALS['issue219_blog_options'][ $GLOBALS['issue219_current_blog'] ][ $option ] = $value;
	return true;
}
function get_sites( $args = array() ) {
	$offset = isset( $args['offset'] ) ? (int) $args['offset'] : 0;
	$number = isset( $args['number'] ) ? (int) $args['number'] : count( $GLOBALS['issue219_sites'] );
	return array_slice( $GLOBALS['issue219_sites'], $offset, $number );
}
function switch_to_blog( $site_id ) {
	$GLOBALS['issue219_previous_blog'] = $GLOBALS['issue219_current_blog'];
	$GLOBALS['issue219_current_blog'] = $site_id;
}
function restore_current_blog() {
	$GLOBALS['issue219_current_blog'] = $GLOBALS['issue219_previous_blog'];
}
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['issue219_scheduled'] as $event ) {
		if ( $event['hook'] === $hook && $event['args'] === $args ) {
			return $event['time'];
		}
	}
	return false;
}
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['issue219_scheduled'][] = array(
		'time' => $timestamp,
		'hook' => $hook,
		'args' => $args,
	);
	return true;
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}

require ABSPATH . 'wp-includes/sagnis/plugin-activation-policy.php';

do_action( 'activated_plugin', 'demo/demo.php', true );
$state = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION );
if ( empty( $state['demo/demo.php']['token'] ) || empty( $GLOBALS['issue219_scheduled'] ) ) {
	fwrite( STDERR, "FAIL: network activation did not create policy state and a cleanup event.\n" );
	exit( 1 );
}

$filtered = get_option( 'active_plugins' );
if ( in_array( 'demo/demo.php', $filtered, true ) ) {
	fwrite( STDERR, "FAIL: pending policy did not hide the stale site-level activation.\n" );
	exit( 1 );
}

do_action( 'deactivated_plugin', 'demo/demo.php', true );
$filtered = get_option( 'active_plugins' );
if ( in_array( 'demo/demo.php', $filtered, true ) ) {
	fwrite( STDERR, "FAIL: pending policy did not survive network deactivation.\n" );
	exit( 1 );
}

$repair_count = sagnis_plugin_activation_policy_repair( 'demo/demo.php' );
if ( 1 !== $repair_count ) {
	fwrite( STDERR, "FAIL: repair did not reschedule the pending cleanup.\n" );
	exit( 1 );
}

$token = $state['demo/demo.php']['token'];
sagnis_plugin_activation_policy_cleanup( 'demo/demo.php', $token );
sagnis_plugin_activation_policy_cleanup( 'demo/demo.php', $token );
if ( in_array( 'demo/demo.php', $GLOBALS['issue219_blog_options'][1]['active_plugins'], true ) || in_array( 'demo/demo.php', $GLOBALS['issue219_blog_options'][2]['active_plugins'], true ) ) {
	fwrite( STDERR, "FAIL: cleanup did not remove the plugin from every site.\n" );
	exit( 1 );
}
if ( get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, array() ) ) {
	fwrite( STDERR, "FAIL: completed cleanup left policy state behind.\n" );
	exit( 1 );
}

echo "Sagnis issue #219 tests passed (7 assertions).\n";
