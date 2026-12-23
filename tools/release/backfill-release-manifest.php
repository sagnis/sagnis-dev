#!/usr/bin/env php
<?php
/**
 * Retroactively signs an EXISTING published release ZIP into a release_manifest and
 * uploads ONLY <artifact_version>.json to the reserved `update-metadata` prerelease mirror.
 *
 * Never rebuilds a ZIP, never edits/deletes/uploads to an official product release,
 * never overwrites an immutable mirror build manifest with different bytes.
 *
 * Usage:
 *   php tools/release/backfill-release-manifest.php \
 *     --tag=v1.0.0-build.20261223202905 --key=<0600 key file> --out-dir=<dir> [--repo=sagnis/sagnis-dev] [--dry-run]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/mirror-lib.php';
require_once __DIR__ . '/signing-lib.php';

function sagnis_backfill_release_manifest( array $opts, $runner = null, $downloader = 'sagnis_release_http_download' ) {
	$tag       = (string) ( $opts['tag'] ?? '' );
	$key_file  = (string) ( $opts['key'] ?? '' );
	$key_id    = (string) ( $opts['key_id'] ?? SAGNIS_RELEASE_DEFAULT_KEY_ID );
	$repo      = (string) ( $opts['repo'] ?? 'sagnis/sagnis-dev' );
	$out_dir   = (string) ( $opts['out_dir'] ?? '.' );
	$now_ts    = isset( $opts['now_ts'] ) ? (int) $opts['now_ts'] : time();
	$dry_run   = ! empty( $opts['dry_run'] );

	if ( in_array( $tag, array( SAGNIS_RELEASE_METADATA_TAG, 'ci-artifacts' ), true ) || ! preg_match( '/^v[^\s\/]+$/D', $tag ) ) {
		throw new InvalidArgumentException( 'Backfill tag must be an official v-prefixed product tag, never update-metadata or ci-artifacts.' );
	}
	$artifact = substr( $tag, 1 );
	if ( ! sagnis_update_is_artifact_string( $artifact ) ) {
		throw new InvalidArgumentException( 'Backfill tag does not contain a valid artifact version.' );
	}
	if ( ! preg_match( '/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/D', $repo ) ) {
		throw new InvalidArgumentException( 'Invalid repository slug.' );
	}
	$version = (string) preg_replace( '/-build\.\d{14}$/', '', $artifact );

	// Read-only lookup of the published official release metadata.
	$release = sagnis_mirror_get_release( $repo, $tag, $runner );
	if ( ! is_array( $release ) ) {
		throw new RuntimeException( 'Official release tag not found on GitHub: ' . $tag );
	}
	if ( false !== ( $release['draft'] ?? null ) || ( $release['tag_name'] ?? '' ) !== $tag ) {
		throw new RuntimeException( 'Refusing backfill for draft or mismatched release (requires draft:false and exact tag_name).' );
	}

	$zip_name = 'sagnis-' . $artifact . '.zip';
	$sum_name = $zip_name . '.sha256';
	$expected_zip_url = 'https://github.com/' . $repo . '/releases/download/' . $tag . '/' . $zip_name;
	$expected_sum_url = $expected_zip_url . '.sha256';
	$zip_asset = null;
	$sum_asset = null;
	foreach ( (array) ( $release['assets'] ?? array() ) as $asset ) {
		if ( ( $asset['name'] ?? '' ) === $zip_name ) { $zip_asset = $asset; }
		if ( ( $asset['name'] ?? '' ) === $sum_name ) { $sum_asset = $asset; }
	}
	if ( ! is_array( $zip_asset ) || ! is_array( $sum_asset ) ) {
		throw new RuntimeException( 'Official release is missing ZIP or .zip.sha256 asset.' );
	}
	if ( ( $zip_asset['browser_download_url'] ?? '' ) !== $expected_zip_url || ( $sum_asset['browser_download_url'] ?? '' ) !== $expected_sum_url ) {
		throw new RuntimeException( 'Official release asset browser_download_url does not match canonical release download URL.' );
	}

	$secret = sagnis_release_read_secret_key( $key_file );
	$tmp_dir = sagnis_release_make_temp_dir( 'sagnis-backfill-' );
	try {
		$zip_file = $tmp_dir . '/' . $zip_name;
		$sum_file = $tmp_dir . '/' . $sum_name;
		$dl_zip   = $downloader( $expected_zip_url, $zip_file );
		$dl_sum   = $downloader( $expected_sum_url, $sum_file );
		if ( 200 !== (int) ( $dl_zip['status'] ?? 0 ) || 200 !== (int) ( $dl_sum['status'] ?? 0 ) || ! is_file( $zip_file ) || ! is_file( $sum_file ) ) {
			throw new RuntimeException( 'Unable to download published ZIP and checksum anonymously.' );
		}
		$actual_sha = strtolower( hash_file( 'sha256', $zip_file ) );
		$sum_raw    = (string) file_get_contents( $sum_file );
		if ( ! preg_match( '/\b([a-f0-9]{64})\b/i', $sum_raw, $sm ) || strtolower( $sm[1] ) !== $actual_sha ) {
			throw new RuntimeException( 'Downloaded ZIP SHA-256 does not match published .zip.sha256.' );
		}
		if ( ! empty( $opts['expected_sha256'] ) && strtolower( (string) $opts['expected_sha256'] ) !== $actual_sha ) {
			throw new RuntimeException( 'Downloaded ZIP SHA-256 does not match explicitly expected digest.' );
		}
		if ( ! empty( $zip_asset['digest'] ) && is_string( $zip_asset['digest'] ) && str_starts_with( $zip_asset['digest'], 'sha256:' ) ) {
			if ( strtolower( substr( $zip_asset['digest'], 7 ) ) !== $actual_sha ) {
				throw new RuntimeException( 'Downloaded ZIP SHA-256 does not match GitHub asset digest metadata.' );
			}
		}
		$size = (int) filesize( $zip_file );
		if ( isset( $zip_asset['size'] ) && is_numeric( $zip_asset['size'] ) && (int) $zip_asset['size'] !== $size ) {
			throw new RuntimeException( 'Downloaded ZIP byte size differs from GitHub asset size metadata.' );
		}

		$meta = sagnis_release_read_zip_metadata( $zip_file );
		$bi   = $meta['build_info'];
		$build_id = (string) ( $bi['build_id'] ?? '' );
		if ( (string) ( $bi['version'] ?? '' ) !== $version || (string) ( $bi['artifact_version'] ?? '' ) !== $artifact || ! preg_match( '/^\d{14}$/D', $build_id ) ) {
			throw new RuntimeException( 'build-info.php facts in published ZIP do not match tag version/build.' );
		}
		if ( $artifact !== $version && $artifact !== $version . '-build.' . $build_id ) {
			throw new RuntimeException( 'Artifact version does not match base + build_id from build-info.php.' );
		}
		$wp_compat = (string) preg_replace( '/-src$/', '', (string) ( $bi['wp_version'] ?? '' ) );
		if ( '' !== (string) $meta['wp_compat_file'] && (string) $meta['wp_compat_file'] !== $wp_compat ) {
			throw new RuntimeException( 'build-info.php wp_version disagrees with version.php in ZIP.' );
		}

		$facts = array(
			'version'          => $version,
			'artifact_version' => $artifact,
			'build_id'         => $build_id,
			'source_commit'    => strtolower( (string) ( $bi['source_commit'] ?? '' ) ),
			'wp_compat'        => $wp_compat,
			'wp_source_tag'    => (string) preg_replace( '/^v/', '', (string) ( $bi['wp_source_tag'] ?? '' ) ),
			'wp_source_commit' => strtolower( (string) ( $bi['wp_source_commit'] ?? '' ) ),
			'gutenberg_commit' => strtolower( (string) ( $bi['gutenberg_commit'] ?? '' ) ),
			'gutenberg_digest' => (string) ( $bi['gutenberg_digest'] ?? '' ),
			'wp_db_version'    => (int) $meta['wp_db_version'],
			'requires_php'     => (string) $meta['requires_php'],
			'package_url'      => $expected_zip_url,
			'sha256'           => $actual_sha,
			'size'             => $size,
			'notes_url'        => 'https://github.com/' . $repo . '/releases/tag/' . $tag,
		);
		$change_overrides = array(
			'sagnis'    => $opts['change_sagnis'] ?? '',
			'wordpress' => $opts['change_wordpress'] ?? '',
			'gutenberg' => $opts['change_gutenberg'] ?? '',
		);
		$change = sagnis_release_classify_change( $facts, null, $change_overrides );
		$notes  = (string) ( $release['body'] ?? '' );
		if ( ! empty( $opts['notes_file'] ) && is_file( $opts['notes_file'] ) ) {
			$notes = (string) file_get_contents( $opts['notes_file'] );
		}
		$change = sagnis_release_apply_notes_change( $change, $notes );

		$sequence = isset( $opts['sequence'] ) ? (int) $opts['sequence'] : max( $now_ts, 1 );
		$payload  = sagnis_release_build_manifest_payload( $facts, $change, $sequence, $now_ts );
		$raw      = sagnis_release_sign_envelope( $payload, $secret, $key_id );
	} finally {
		unset( $secret );
		sagnis_release_remove_tree( $tmp_dir );
	}

	$out_file = rtrim( $out_dir, '/' ) . '/' . $artifact . '.json';
	sagnis_release_write_file( $out_file, $raw );
	$disk_raw = (string) file_get_contents( $out_file );
	if ( $disk_raw !== $raw ) {
		throw new RuntimeException( 'Backfilled manifest byte equality check failed after write.' );
	}
	$verified = sagnis_release_require_valid( sagnis_update_verify_release_manifest( $disk_raw ) );
	if ( $verified['sha256'] !== $payload['sha256'] || $verified['size'] !== $payload['size'] ) {
		throw new RuntimeException( 'Backfilled manifest checksum/size verification mismatch.' );
	}

	$mirror_result = null;
	if ( ! $dry_run ) {
		$mirror_result = sagnis_mirror_upload_build_manifest( $repo, $out_file, $artifact, $runner );
	}

	return array(
		'dry_run'      => $dry_run,
		'manifest_file' => $out_file,
		'manifest'     => $verified,
		'mirror'       => $mirror_result,
	);
}

if ( realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	try {
		$raw = getopt( '', array( 'tag:', 'key:', 'key-id::', 'repo::', 'out-dir:', 'expected-sha256::', 'sequence::', 'change-sagnis::', 'change-wordpress::', 'change-gutenberg::', 'notes-file::', 'dry-run::', 'trusted-keys::', 'now-ts::' ) );
		sagnis_release_apply_trusted_keys_option( $raw['trusted-keys'] ?? null );
		$opts = array(
			'tag'             => $raw['tag'] ?? '',
			'key'             => $raw['key'] ?? '',
			'key_id'          => ! empty( $raw['key-id'] ) ? $raw['key-id'] : SAGNIS_RELEASE_DEFAULT_KEY_ID,
			'repo'            => ! empty( $raw['repo'] ) ? $raw['repo'] : 'sagnis/sagnis-dev',
			'out_dir'         => ! empty( $raw['out-dir'] ) ? $raw['out-dir'] : '.',
			'expected_sha256' => $raw['expected-sha256'] ?? '',
			'change_sagnis'   => $raw['change-sagnis'] ?? '',
			'change_wordpress' => $raw['change-wordpress'] ?? '',
			'change_gutenberg' => $raw['change-gutenberg'] ?? '',
			'notes_file'      => $raw['notes-file'] ?? '',
			'dry_run'         => isset( $raw['dry-run'] ) && ! in_array( (string) $raw['dry-run'], array( '', '0', 'false' ), true ),
		);
		if ( isset( $raw['sequence'] ) && '' !== $raw['sequence'] ) { $opts['sequence'] = (int) $raw['sequence']; }
		if ( isset( $raw['now-ts'] ) && '' !== $raw['now-ts'] ) { $opts['now_ts'] = (int) $raw['now-ts']; }
		$res = sagnis_backfill_release_manifest( $opts );
		echo json_encode( array(
			'dry_run'         => $res['dry_run'],
			'manifest_file'   => $res['manifest_file'],
			'artifact_version' => $res['manifest']['artifact_version'],
			'sha256'          => $res['manifest']['sha256'],
			'mirror'          => $res['mirror'],
		), JSON_UNESCAPED_SLASHES ) . "\n";
		exit( 0 );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'backfill-release-manifest failed: ' . $e->getMessage() . "\n" );
		exit( 1 );
	}
}
