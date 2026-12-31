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
 * Detects All-in-One WP Migration's raw, unpadded Multisite prefix helper.
 *
 * @return array
 */
function sagnis_site_health_ai1wm_prefix_test() {
	$detected = function_exists( 'ai1wm_table_prefix' ) && defined( 'SAGNIS_SITE_TABLE_WIDTH' ) && function_exists( 'is_multisite' ) && is_multisite();
	if ( ! $detected ) {
		return array(
			'label'       => __( 'Migration-plugin prefix check is not applicable', 'sagnis-admin' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Compatibility', 'sagnis-admin' ),
				'color' => 'green',
			),
			'description' => '<p>' . esc_html__( 'All-in-One WP Migration was not detected on a padded Sagnis Multisite network.', 'sagnis-admin' ) . '</p>',
			'test'        => 'sagnis_ai1wm_prefix',
		);
	}

	global $wpdb;
	$expected = $wpdb->get_blog_prefix( 2 );
	$actual   = ai1wm_table_prefix( 2 );
	if ( $expected === $actual ) {
		return array(
			'label'       => __( 'Migration-plugin table prefixes match Sagnis', 'sagnis-admin' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Compatibility', 'sagnis-admin' ),
				'color' => 'green',
			),
			'description' => '<p>' . esc_html__( 'The detected migration plugin returned the padded Sagnis prefix for a secondary site.', 'sagnis-admin' ) . '</p>',
			'test'        => 'sagnis_ai1wm_prefix',
		);
	}

	return array(
		'label'       => __( 'Migration-plugin table prefixes need verification', 'sagnis-admin' ),
		'status'      => 'critical',
		'badge'       => array(
			'label' => __( 'Compatibility', 'sagnis-admin' ),
			'color' => 'red',
		),
		'description' => '<p>' . esc_html__( 'All-in-One WP Migration uses an unpadded secondary-site table prefix, which does not match this fresh Sagnis network. Do not export or restore a Multisite network until the plugin edition is verified or its prefix helper is updated.', 'sagnis-admin' ) . '</p>',
		'test'        => 'sagnis_ai1wm_prefix',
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
		return array(
			'label'       => __( 'Sagnis signed updates are available', 'sagnis-admin' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => __( 'Security', 'sagnis-admin' ),
				'color' => 'green',
			),
			'description' => '<p>' . esc_html__( 'Ed25519 verification is working through PHP Sodium or the bundled sodium_compat library. Signed Sagnis builds can be verified before installation.', 'sagnis-admin' ) . '</p>',
			'test'        => 'sagnis_sodium',
		);
	}

	return array(
		'label'       => __( 'Sagnis signed updates are unavailable', 'sagnis-admin' ),
		'status'      => 'critical',
		'badge'       => array(
			'label' => __( 'Security', 'sagnis-admin' ),
			'color' => 'red',
		),
		'description' => '<p>' . esc_html__( 'Ed25519 verification is not working because PHP Sodium and the bundled sodium_compat library are unavailable or failing. Sagnis will not download or install a build without successful signature verification.', 'sagnis-admin' ) . '</p>',
		'test'        => 'sagnis_sodium',
	);
}

add_filter( 'site_status_tests', 'sagnis_filter_sagnis_site_status_tests' );
