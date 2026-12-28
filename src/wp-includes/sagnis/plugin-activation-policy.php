<?php
/**
 * Sagnis Multisite plugin activation-scope policy.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION', 'sagnis_plugin_activation_policy' );
define( 'SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK', 'sagnis_plugin_activation_policy_lock' );
define( 'SAGNIS_PLUGIN_ACTIVATION_POLICY_CRON', 'sagnis_plugin_activation_policy_cleanup' );
define( 'SAGNIS_PLUGIN_ACTIVATION_POLICY_BATCH', 50 );

function sagnis_plugin_activation_policy_activated( $plugin, $network_wide ) {
	if ( ! is_multisite() || ! $network_wide ) {
		return;
	}

	$plugin = plugin_basename( $plugin );
	$state  = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, array() );
	if ( ! is_array( $state ) ) {
		$state = array();
	}

	$state[ $plugin ] = array(
		'token'     => wp_generate_uuid4(),
		'offset'    => 0,
		'started'   => time(),
		'status'    => 'pending',
		'processed' => 0,
	);
	update_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, $state );

	sagnis_plugin_activation_policy_schedule( $plugin, $state[ $plugin ]['token'] );
}

function sagnis_plugin_activation_policy_filter_active_plugins( $plugins, $option = '' ) {
	unset( $option );

	if ( ! empty( $GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] ) ) {
		return $plugins;
	}

	if ( ! is_multisite() || ! is_array( $plugins ) ) {
		return $plugins;
	}

	$state = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, array() );
	if ( ! is_array( $state ) || empty( $state ) ) {
		return $plugins;
	}

	foreach ( array_keys( $state ) as $plugin ) {
		$key = array_search( $plugin, $plugins, true );
		if ( false !== $key ) {
			unset( $plugins[ $key ] );
		}
	}

	return array_values( $plugins );
}

function sagnis_plugin_activation_policy_schedule( $plugin, $token ) {
	if ( ! function_exists( 'wp_schedule_single_event' ) ) {
		return;
	}

	if ( false === wp_next_scheduled( SAGNIS_PLUGIN_ACTIVATION_POLICY_CRON, array( $plugin, $token ) ) ) {
		wp_schedule_single_event(
			time() + 5,
			SAGNIS_PLUGIN_ACTIVATION_POLICY_CRON,
			array( $plugin, $token )
		);
	}
}

function sagnis_plugin_activation_policy_cleanup( $plugin, $token ) {
	if ( ! is_multisite() ) {
		return;
	}

	$state = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, array() );
	if ( ! is_array( $state ) || empty( $state[ $plugin ] ) || $token !== $state[ $plugin ]['token'] ) {
		return;
	}

	$lock = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK, false );
	if ( is_array( $lock ) && ! empty( $lock['expires'] ) && $lock['expires'] > time() ) {
		sagnis_plugin_activation_policy_schedule( $plugin, $token );
		return;
	}
	if ( false !== $lock ) {
		delete_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK );
	}
	if ( ! add_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK, array( 'expires' => time() + 300 ), false ) ) {
		sagnis_plugin_activation_policy_schedule( $plugin, $token );
		return;
	}

	try {
		$offset = (int) $state[ $plugin ]['offset'];
		$sites  = get_sites(
			array(
				'number'  => SAGNIS_PLUGIN_ACTIVATION_POLICY_BATCH,
				'offset'  => $offset,
				'orderby' => 'id',
				'order'   => 'ASC',
				'fields'  => 'ids',
			)
		);

		if ( empty( $sites ) ) {
			unset( $state[ $plugin ] );
			if ( empty( $state ) ) {
				delete_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION );
			} else {
				update_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, $state );
			}
			return;
		}

		foreach ( $sites as $site_id ) {
			switch_to_blog( (int) $site_id );
			try {
				$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = true;
				$active_plugins = (array) get_option( 'active_plugins', array() );
				$active_plugins = array_values( array_diff( $active_plugins, array( $plugin ) ) );
				update_option( 'active_plugins', $active_plugins );
			} finally {
				$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = false;
				restore_current_blog();
			}
		}

		$state[ $plugin ]['offset']    = $offset + count( $sites );
		$state[ $plugin ]['processed'] = (int) $state[ $plugin ]['processed'] + count( $sites );
		update_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, $state );
		sagnis_plugin_activation_policy_schedule( $plugin, $token );
	} finally {
		delete_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK );
	}
}

/**
 * Return the pending activation-policy cleanup state.
 *
 * @return array
 */
function sagnis_plugin_activation_policy_status() {
	$state = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, array() );
	return is_array( $state ) ? $state : array();
}

/**
 * Reset and reschedule pending cleanup.
 *
 * @param string $plugin Optional plugin basename. Empty means all pending plugins.
 * @return int Number of cleanup jobs scheduled.
 */
function sagnis_plugin_activation_policy_repair( $plugin = '' ) {
	$state = sagnis_plugin_activation_policy_status();
	$count = 0;

	foreach ( $state as $basename => &$entry ) {
		if ( '' !== $plugin && $plugin !== $basename ) {
			continue;
		}
		$entry['offset'] = 0;
		$entry['status'] = 'repair-pending';
		sagnis_plugin_activation_policy_schedule( $basename, $entry['token'] );
		$count++;
	}
	unset( $entry );

	if ( $count ) {
		update_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, $state );
	}

	return $count;
}

add_action( 'activated_plugin', 'sagnis_plugin_activation_policy_activated', 10, 2 );
add_filter( 'option_active_plugins', 'sagnis_plugin_activation_policy_filter_active_plugins', 10, 2 );
add_action( SAGNIS_PLUGIN_ACTIVATION_POLICY_CRON, 'sagnis_plugin_activation_policy_cleanup', 10, 2 );

if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'WP_CLI' ) ) {
	class Sagnis_Plugin_Activation_Policy_Command {
		/**
		 * Show pending cleanup state.
		 *
		 * @return void
		 */
		public function status() {
			WP_CLI::line( wp_json_encode( sagnis_plugin_activation_policy_status() ) );
		}

		/**
		 * Reset and reschedule cleanup.
		 *
		 * @param array $args Positional arguments.
		 * @return void
		 */
		public function repair( $args ) {
			$count = sagnis_plugin_activation_policy_repair( $args[0] ?? '' );
			WP_CLI::success( sprintf( 'Scheduled %d cleanup job(s).', $count ) );
		}
	}

	WP_CLI::add_command( 'sagnis plugin-activation-policy', 'Sagnis_Plugin_Activation_Policy_Command' );
}
