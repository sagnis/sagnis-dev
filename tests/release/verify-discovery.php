<?php
/**
 * Verifies exact-channel manual discovery for one published release payload.
 *
 * Usage: php tests/release/verify-discovery.php <release.json> <checksum.txt> <base> <artifact_version> <channel> [<repo-slug>] [expect_signed]
 */

if ( $argc < 6 ) {
	fwrite( STDERR, "Usage: verify-discovery.php <release.json> <checksum.txt> <base> <artifact_version> <channel> [<repo-slug>] [expect_signed]\n" );
	exit( 2 );
}
$release_file  = $argv[1];
$sum_file      = $argv[2];
$base          = $argv[3];
$artifact      = $argv[4];
$channel       = $argv[5];
$repo_slug     = isset( $argv[6] ) ? $argv[6] : 'sagnis/sagnis-dev';
$expect_signed = isset( $argv[7] ) && '1' === (string) $argv[7];

if ( ! is_file( $release_file ) || ! is_file( $sum_file ) ) {
	fwrite( STDERR, "Release metadata or checksum file missing.\n" );
	exit( 1 );
}
$payload = json_decode( (string) file_get_contents( $release_file ), true );
$sum_raw = (string) file_get_contents( $sum_file );
if ( ! is_array( $payload ) || ! preg_match( '/\b([a-f0-9]{64})\b/i', $sum_raw, $sm ) ) {
	fwrite( STDERR, "Invalid release JSON or checksum digest.\n" );
	exit( 1 );
}
$sha = strtolower( $sm[1] );
$fail = static function ( $message ) {
	fwrite( STDERR, "Channel discovery verification failed: {$message}\n" );
	exit( 1 );
};

define( 'ABSPATH', __DIR__ . '/' );
define( 'SAGNIS_VERSION', $base );
define( 'SAGNIS_UPDATE_REPO', $repo_slug );
function apply_filters( $tag, $value ) { unset( $tag ); return $value; }
function add_action() { return true; }
function add_filter() { return true; }
function sagnis_version() { return defined( 'SAGNIS_VERSION' ) ? SAGNIS_VERSION : '1.0.0'; }
$build_id_for_stub = '';
function sagnis_build_id() { global $build_id_for_stub; return $build_id_for_stub; }

require_once __DIR__ . '/../../src/wp-includes/sagnis/release-check.php';
require_once __DIR__ . '/manual-discovery-fixtures.php';

$expected_tag  = 'v' . $artifact;
$expected_zip  = "https://github.com/{$repo_slug}/releases/download/{$expected_tag}/sagnis-{$artifact}.zip";
$expected_sum  = $expected_zip . '.sha256';
$expected_notes = "https://github.com/{$repo_slug}/releases/tag/{$expected_tag}";
$prerelease_expected = 'stable' !== $channel;

if ( ( $payload['draft'] ?? true ) !== false ) { $fail( 'release is still draft' ); }
if ( (bool) ( $payload['prerelease'] ?? false ) !== $prerelease_expected ) { $fail( 'prerelease flag does not match channel' ); }
if ( ( $payload['tag_name'] ?? '' ) !== $expected_tag ) { $fail( 'tag_name mismatch' ); }

$zip_url      = null;
$sum_url      = null;
$manifest_url = null;
$pointer_url  = null;
$asset_names  = array();
foreach ( is_array( $payload['assets'] ?? null ) ? $payload['assets'] : array() as $asset ) {
	$name = $asset['name'] ?? '';
	$asset_names[] = $name;
	if ( $name === 'sagnis-' . $artifact . '.zip' ) { $zip_url = $asset['browser_download_url'] ?? null; }
	if ( $name === 'sagnis-' . $artifact . '.zip.sha256' ) { $sum_url = $asset['browser_download_url'] ?? null; }
	if ( $name === 'manifest.json' ) { $manifest_url = $asset['browser_download_url'] ?? null; }
	if ( $name === 'channel-pointer.json' ) { $pointer_url = $asset['browser_download_url'] ?? null; }
}
if ( $zip_url !== $expected_zip || $sum_url !== $expected_sum ) { $fail( 'required release asset URLs mismatch' ); }

if ( $expect_signed ) {
	$expected_manifest_url = "https://github.com/{$repo_slug}/releases/download/{$expected_tag}/manifest.json";
	$expected_pointer_url  = "https://github.com/{$repo_slug}/releases/download/{$expected_tag}/channel-pointer.json";
	if ( $manifest_url !== $expected_manifest_url || $pointer_url !== $expected_pointer_url ) {
		$fail( 'signed manifest.json / channel-pointer.json asset URLs mismatch' );
	}
	$expected_names = array( $zip_name = 'sagnis-' . $artifact . '.zip', $zip_name . '.sha256', 'manifest.json', 'channel-pointer.json' );
	sort( $expected_names );
	sort( $asset_names );
	if ( $asset_names !== $expected_names ) {
		$fail( 'published release asset set is not exactly the 4 expected files' );
	}
}

$build_id = '';
if ( preg_match( '/-build\.(\d{14})$/D', $artifact, $m ) ) {
	$build_id = $m[1];
	if ( 'stable' === $channel ) { $fail( 'stable artifact contains prerelease build suffix' ); }
} elseif ( 'stable' !== $channel ) {
	$fail( 'prerelease channel artifact missing build timestamp' );
}
$build_id_for_stub = $build_id;

$entry = array(
	'channel' => $channel, 'version' => $base, 'artifact_version' => $artifact, 'build_id' => $build_id,
	'tag' => $expected_tag, 'zip_url' => $expected_zip, 'checksum_url' => $expected_sum, 'sha256' => $sha,
	'notes_url' => $expected_notes, 'prerelease' => $prerelease_expected,
);
$feed = array( 'schema' => 1, 'channel' => $channel, 'latest' => $entry, 'builds' => array( $entry ) );
$best = sagnis_release_find_latest_manual( $feed, $channel );
if ( ! is_array( $best ) || $best['tag'] !== $expected_tag || $best['zip_url'] !== $expected_zip || $best['checksum_url'] !== $expected_sum ) {
	$fail( 'expected artifact not selected on its own channel feed' );
}
if ( sagnis_release_display_state( array( 'ok' => true, 'latest' => $best ) ) !== 'up-to-date' ) {
	$fail( 'just-published build should classify up-to-date for its exact build' );
}

$wrong_channel = array_merge( $entry, array( 'channel' => 'stable' === $channel ? 'alpha' : 'stable', 'tag' => 'v99.0.0', 'version' => '99.0.0', 'artifact_version' => '99.0.0' ) );
$draft_decoy = array_merge( $entry, array( 'version' => '99.0.1', 'artifact_version' => '99.0.1-build.20990101000000', 'tag' => 'v99.0.1-build.20990101000000', 'draft' => true ) );
$decoy_feed = array( 'channel' => $channel, 'builds' => array( $wrong_channel, $draft_decoy, $entry ) );
$best_decoy = sagnis_release_find_latest_manual( $decoy_feed, $channel );
if ( ! is_array( $best_decoy ) || $best_decoy['tag'] !== $expected_tag ) {
	$fail( 'cross-channel or draft decoy won discovery' );
}
if ( null !== sagnis_release_find_latest_manual( $feed, 'stable' === $channel ? 'alpha' : 'stable' ) ) {
	$fail( 'entry leaked into a different channel subscription' );
}

echo "Exact-channel manual discovery verified for {$artifact} on {$channel}" . ( $expect_signed ? ' (4 signed release assets confirmed)' : '' ) . ".\n";
