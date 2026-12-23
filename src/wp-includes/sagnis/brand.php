<?php
/**
 * Central Sagnis product identity, versions, URLs, and asset paths.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'SAGNIS_VERSION' ) ) {
	define( 'SAGNIS_VERSION', '1.0.0' );
}

if ( ! defined( 'SAGNIS_BUILD_ID' ) ) {
	define( 'SAGNIS_BUILD_ID', 'dev' );
}

require_once __DIR__ . '/i18n.php';

/**
 * Returns the Sagnis distribution version.
 *
 * Kept separate from $wp_version, which remains the WordPress compatibility version.
 *
 * @return string
 */
function sagnis_version() {
	return (string) apply_filters( 'sagnis.version', SAGNIS_VERSION );
}

/**
 * Returns the underlying WordPress compatibility version without modifying $wp_version.
 *
 * @return string
 */
function sagnis_wordpress_compatibility_version() {
	if ( function_exists( 'wp_get_wp_version' ) ) {
		return (string) wp_get_wp_version();
	}

	global $wp_version;
	return isset( $wp_version ) ? (string) $wp_version : '7.2';
}

require_once __DIR__ . '/versioning.php';
require_once __DIR__ . '/branding-themes.php';

/**
 * Returns the canonical Sagnis product URL.
 *
 * @return string
 */
function sagnis_home_url() {
	return (string) apply_filters( 'sagnis.home_url', 'https://sagnis.org' );
}

/**
 * Returns the canonical Sagnis source repository URL.
 *
 * @return string
 */
function sagnis_repository_url() {
	return 'https://github.com/sagnis/sagnis-dev';
}

/**
 * Returns the Sagnis documentation URL.
 *
 * @return string
 */
function sagnis_docs_url() {
	return sagnis_repository_url() . '/blob/main/SAGNIS.md';
}

/**
 * Returns the Sagnis support/issues URL.
 *
 * @return string
 */
function sagnis_support_url() {
	return sagnis_repository_url() . '/issues';
}

/**
 * Returns the Sagnis release downloads URL.
 *
 * @return string
 */
function sagnis_releases_url() {
	return sagnis_repository_url() . '/releases';
}

/**
 * Returns the public URL for a file in wp-includes/sagnis/assets/.
 *
 * @param string $filename Asset filename relative to the Sagnis assets directory.
 * @return string
 */
function sagnis_asset_url( $filename ) {
	$filename = basename( (string) $filename );
	return includes_url( 'sagnis/assets/' . rawurlencode( $filename ) );
}

/**
 * Returns the Sagnis admin asset URL from wp-admin/sagnis/assets/.
 *
 * @param string $filename Asset filename relative to wp-admin/sagnis/assets/.
 * @return string
 */
function sagnis_admin_asset_url( $filename ) {
	$filename = basename( (string) $filename );
	return admin_url( 'sagnis/assets/' . rawurlencode( $filename ) );
}
