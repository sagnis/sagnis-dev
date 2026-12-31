<?php
/**
 * Sagnis-specific Site Health checks.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds the Sagnis update-verification health check.
 *
 * @param array $tests Site Health tests.
 * @return array
 */
function sagnis_filter_sagnis_site_status_tests( $tests ) {
	$tests['async']['sagnis_sodium'] = array(
		'label'    => __( 'Sagnis signed-update verification', 'sagnis-admin' ),
		'test'     => 'sagnis_site_health_sodium_test',
		'has_rest' => false,
	);
	$tests['direct']['sagnis_ai1wm_prefix'] = array(
		'label' => __( 'Sagnis migration-plugin table prefix compatibility', 'sagnis-admin' ),
		'test'  => 'sagnis_site_health_ai1wm_prefix_test',
	);

	return $tests;
}

/**
 * Builds a Site Health test result array with exact key order and optional actions.
 * Callers pass pre-translated or raw strings (this helper never calls __()).
 *
 * @param string      $test_slug    Result test identifier.
 * @param string      $label        Result label.
 * @param string      $status       Status (good, recommended, critical).
 * @param string      $badge_label  Badge label.
 * @param string      $badge_color  Badge color.
 * @param string      $description  Description HTML.
 * @param string|null $actions      Optional actions HTML; omitted from array when null.
 * @return array
 */
function sagnis_site_health_build_result( $test_slug, $label, $status, $badge_label, $badge_color, $description, $actions = null ) {
	$result = array(
		'label'       => $label,
		'status'      => $status,
		'badge'       => array(
			'label' => $badge_label,
			'color' => $badge_color,
		),
		'description' => $description,
		'actions'     => $actions,
		'test'        => $test_slug,
	);
	if ( null === $actions ) {
		unset( $result['actions'] );
	}
	return $result;
}

/**
 * Detects All-in-One WP Migration's raw, unpadded Multisite prefix helper.
 *
 * @return array
 */
function sagnis_site_health_ai1wm_prefix_test() {
	$detected = function_exists( 'ai1wm_table_prefix' ) && defined( 'SAGNIS_SITE_TABLE_WIDTH' ) && function_exists( 'is_multisite' ) && is_multisite();
	if ( ! $detected ) {
		return sagnis_site_health_build_result(
			'sagnis_ai1wm_prefix',
			__( 'Migration-plugin prefix check is not applicable', 'sagnis-admin' ),
			'good',
			__( 'Compatibility', 'sagnis-admin' ),
			'green',
			'<p>' . esc_html__( 'All-in-One WP Migration was not detected on a padded Sagnis Multisite network.', 'sagnis-admin' ) . '</p>'
		);
	}

	global $wpdb;
	$expected = $wpdb->get_blog_prefix( 2 );
	$actual   = ai1wm_table_prefix( 2 );
	if ( $expected === $actual ) {
		return sagnis_site_health_build_result(
			'sagnis_ai1wm_prefix',
			__( 'Migration-plugin table prefixes match Sagnis', 'sagnis-admin' ),
			'good',
			__( 'Compatibility', 'sagnis-admin' ),
			'green',
			'<p>' . esc_html__( 'The detected migration plugin returned the padded Sagnis prefix for a secondary site.', 'sagnis-admin' ) . '</p>'
		);
	}

	return sagnis_site_health_build_result(
		'sagnis_ai1wm_prefix',
		__( 'Migration-plugin table prefixes need verification', 'sagnis-admin' ),
		'critical',
		__( 'Compatibility', 'sagnis-admin' ),
		'red',
		'<p>' . esc_html__( 'All-in-One WP Migration uses an unpadded secondary-site table prefix, which does not match this fresh Sagnis network. Do not export or restore a Multisite network until the plugin edition is verified or its prefix helper is updated.', 'sagnis-admin' ) . '</p>'
	);
}

/**
 * Reports whether the Ed25519 verifier required by Sagnis updates works.
 *
 * @return array
 */
function sagnis_site_health_sodium_test() {
	if ( ! function_exists( 'sagnis_core_upgrade_has_sodium' ) ) {
		require_once __DIR__ . '/core-upgrader.php';
	}
	$available = function_exists( 'sagnis_core_upgrade_has_sodium' ) && sagnis_core_upgrade_has_sodium();

	if ( $available ) {
		return sagnis_site_health_build_result(
			'sagnis_sodium',
			__( 'Sagnis signed updates are available', 'sagnis-admin' ),
			'good',
			__( 'Security', 'sagnis-admin' ),
			'green',
			'<p>' . esc_html__( 'Ed25519 verification is working through PHP Sodium or the bundled sodium_compat library. Signed Sagnis builds can be verified before installation.', 'sagnis-admin' ) . '</p>'
		);
	}

	return sagnis_site_health_build_result(
		'sagnis_sodium',
		__( 'Sagnis signed updates are unavailable', 'sagnis-admin' ),
		'critical',
		__( 'Security', 'sagnis-admin' ),
		'red',
		'<p>' . esc_html__( 'Ed25519 verification is not working because PHP Sodium and the bundled sodium_compat library are unavailable or failing. Sagnis will not download or install a build without successful signature verification.', 'sagnis-admin' ) . '</p>'
	);
}

add_filter( 'site_status_tests', 'sagnis_filter_sagnis_site_status_tests' );
