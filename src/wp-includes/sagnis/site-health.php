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

	return $tests;
}

/**
 * Reports whether the Ed25519 verifier required by Sagnis updates works.
 *
 * @return array
 */
function sagnis_site_health_sodium_test() {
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
