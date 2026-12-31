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

/**
 * Request-scoped policy state read (avoids repeated sitemeta reads on option_active_plugins).
 *
 * All module writes/deletes of the policy option go through the helpers below and
 * reset this cache. Filter inputs (plugins list and filters) are never cached.
 *
 * @param bool $reset Force cache invalidation.
 * @return array
 */
function sagnis_plugin_activation_policy_cached_state( $reset = false ) {
	static $loaded = false;
	static $state  = array();

	if ( $reset ) {
		$loaded = false;
		$state  = array();
	}
	if ( ! $loaded ) {
		$value  = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, array() );
		$state  = is_array( $value ) ? $value : array();
		$loaded = true;
	}
	return $state;
}

function sagnis_plugin_activation_policy_save_state( $state ) {
	$result = update_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, $state );
	sagnis_plugin_activation_policy_cached_state( true );
	return $result;
}

function sagnis_plugin_activation_policy_remove_state() {
	$result = delete_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION );
	sagnis_plugin_activation_policy_cached_state( true );
	return $result;
}

/**
 * Whether Sagnis's stale single-site deactivation policy applies to a plugin.
 *
 * Filter: sagnis.plugin_activation.disable_single_on_network
 * Default true: Sagnis disables stale single-site activation after network
 * activation. Return false to preserve native WordPress activation-scope
 * semantics for this plugin (only Sagnis's cleanup policy is affected, never
 * WordPress's own network activation record).
 *
 * @param string $plugin_basename Normalized plugin basename.
 * @param bool   $network_wide    Whether this is the network-wide policy path.
 * @return bool
 */
function sagnis_plugin_activation_policy_is_enabled( $plugin_basename, $network_wide = true ) {
	/**
	 * Filters whether Sagnis disables stale single-site plugin activation when a
	 * plugin is network-activated.
	 *
	 * Returning false preserves native WordPress scope semantics for this plugin:
	 * no policy state is created or cleaned up, and any pending state, scheduled
	 * event, or orphaned lock is cancelled without modifying site activation lists.
	 * WordPress's own network activation record is never changed by this filter.
	 *
	 * @param bool   $disable_single_on_network Default true (Sagnis disables stale single-site activation).
	 * @param string $plugin_basename           Normalized plugin basename (e.g. 'akismet/akismet.php').
	 * @param bool   $network_wide              True on the network-wide policy path.
	 */
	return (bool) apply_filters( 'sagnis.plugin_activation.disable_single_on_network', true, $plugin_basename, $network_wide );
}

/**
 * Cancels pending policy state for a plugin without touching site active_plugins.
 *
 * Removes the marker (which also stops runtime hiding), clears the scheduled
 * cleanup event for its token, and removes a policy lock only when no pending
 * jobs remain. Already-firing cron jobs for an old token no-op via the token guard.
 *
 * @param string $plugin Normalized plugin basename.
 * @param array  $state  Optional current policy state array.
 * @return array Updated policy state array.
 */
function sagnis_plugin_activation_policy_cancel( $plugin, $state = null ) {
	static $cancelling = false;

	if ( null === $state ) {
		$state = sagnis_plugin_activation_policy_cached_state();
		if ( ! is_array( $state ) ) {
			$state = array();
		}
	}

	$token = isset( $state[ $plugin ]['token'] ) && is_string( $state[ $plugin ]['token'] ) ? $state[ $plugin ]['token'] : '';
	unset( $state[ $plugin ] );

	if ( ! $cancelling ) {
		$cancelling = true;
		try {
			if ( empty( $state ) ) {
				sagnis_plugin_activation_policy_remove_state();
			} else {
				sagnis_plugin_activation_policy_save_state( $state );
			}
			if ( '' !== $token && function_exists( 'wp_clear_scheduled_hook' ) ) {
				wp_clear_scheduled_hook( SAGNIS_PLUGIN_ACTIVATION_POLICY_CRON, array( $plugin, $token ) );
			}
			if ( empty( $state ) && false !== get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK, false ) ) {
				delete_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK );
			}
		} finally {
			$cancelling = false;
		}
	}

	return $state;
}

function sagnis_plugin_activation_policy_activated( $plugin, $network_wide ) {
	if ( ! is_multisite() || ! $network_wide ) {
		return;
	}

	$plugin = plugin_basename( $plugin );
	$state  = sagnis_plugin_activation_policy_cached_state();
	if ( ! is_array( $state ) ) {
		$state = array();
	}

	if ( ! sagnis_plugin_activation_policy_is_enabled( $plugin, true ) ) {
		sagnis_plugin_activation_policy_cancel( $plugin, $state );
		return;
	}

	$state[ $plugin ] = array(
		'token'     => wp_generate_uuid4(),
		'offset'    => 0,
		'started'   => time(),
		'status'    => 'pending',
		'processed' => 0,
	);
	sagnis_plugin_activation_policy_save_state( $state );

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

	$state = sagnis_plugin_activation_policy_cached_state();
	if ( ! is_array( $state ) || empty( $state ) ) {
		return $plugins;
	}

	foreach ( array_keys( $state ) as $plugin ) {
		if ( ! sagnis_plugin_activation_policy_is_enabled( $plugin, true ) ) {
			$state = sagnis_plugin_activation_policy_cancel( $plugin, $state );
			continue;
		}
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

	$state = sagnis_plugin_activation_policy_cached_state();
	if ( ! is_array( $state ) || empty( $state[ $plugin ] ) || $token !== $state[ $plugin ]['token'] ) {
		return;
	}

	if ( ! sagnis_plugin_activation_policy_is_enabled( $plugin, true ) ) {
		sagnis_plugin_activation_policy_cancel( $plugin, $state );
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
				sagnis_plugin_activation_policy_remove_state();
			} else {
				sagnis_plugin_activation_policy_save_state( $state );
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
		sagnis_plugin_activation_policy_save_state( $state );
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
	return sagnis_plugin_activation_policy_cached_state();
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

	foreach ( $state as $basename => $entry ) {
		if ( '' !== $plugin && $plugin !== $basename ) {
			continue;
		}
		if ( ! sagnis_plugin_activation_policy_is_enabled( $basename, true ) ) {
			unset( $entry );
			$state = sagnis_plugin_activation_policy_cancel( $basename, $state );
			continue;
		}
		$state[ $basename ]['offset'] = 0;
		$state[ $basename ]['status'] = 'repair-pending';
		sagnis_plugin_activation_policy_schedule( $basename, $entry['token'] );
		$count++;
	}

	if ( $count ) {
		sagnis_plugin_activation_policy_save_state( $state );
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
