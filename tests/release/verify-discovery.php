<?php
/**
 * Verifies Sagnis release-check discovery against a GitHub releases API JSON payload.
 *
 * Usage: php tests/release/verify-discovery.php <releases.json> <expected-version> [<repo-slug>]
 *
 * Exits non-zero unless sagnis_find_latest_sagnis_release() (with prereleases
 * included, as sagnis_release_include_prereleases() does for -alpha) selects
 * the expected version with valid GitHub zip_url and checksum_url, and never
 * selects ci-artifacts or a draft.
 */

if ( $argc < 3 ) {
	fwrite( STDERR, "Usage: php tests/release/verify-discovery.php <releases.json> <expected-version> [<repo-slug>]\n" );
	exit( 2 );
}

$json_file        = $argv[1];
$expected_version = $argv[2];
$repo_slug        = isset( $argv[3] ) ? $argv[3] : 'sagnis/sagnis-dev';

if ( ! is_file( $json_file ) ) {
	fwrite( STDERR, "Releases JSON file not found: {$json_file}\n" );
	exit( 1 );
}

define( 'ABSPATH', __DIR__ . '/' );
define( 'SAGNIS_VERSION', $expected_version );
define( 'SAGNIS_UPDATE_REPO', $repo_slug );

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook_name, $value ) {
		return $value;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook_name, $callback ) {
		return true;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook_name, $callback ) {
		return true;
	}
}
if ( ! function_exists( 'sagnis_version' ) ) {
	function sagnis_version() {
		return defined( 'SAGNIS_VERSION' ) ? SAGNIS_VERSION : '1.0.0-alpha.1';
	}
}

require_once __DIR__ . '/../../src/wp-includes/sagnis/release-check.php';

$raw      = file_get_contents( $json_file );
$releases = json_decode( (string) $raw, true );
if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $releases ) ) {
	fwrite( STDERR, "Invalid releases JSON in {$json_file}: " . json_last_error_msg() . "\n" );
	exit( 1 );
}

$fail = static function ( $message ) {
	fwrite( STDERR, "Release discovery verification failed: {$message}\n" );
	exit( 1 );
};

if ( ! sagnis_release_include_prereleases() ) {
	$fail( 'sagnis_release_include_prereleases() should default to true for a prerelease SAGNIS_VERSION.' );
}

$tag     = 'v' . $expected_version;
$zip_url = 'https://github.com/' . $repo_slug . '/releases/download/' . $tag . '/sagnis-' . $expected_version . '.zip';
$sum_url = $zip_url . '.sha256';

$best = sagnis_find_latest_sagnis_release( $releases, true );
if ( ! is_array( $best ) ) {
	$fail( 'sagnis_find_latest_sagnis_release() returned null.' );
}
if ( $best['version'] !== $expected_version ) {
	$fail( "Expected version {$expected_version}, got {$best['version']} (tag {$best['tag']})." );
}
if ( $best['tag'] === 'ci-artifacts' || false !== strpos( $best['tag'], 'ci-artifacts' ) ) {
	$fail( 'Selected ci-artifacts rolling preview tag.' );
}
if ( $best['zip_url'] !== $zip_url ) {
	$fail( "Unexpected zip_url: {$best['zip_url']} (expected {$zip_url})." );
}
if ( $best['checksum_url'] !== $sum_url ) {
	$fail( "Unexpected checksum_url: {$best['checksum_url']} (expected {$sum_url})." );
}
if ( ! sagnis_release_is_valid_github_url( $best['zip_url'] ) || ! sagnis_release_is_valid_github_url( $best['checksum_url'] ) ) {
	$fail( 'Release URLs failed GitHub https URL validation.' );
}

// Confirm a synthetic ci-artifacts entry and a draft with a higher version never win.
$synthetic = array_merge(
	array(
		array(
			'tag_name'   => 'ci-artifacts',
			'prerelease' => true,
			'draft'      => false,
			'html_url'   => 'https://github.com/' . $repo_slug . '/releases/tag/ci-artifacts',
			'assets'     => array(
				array( 'name' => 'sagnis-preview.zip', 'browser_download_url' => 'https://github.com/' . $repo_slug . '/releases/download/ci-artifacts/sagnis-preview.zip' ),
			),
		),
		array(
			'tag_name'   => 'v99.0.0-draft',
			'prerelease' => false,
			'draft'      => true,
			'html_url'   => 'https://github.com/' . $repo_slug . '/releases/tag/v99.0.0-draft',
			'assets'     => array(
				array( 'name' => 'sagnis-99.0.0-draft.zip', 'browser_download_url' => 'https://github.com/' . $repo_slug . '/releases/download/v99.0.0-draft/sagnis-99.0.0-draft.zip' ),
			),
		),
	),
	$releases
);
$best_with_decoys = sagnis_find_latest_sagnis_release( $synthetic, true );
if ( ! is_array( $best_with_decoys ) || $best_with_decoys['version'] !== $expected_version ) {
	$fail( 'Decoy ci-artifacts or draft release outranked the verified release.' );
}

echo "Release-check discovery verified for {$expected_version} (zip_url and checksum_url match).\n";
