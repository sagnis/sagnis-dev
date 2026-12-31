<?php
/**
 * Issue #263 tests: sagnis.plugin_activation.disable_single_on_network filter.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
define( 'WPMU_PLUGIN_DIR', ABSPATH . 'wp-content/mu-plugins' );
require ABSPATH . 'wp-includes/plugin.php';

$GLOBALS['wp_plugin_paths']           = array();
$GLOBALS['t263_multisite']            = true;
$GLOBALS['t263_site_options']         = array();
$GLOBALS['t263_blog_options']         = array();
$GLOBALS['t263_current_blog']         = 1;
$GLOBALS['t263_sites']                = array( 1, 2, 3 );
$GLOBALS['t263_scheduled']            = array();
$GLOBALS['t263_cleared']              = array();
$GLOBALS['t263_uuid_seq']             = 0;
$GLOBALS['t263_filter_mode']          = 'default'; // 'default' | 'false_for_demo' | 'false_all'

function is_multisite() {
	return $GLOBALS['t263_multisite'];
}
function wp_normalize_path( $path ) {
	return str_replace( '\\', '/', $path );
}
function wp_generate_uuid4() {
	++$GLOBALS['t263_uuid_seq'];
	return 't263-token-' . $GLOBALS['t263_uuid_seq'];
}
function get_site_option( $option, $default = false ) {
	return array_key_exists( $option, $GLOBALS['t263_site_options'] ) ? $GLOBALS['t263_site_options'][ $option ] : $default;
}
function update_site_option( $option, $value, $autoload = null ) {
	unset( $autoload );
	$GLOBALS['t263_site_options'][ $option ] = $value;
	return true;
}
function add_site_option( $option, $value, $autoload = null ) {
	unset( $autoload );
	if ( array_key_exists( $option, $GLOBALS['t263_site_options'] ) ) {
		return false;
	}
	$GLOBALS['t263_site_options'][ $option ] = $value;
	return true;
}
function delete_site_option( $option ) {
	unset( $GLOBALS['t263_site_options'][ $option ] );
	return true;
}
function get_option( $option, $default = false ) {
	$value = $GLOBALS['t263_blog_options'][ $GLOBALS['t263_current_blog'] ][ $option ] ?? $default;
	return apply_filters( "option_{$option}", $value, $option );
}
function update_option( $option, $value, $autoload = null ) {
	unset( $autoload );
	$current = $GLOBALS['t263_blog_options'][ $GLOBALS['t263_current_blog'] ][ $option ] ?? false;
	$current = apply_filters( "option_{$option}", $current, $option );
	if ( $current === $value ) {
		return false;
	}
	$GLOBALS['t263_blog_options'][ $GLOBALS['t263_current_blog'] ][ $option ] = $value;
	return true;
}
function get_sites( $args = array() ) {
	$offset = isset( $args['offset'] ) ? (int) $args['offset'] : 0;
	$number = isset( $args['number'] ) ? (int) $args['number'] : count( $GLOBALS['t263_sites'] );
	return array_slice( $GLOBALS['t263_sites'], $offset, $number );
}
function switch_to_blog( $site_id ) {
	$GLOBALS['t263_prev_stack'][] = $GLOBALS['t263_current_blog'];
	$GLOBALS['t263_current_blog'] = $site_id;
}
function restore_current_blog() {
	$prev = array_pop( $GLOBALS['t263_prev_stack'] );
	$GLOBALS['t263_current_blog'] = null !== $prev ? $prev : 1;
}
function wp_next_scheduled( $hook, $args = array() ) {
	foreach ( $GLOBALS['t263_scheduled'] as $event ) {
		if ( $event['hook'] === $hook && $event['args'] === $args ) {
			return $event['time'];
		}
	}
	return false;
}
function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
	$GLOBALS['t263_scheduled'][] = array( 'time' => $timestamp, 'hook' => $hook, 'args' => $args );
	return true;
}
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$GLOBALS['t263_cleared'][] = array( 'hook' => $hook, 'args' => $args );
	$before = count( $GLOBALS['t263_scheduled'] );
	$GLOBALS['t263_scheduled'] = array_values(
		array_filter(
			$GLOBALS['t263_scheduled'],
			static function ( $e ) use ( $hook, $args ) {
				return ! ( $e['hook'] === $hook && $e['args'] === $args );
			}
		)
	);
	return $before - count( $GLOBALS['t263_scheduled'] );
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}

add_filter(
	'sagnis.plugin_activation.disable_single_on_network',
	static function ( $enabled, $plugin_basename, $network_wide ) {
		$mode = $GLOBALS['t263_filter_mode'];
		if ( 'default' === $mode ) {
			return $enabled;
		}
		if ( 'false_for_demo' === $mode && 'demo/demo.php' === $plugin_basename ) {
			$GLOBALS['t263_last_filter_args'] = array( $enabled, $plugin_basename, $network_wide );
			return false;
		}
		if ( 'false_all' === $mode ) {
			return false;
		}
		return $enabled;
	},
	10,
	3
);

require ABSPATH . 'wp-includes/sagnis/plugin-activation-policy.php';

$assertions = 0;
$check      = static function ( $condition, $message ) use ( &$assertions ) {
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
};

function reset_t263( $multisite = true ) {
	$GLOBALS['t263_multisite']   = $multisite;
	$GLOBALS['t263_site_options'] = array();
	$GLOBALS['t263_blog_options'] = array(
		1 => array( 'active_plugins' => array( 'demo/demo.php', 'keep/keep.php' ) ),
		2 => array( 'active_plugins' => array( 'demo/demo.php' ) ),
		3 => array( 'active_plugins' => array( 'other/o.php' ) ),
	);
	$GLOBALS['t263_current_blog'] = 1;
	$GLOBALS['t263_prev_stack']   = array();
	$GLOBALS['t263_scheduled']    = array();
	$GLOBALS['t263_cleared']      = array();
	$GLOBALS['t263_filter_mode']  = 'default';
	$GLOBALS['t263_last_filter_args'] = null;
}

// 1. Default-enabled network activation: marker, hiding, schedule, cleanup.
reset_t263();
do_action( 'activated_plugin', 'demo/demo.php', true );
$s = sagnis_plugin_activation_policy_cached_state();
$check( isset( $s['demo/demo.php']['token'] ) && 1 === count( $GLOBALS['t263_scheduled'] ), '1a. Default network activation creates marker and schedules cleanup' );
$check( ! in_array( 'demo/demo.php', get_option( 'active_plugins' ), true ) && in_array( 'keep/keep.php', get_option( 'active_plugins' ), true ), '1b. Default policy hides stale plugin from active_plugins on site 1' );
$tok1 = $s['demo/demo.php']['token'];
sagnis_plugin_activation_policy_cleanup( 'demo/demo.php', $tok1 );
sagnis_plugin_activation_policy_cleanup( 'demo/demo.php', $tok1 );
$check( ! in_array( 'demo/demo.php', $GLOBALS['t263_blog_options'][1]['active_plugins'], true ) && ! in_array( 'demo/demo.php', $GLOBALS['t263_blog_options'][2]['active_plugins'], true ) && array() === sagnis_plugin_activation_policy_cached_state(), '1c. Default cleanup removes plugin from every site and clears state' );

// 2. Filter false before network activation: no marker, no schedule, visible.
reset_t263();
$GLOBALS['t263_filter_mode'] = 'false_for_demo';
do_action( 'activated_plugin', 'demo/demo.php', true );
$check( array() === sagnis_plugin_activation_policy_cached_state() && 0 === count( $GLOBALS['t263_scheduled'] ), '2a. Opt-out prevents marker and cleanup scheduling' );
$check( in_array( 'demo/demo.php', get_option( 'active_plugins' ), true ), '2b. Opt-out keeps site-level activation visible in active_plugins' );
$check( isset( $GLOBALS['t263_last_filter_args'] ) && true === $GLOBALS['t263_last_filter_args'][0] && 'demo/demo.php' === $GLOBALS['t263_last_filter_args'][1] && true === $GLOBALS['t263_last_filter_args'][2], '2c. Filter receives (true default, normalized plugin basename, network_wide true)' );
// Filter args with relative path input also normalize to basename:
reset_t263();
$GLOBALS['t263_filter_mode'] = 'false_for_demo';
do_action( 'activated_plugin', WP_PLUGIN_DIR . '/demo/demo.php', true );
$check( 'demo/demo.php' === $GLOBALS['t263_last_filter_args'][1] && array() === sagnis_plugin_activation_policy_cached_state(), '2d. Plugin basename is normalized before passing to filter' );

// 3. Mid-flight disablement: marker exists, then filter returns false.
reset_t263();
do_action( 'activated_plugin', 'demo/demo.php', true );
$s = sagnis_plugin_activation_policy_cached_state();
$old_token = $s['demo/demo.php']['token'];
// Seed a policy lock to verify orphaned lock cleanup when no jobs remain.
$GLOBALS['t263_site_options'][ SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK ] = array( 'expires' => time() + 100 );
$GLOBALS['t263_filter_mode'] = 'false_for_demo';
$visible = get_option( 'active_plugins' );
$after_status = sagnis_plugin_activation_policy_cached_state();
$check( in_array( 'demo/demo.php', $visible, true ), '3a. Disabling after marker exists removes runtime hiding immediately' );
$check( array() === $after_status && ! isset( $GLOBALS['t263_site_options'][ SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK ] ), '3b. Disabling cancels pending marker and removes orphaned policy lock' );
$check( in_array( array( 'hook' => SAGNIS_PLUGIN_ACTIVATION_POLICY_CRON, 'args' => array( 'demo/demo.php', $old_token ) ), $GLOBALS['t263_cleared'], true ) && 0 === count( $GLOBALS['t263_scheduled'] ), '3c. Disabling clears scheduled cleanup event for old token' );
// Cleanup invoked for old token must not touch per-site options.
sagnis_plugin_activation_policy_cleanup( 'demo/demo.php', $old_token );
$check( in_array( 'demo/demo.php', $GLOBALS['t263_blog_options'][2]['active_plugins'], true ), '3d. Cancelled cleanup never deletes per-site active_plugins entries' );
// Direct cleanup when disabled (even if marker manually re-seeded) must not touch per-site options:
$GLOBALS['t263_site_options'][ SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION ] = array( 'demo/demo.php' => array( 'token' => 'manual-tok', 'offset' => 0, 'status' => 'pending', 'processed' => 0 ) );
sagnis_plugin_activation_policy_cleanup( 'demo/demo.php', 'manual-tok' );
$check( array() === sagnis_plugin_activation_policy_cached_state() && in_array( 'demo/demo.php', $GLOBALS['t263_blog_options'][2]['active_plugins'], true ), '3e. Cleanup called while filter disabled cancels state without modifying site options' );

// 4. Single-site activation untouched.
reset_t263( false );
$GLOBALS['t263_filter_mode'] = 'false_all';
do_action( 'activated_plugin', 'demo/demo.php', true );
$check( array() === sagnis_plugin_activation_policy_cached_state() && 0 === count( $GLOBALS['t263_scheduled'] ), '4. Single-site activation never creates policy state regardless of filter' );

// 5. Non-network Multisite activation untouched.
reset_t263( true );
do_action( 'activated_plugin', 'demo/demo.php', false );
$check( array() === sagnis_plugin_activation_policy_cached_state() && 0 === count( $GLOBALS['t263_scheduled'] ) && in_array( 'demo/demo.php', $GLOBALS['t263_blog_options'][1]['active_plugins'], true ), '5. Non-network Multisite activation creates no policy state and preserves native site activation' );

// 6. Re-enable after cancel does not recreate generation; new activation creates new generation token.
reset_t263();
do_action( 'activated_plugin', 'demo/demo.php', true );
$old_gen_token = sagnis_plugin_activation_policy_cached_state()['demo/demo.php']['token'];
$GLOBALS['t263_filter_mode'] = 'false_for_demo';
get_option( 'active_plugins' ); // triggers cancel
$GLOBALS['t263_filter_mode'] = 'default';
$check( array() === sagnis_plugin_activation_policy_cached_state() && in_array( 'demo/demo.php', get_option( 'active_plugins' ), true ), '6a. Re-enabling after cancel does not recreate generation state or hiding' );
$check( 0 === count( $GLOBALS['t263_scheduled'] ), '6b. Re-enabling after cancel schedules no cleanup job' );
$GLOBALS['t263_filter_mode'] = 'default';
do_action( 'activated_plugin', 'demo/demo.php', true );
$new_state = sagnis_plugin_activation_policy_cached_state();
$new_token = $new_state['demo/demo.php']['token'] ?? '';
$check( '' !== $new_token && $new_token !== $old_gen_token && 1 === count( $GLOBALS['t263_scheduled'] ), '6c. New network activation after cancel creates a fresh generation token and schedule' );

// 7. repair() does not schedule disabled jobs.
reset_t263();
do_action( 'activated_plugin', 'demo/demo.php', true );
$GLOBALS['t263_scheduled'] = array();
$GLOBALS['t263_filter_mode'] = 'false_for_demo';
$repair_n = sagnis_plugin_activation_policy_repair();
$check( 0 === $repair_n && array() === sagnis_plugin_activation_policy_cached_state() && 0 === count( $GLOBALS['t263_scheduled'] ), '7. repair() cancels disabled pending jobs without scheduling them' );

printf( "Sagnis issue #263 activation policy filter tests passed (%d assertions).\n", $assertions );
