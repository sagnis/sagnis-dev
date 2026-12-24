<?php
/**
 * Sagnis admin-only call-home hooks: dashboard widgets, feeds, and Site Health tests.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes the Events/News and Browse Happy meta boxes from all dashboard contexts.
 *
 * Complements sagnis_hide_wordpress_news_widget() by covering network/user dashboards
 * and the browser nag box. HTTP-level blocks in calls-home.php backstop direct AJAX calls.
 */
function sagnis_remove_calls_home_dashboard_widgets() {
	if ( ! function_exists( 'remove_meta_box' ) ) {
		return;
	}

	foreach ( array( 'dashboard', 'dashboard-network', 'dashboard-user' ) as $screen ) {
		remove_meta_box( 'dashboard_primary', $screen, 'side' );
		remove_meta_box( 'dashboard_primary', $screen, 'normal' );
		remove_meta_box( 'dashboard_browser_nag', $screen, 'high' );
		remove_meta_box( 'dashboard_browser_nag', $screen, 'normal' );
	}
}

/**
 * Clears upstream dashboard RSS feed URLs so wp_dashboard_primary() never fetches them.
 *
 * @param string $url Feed URL.
 * @return string
 */
function sagnis_disable_dashboard_news_feed( $url ) {
	unset( $url );
	return '';
}

/**
 * Suppresses the Browse Happy nag notice output even if called directly.
 *
 * @param string $notice Existing notice markup.
 * @return string
 */
function sagnis_disable_browse_happy_notice( $notice ) {
	unset( $notice );
	return '';
}

/**
 * Runs a small, non-identifying plugins/info probe to validate WordPress.org connectivity.
 *
 * Core's dotorg_communication test hits the bare API root and reports 'critical' on
 * failure while claiming core updates depend on it. Sagnis still relies on WordPress.org
 * for plugins/themes, so this checks the plugins/info endpoint that Sagnis actually uses.
 *
 * @return array Site Health test result array.
 */
function sagnis_site_health_dotorg_test() {
	$result = array(
		'label'       => 'Can communicate with WordPress.org for plugins and themes',
		'status'      => 'good',
		'badge'       => array(
			'label' => 'Security',
			'color' => 'blue',
		),
		'description' => '<p>Checks connectivity to the WordPress.org plugin and theme directory API used by Sagnis. Core update and checksum endpoints are intentionally disabled in Sagnis and are not part of this test.</p>',
		'actions'     => '',
		'test'        => 'sagnis_dotorg_communication',
	);

	if ( ! function_exists( 'wp_remote_get' ) ) {
		return $result;
	}

	$response = wp_remote_get(
		'https://api.wordpress.org/plugins/info/1.2/?action=hot_tags',
		array( 'timeout' => 10 )
	);

	$code = 0;
	if ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
		$code = (int) wp_remote_retrieve_response_code( $response );
	} elseif ( is_array( $response ) && isset( $response['response']['code'] ) ) {
		$code = (int) $response['response']['code'];
	}

	$is_error = function_exists( 'is_wp_error' ) ? is_wp_error( $response ) : false;
	if ( $is_error || 200 !== $code ) {
		$result['status']       = 'recommended';
		$result['label']        = 'Could not reach the WordPress.org plugin and theme API';
		$result['description'] .= '<p>The WordPress.org plugin and theme directory API could not be reached. Plugin and theme update checks and installations may fail until connectivity is restored. Sagnis core updates do not depend on this WordPress.org connection.</p>';
	}

	return $result;
}

/**
 * Site Health test for Sagnis background/core update policy (never queries checksums).
 *
 * @return array Site Health test result array.
 */
function sagnis_site_health_background_updates_test() {
	return array(
		'label'       => 'Core updates use verified signed Sagnis builds',
		'status'      => 'good',
		'badge'       => array(
			'label' => 'Security',
			'color' => 'blue',
		),
		'description' => '<p>Sagnis disables WordPress.org core updates and verifies Ed25519-signed Sagnis channel pointers and release manifests instead, with native 1-click install and manual verified ZIP fallback. Sagnis automatic core updates are off by default unless opted in. Plugin and theme update checks remain enabled, and plugin/theme auto-updates can be enabled individually.</p>',
		'actions'     => '',
		'test'        => 'sagnis_background_updates',
	);
}

/**
 * Site Health direct test for Sagnis version and verified core update policy.
 *
 * @return array Site Health test result array.
 */
function sagnis_site_health_version_test() {
	return array(
		'label'       => sprintf( 'Sagnis %s', sagnis_version() ),
		'status'      => 'good',
		'badge'       => array(
			'label' => 'Security',
			'color' => 'blue',
		),
		'description' => sprintf(
			'<p>Your site is running Sagnis %s (WordPress %s compatibility). Core updates install verified signed Sagnis builds from your selected channel (native or manual verified ZIP) rather than WordPress.org update offers.</p>',
			esc_html( sagnis_version() ),
			esc_html( sagnis_wordpress_compatibility_version() )
		),
		'actions'     => '',
		'test'        => 'sagnis_version',
	);
}

/**
 * Permission callback for Sagnis Site Health REST probes.
 *
 * @return bool
 */
function sagnis_site_health_rest_permission() {
	return function_exists( 'current_user_can' ) && current_user_can( 'view_site_health_checks' );
}

/**
 * REST route callback for the dotorg plugin/theme connectivity test.
 *
 * @return array
 */
function sagnis_rest_site_health_dotorg_test() {
	return sagnis_site_health_dotorg_test();
}

/**
 * REST route callback for the background/core update policy test.
 *
 * @return array
 */
function sagnis_rest_site_health_background_updates_test() {
	return sagnis_site_health_background_updates_test();
}

/**
 * Registers Sagnis Site Health REST routes used by the filtered async test list.
 */
function sagnis_register_calls_home_rest_routes() {
	if ( ! function_exists( 'register_rest_route' ) ) {
		return;
	}

	register_rest_route(
		'sagnis/v1',
		'/site-health/dotorg-communication',
		array(
			'methods'             => 'GET',
			'callback'            => 'sagnis_rest_site_health_dotorg_test',
			'permission_callback' => 'sagnis_site_health_rest_permission',
		)
	);

	register_rest_route(
		'sagnis/v1',
		'/site-health/background-updates',
		array(
			'methods'             => 'GET',
			'callback'            => 'sagnis_rest_site_health_background_updates_test',
			'permission_callback' => 'sagnis_site_health_rest_permission',
		)
	);
}

/**
 * Replaces upstream core-only Site Health tests via site_status_tests.
 *
 * - Replaces 'wordpress_version' with a local Sagnis version/policy check (avoids empty labels).
 * - Replaces 'dotorg_communication' so browser async runs hit Sagnis's plugins/themes probe.
 * - Replaces 'background_updates' so neither browser nor cron runs call get_core_checksums().
 *
 * @param array $tests Site Health tests array (direct and async groups).
 * @return array
 */
function sagnis_filter_site_status_tests( $tests ) {
	if ( ! is_array( $tests ) ) {
		return $tests;
	}

	if ( isset( $tests['direct']['wordpress_version'] ) && is_array( $tests['direct']['wordpress_version'] ) ) {
		$tests['direct']['wordpress_version']['label'] = 'Sagnis Version';
		$tests['direct']['wordpress_version']['test']  = 'sagnis_site_health_version_test';
	}

	if ( isset( $tests['async']['dotorg_communication'] ) && is_array( $tests['async']['dotorg_communication'] ) ) {
		$tests['async']['dotorg_communication'] = array(
			'label'             => 'Communication with WordPress.org (plugins and themes)',
			'test'              => function_exists( 'rest_url' ) ? rest_url( 'sagnis/v1/site-health/dotorg-communication' ) : 'sagnis_dotorg_communication',
			'has_rest'          => function_exists( 'rest_url' ),
			'async_direct_test' => 'sagnis_site_health_dotorg_test',
		);
	}

	if ( isset( $tests['async']['background_updates'] ) && is_array( $tests['async']['background_updates'] ) ) {
		$tests['async']['background_updates'] = array(
			'label'             => 'Core and background updates policy',
			'test'              => function_exists( 'rest_url' ) ? rest_url( 'sagnis/v1/site-health/background-updates' ) : 'sagnis_background_updates',
			'has_rest'          => function_exists( 'rest_url' ),
			'async_direct_test' => 'sagnis_site_health_background_updates_test',
		);
	}

	return $tests;
}

/**
 * Safety net for callers that run core's Site Health methods via perform_test().
 *
 * Rewrites upstream core-integrity / core-update-policy failures so Sagnis never
 * reports critical or warning states solely because core version-check, checksum,
 * or core auto-update endpoints/filters are intentionally disabled by policy.
 *
 * @param array $result Finished Site Health test result.
 * @return array
 */
function sagnis_filter_site_status_test_result( $result ) {
	if ( ! is_array( $result ) || empty( $result['test'] ) ) {
		return $result;
	}

	switch ( $result['test'] ) {
		case 'dotorg_communication':
			if ( ( $result['status'] ?? '' ) !== 'good' ) {
				return sagnis_site_health_dotorg_test();
			}
			break;
		case 'background_updates':
			if ( ( $result['status'] ?? '' ) !== 'good' ) {
				return sagnis_site_health_background_updates_test();
			}
			break;
		case 'wordpress_version':
			if ( empty( $result['label'] ) || ( $result['status'] ?? '' ) === '' ) {
				return sagnis_site_health_version_test();
			}
			break;
	}

	return $result;
}

require_once __DIR__ . '/security-visibility.php';

add_action( 'wp_dashboard_setup', 'sagnis_remove_calls_home_dashboard_widgets', 99 );
add_filter( 'dashboard_primary_feed', 'sagnis_disable_dashboard_news_feed' );
add_filter( 'dashboard_secondary_feed', 'sagnis_disable_dashboard_news_feed' );
add_filter( 'browse-happy-notice', 'sagnis_disable_browse_happy_notice' );
add_filter( 'site_status_tests', 'sagnis_filter_site_status_tests' );
add_filter( 'site_status_test_result', 'sagnis_filter_site_status_test_result' );
add_action( 'rest_api_init', 'sagnis_register_calls_home_rest_routes' );
