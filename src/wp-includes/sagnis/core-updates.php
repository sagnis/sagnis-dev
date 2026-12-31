<?php
/**
 * Sagnis core update boundary policy, implemented via WordPress hooks.
 *
 * WordPress.org core version checks, upstream core offers, WordPress.org automatic
 * core updates, and upstream core package downloads are disabled. Sagnis updates
 * instead use Ed25519-signed channel pointers/manifests with verified native apply
 * (or manual verified ZIPs) and opt-in Sagnis auto-updates off by default. Plugin and
 * theme update checks and updates remain enabled.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Blocks HTTP requests to the WordPress.org core version-check service.
 *
 * @param false|array|WP_Error $pre          Preemptive HTTP response.
 * @param array                $parsed_args  HTTP request arguments.
 * @param string               $url          Request URL.
 * @return false|array|WP_Error
 */
function sagnis_block_core_version_http_requests( $pre, $parsed_args, $url ) {
	unset( $parsed_args );

	if ( ! is_string( $url ) || '' === $url ) {
		return $pre;
	}

	$parts = wp_parse_url( $url );
	$host  = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
	$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '';

	if ( 'api.wordpress.org' === $host && str_starts_with( $path, '/core/version-check' ) ) {
		return new WP_Error(
			'sagnis_core_updates_disabled',
			'Sagnis uses verified Sagnis channel updates instead of WordPress.org core updates.'
		);
	}

	return $pre;
}

/**
 * Prevents upstream core offers from being read from site transients.
 *
 * @param false|object $pre_value Preemptive transient value.
 * @return object
 */
function sagnis_pre_site_transient_update_core( $pre_value ) {
	unset( $pre_value );

	$last_checked = time();
	if ( function_exists( 'sagnis_get_cached_release_status' ) ) {
		$cached = sagnis_get_cached_release_status();
		if ( is_array( $cached ) && ! empty( $cached['checked_at'] ) ) {
			$last_checked = (int) $cached['checked_at'];
		}
	}

	$current                     = new stdClass();
	$current->updates            = array();
	$current->last_checked       = $last_checked;
	$current->version_checked    = sagnis_wordpress_compatibility_version();
	$current->translations       = array();
	$current->sagnis_manual_only = true; // Legacy property name: core update-core offers stay empty.

	return $current;
}

/**
 * Disables automatic core updates via the auto_update_core filter.
 *
 * @param bool $update Whether automatic core update is enabled.
 * @return bool
 */
function sagnis_core_update_disable_auto_update( $update ) {
	unset( $update );
	return false;
}

/**
 * Prevents downloads of upstream WordPress core release archives.
 *
 * Plugin and theme packages from WordPress.org remain unaffected.
 *
 * @param false|mixed $reply      Preemptive download response.
 * @param string      $package    Package URL.
 * @param WP_Upgrader $upgrader   Upgrader instance.
 * @param array       $hook_extra Extra arguments.
 * @return false|WP_Error|mixed
 */
function sagnis_block_upstream_core_packages( $reply, $package, $upgrader, $hook_extra ) {
	unset( $upgrader, $hook_extra );

	if ( ! is_string( $package ) || '' === $package ) {
		return $reply;
	}

	$parts = wp_parse_url( $package );
	$host  = isset( $parts['host'] ) ? strtolower( (string) $parts['host'] ) : '';
	$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '';

	$is_upstream_host = in_array( $host, array( 'downloads.wordpress.org', 'download.wordpress.org', 'wordpress.org', 'www.wordpress.org' ), true );
	$is_core_archive  = str_starts_with( $path, '/release/' )
		|| (bool) preg_match( '#^/wordpress-\d+(?:\.\d+)*.*\.zip$#i', $path );

	if ( $is_upstream_host && $is_core_archive ) {
		return new WP_Error(
			'sagnis_upstream_core_package_blocked',
			'Upstream WordPress core packages are disabled on Sagnis. Install a verified signed Sagnis update or a verified Sagnis release ZIP.'
		);
	}

	return $reply;
}

/**
 * Removes WordPress.org core version-check cron events on admin requests.
 */
function sagnis_core_update_unschedule_version_checks() {
	if ( function_exists( 'wp_clear_scheduled_hook' ) && wp_next_scheduled( 'wp_version_check' ) ) {
		wp_clear_scheduled_hook( 'wp_version_check' );
	}
}

/**
 * Displays the Sagnis signed-update card on the Updates screen (or policy notice fallback).
 */
function sagnis_core_update_policy_notice() {
	if ( function_exists( 'sagnis_release_render_update_core_notice' ) ) {
		sagnis_release_render_update_core_notice();
		return;
	}

	global $pagenow;
	if ( 'update-core.php' !== $pagenow || ! current_user_can( 'update_core' ) ) {
		return;
	}

	if ( ! sagnis_branding_is_sagnis() ) {
		$message = __( 'Core updates install verified signed builds on your selected channel (native or manual verified ZIP). WordPress.org core replacement updates are disabled and Sagnis auto-updates are off by default; plugin and theme updates remain available.', 'sagnis-admin' );
		printf( '<div class="notice notice-info"><p>%s</p></div>', wp_kses_post( $message ) );
		return;
	}

	$message = sprintf(
		/* translators: %s: Sagnis releases URL. */
		__( 'Sagnis core updates install Ed25519-verified signed builds from your selected channel (native 1-click or manual verified ZIP fallback). Sagnis auto-updates are opt-in and off by default, and WordPress.org core replacement updates are disabled. <a href="%s">Browse Sagnis releases</a>.', 'sagnis-admin' ),
		esc_url( sagnis_releases_url() )
	);

	printf( '<div class="notice notice-info"><p>%s</p></div>', wp_kses_post( $message ) );
}

add_filter( 'pre_http_request', 'sagnis_block_core_version_http_requests', 10, 3 );
add_filter( 'pre_site_transient_update_core', 'sagnis_pre_site_transient_update_core' );
add_filter( 'auto_update_core', 'sagnis_core_update_disable_auto_update' );
add_filter( 'allow_dev_auto_core_updates', 'sagnis_core_update_disable_auto_update' );
add_filter( 'allow_minor_auto_core_updates', 'sagnis_core_update_disable_auto_update' );
add_filter( 'allow_major_auto_core_updates', 'sagnis_core_update_disable_auto_update' );
/**
 * Sets default stored auto-update options to disabled before a row exists.
 *
 * @param string $default Default option value.
 * @return string
 */
function sagnis_core_update_default_disabled_auto_update_option( $default ) {
	return 'disabled';
}

/**
 * Persists disabled auto-update defaults on new Sagnis installations.
 *
 * Core auto-updates remain blocked by Sagnis's core update policy filters.
 * Plugin and theme auto-updates default to off, but administrators can still
 * explicitly opt in from the Plugins and Themes screens.
 */
function sagnis_core_update_disable_auto_updates_on_install() {
	foreach ( array( 'auto_update_core_dev', 'auto_update_core_minor', 'auto_update_core_major' ) as $option ) {
		update_site_option( $option, 'disabled' );
	}

	update_site_option( 'auto_update_plugins', array() );
	update_site_option( 'auto_update_themes', array() );
}

add_filter( 'upgrader_pre_download', 'sagnis_block_upstream_core_packages', 10, 4 );
add_filter( 'default_option_auto_update_core_dev', 'sagnis_core_update_default_disabled_auto_update_option' );
add_filter( 'default_option_auto_update_core_minor', 'sagnis_core_update_default_disabled_auto_update_option' );
add_filter( 'default_option_auto_update_core_major', 'sagnis_core_update_default_disabled_auto_update_option' );
add_filter( 'default_site_option_auto_update_core_dev', 'sagnis_core_update_default_disabled_auto_update_option' );
add_filter( 'default_site_option_auto_update_core_minor', 'sagnis_core_update_default_disabled_auto_update_option' );
add_filter( 'default_site_option_auto_update_core_major', 'sagnis_core_update_default_disabled_auto_update_option' );
add_action( 'wp_install', 'sagnis_core_update_disable_auto_updates_on_install' );
add_action( 'admin_init', 'sagnis_core_update_unschedule_version_checks' );
add_action( 'admin_notices', 'sagnis_core_update_policy_notice' );

// Load native upgrader/apply code where its hooks can run (wp-admin, cron, WP-CLI, installer),
// but not on normal front-end page views. Policy filters above remain eager everywhere (#331).
$sagnis_is_cron_context = function_exists( 'wp_doing_cron' ) ? wp_doing_cron() : ( defined( 'DOING_CRON' ) && DOING_CRON );
$sagnis_is_cli_context  = defined( 'WP_CLI' ) && WP_CLI;
$sagnis_is_install_ctx  = function_exists( 'wp_installing' ) && wp_installing();
if ( ( function_exists( 'is_admin' ) && is_admin() ) || $sagnis_is_cron_context || $sagnis_is_cli_context || $sagnis_is_install_ctx ) {
	require_once __DIR__ . '/core-upgrader.php';
}
unset( $sagnis_is_cron_context, $sagnis_is_cli_context, $sagnis_is_install_ctx );
