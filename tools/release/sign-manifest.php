#!/usr/bin/env php
<?php
/**
 * Builds and signs release_manifest (manifest.json) and channel_pointer (channel-pointer.json)
 * for an official release from the real built ZIP and verified prior pointers.
 *
 * Usage:
 *   php tools/release/sign-manifest.php \
 *     --zip=dist/sagnis-<artifact>.zip --checksum=<zip>.sha256 --key=<0600 key file> \
 *     --tag=<full-tag> --channel=<alpha|beta|stable> --repo=sagnis/sagnis-dev --out-dir=<dir> \
 *     [--key-id=sagnis-primary-2026] [--prior-pointer=<file|url>]... [--prior-url=<https url>]... \
 *     [--prior-manifest=<file|url>] [--line=<X.Y>] [--sequence=<int>] [--change-*=<bump>]
 *
 * Private key is read ONLY from a 0600 file path, never argv or environment.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/signing-lib.php';

/**
 * Core pure/filesystem signing routine (unit-testable with throwaway keys).
 */
function sagnis_sign_release_assets( array $opts, $fetcher = 'sagnis_release_http_get' ) {
	$zip_path      = (string) ( $opts['zip'] ?? '' );
	$checksum_path = (string) ( $opts['checksum'] ?? '' );
	$key_file      = (string) ( $opts['key'] ?? '' );
	$key_id        = (string) ( $opts['key_id'] ?? SAGNIS_RELEASE_DEFAULT_KEY_ID );
	$tag           = (string) ( $opts['tag'] ?? '' );
	$channel       = (string) ( $opts['channel'] ?? '' );
	$repo          = (string) ( $opts['repo'] ?? 'sagnis/sagnis-dev' );
	$out_dir       = (string) ( $opts['out_dir'] ?? '.' );
	$now_ts        = isset( $opts['now_ts'] ) ? (int) $opts['now_ts'] : time();

	if ( ! preg_match( '/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/D', $repo ) ) {
		throw new InvalidArgumentException( 'Invalid GitHub repository slug.' );
	}
	if ( ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		throw new InvalidArgumentException( 'Channel must be alpha, beta, or stable.' );
	}
	if ( ! str_starts_with( $tag, 'v' ) || 1 !== preg_match( '/^v[^\s\/]+$/D', $tag ) ) {
		throw new InvalidArgumentException( 'Tag must be a full release tag starting with v.' );
	}
	$artifact_from_tag = substr( $tag, 1 );
	if ( ! sagnis_update_is_artifact_string( $artifact_from_tag ) ) {
		throw new InvalidArgumentException( 'Tag artifact version is invalid.' );
	}

	$secret = sagnis_release_read_secret_key( $key_file );
	try {
		if ( ! is_file( $zip_path ) || ! is_file( $checksum_path ) ) {
			throw new InvalidArgumentException( 'ZIP or checksum file missing.' );
		}
		$sha256 = strtolower( hash_file( 'sha256', $zip_path ) );
		$size   = (int) filesize( $zip_path );
		if ( $size <= 0 || 64 !== strlen( $sha256 ) ) {
			throw new RuntimeException( 'Unable to compute ZIP size or SHA-256.' );
		}
		$sum_raw = (string) file_get_contents( $checksum_path );
		if ( ! preg_match( '/\b([a-f0-9]{64})\b/i', $sum_raw, $sm ) || strtolower( $sm[1] ) !== $sha256 ) {
			throw new RuntimeException( 'ZIP SHA-256 does not match checksum file.' );
		}

		$meta      = sagnis_release_read_zip_metadata( $zip_path );
		$bi        = $meta['build_info'];
		$version   = (string) ( $opts['version'] ?? $bi['version'] ?? '' );
		$build_id  = (string) ( $opts['build_id'] ?? $bi['build_id'] ?? '' );
		$commit    = strtolower( (string) ( $opts['commit'] ?? $bi['source_commit'] ?? '' ) );

		if ( (string) ( $bi['version'] ?? '' ) !== $version || (string) ( $bi['artifact_version'] ?? '' ) !== $artifact_from_tag ) {
			throw new RuntimeException( 'ZIP build-info version/artifact_version disagrees with tag or expected version.' );
		}
		if ( (string) ( $bi['build_id'] ?? '' ) !== $build_id || ! preg_match( '/^\d{14}$/D', $build_id ) ) {
			throw new RuntimeException( 'ZIP build-info build_id is invalid or disagrees with expected build_id.' );
		}
		if ( $artifact_from_tag !== $version && $artifact_from_tag !== $version . '-build.' . $build_id ) {
			throw new RuntimeException( 'Artifact version does not match base version + build_id.' );
		}
		if ( 'stable' === $channel && $artifact_from_tag === $version && '' !== $meta['wp_compat_file'] && ! sagnis_update_is_base_version( $version ) ) {
			throw new RuntimeException( 'Stable artifact version must be base X.Y.Z.' );
		}
		if ( ! sagnis_update_is_hex_sha( $commit ) || ( ! empty( $bi['source_commit'] ) && strtolower( (string) $bi['source_commit'] ) !== $commit ) ) {
			throw new RuntimeException( 'Source commit is invalid or disagrees with ZIP build-info.' );
		}

		$root      = dirname( __DIR__, 2 );
		$baseline  = json_decode( (string) file_get_contents( $opts['baseline'] ?? $root . '/wordpress-baseline.json' ), true );
		$pkg_json  = json_decode( (string) file_get_contents( $opts['package_json'] ?? $root . '/package.json' ), true );
		if ( ! is_array( $baseline ) ) {
			throw new RuntimeException( 'Baseline JSON metadata could not be read.' );
		}
		$wp_compat = (string) ( $opts['wp_compat'] ?? $baseline['version'] ?? '' );
		$wp_compat_file = (string) $meta['wp_compat_file'];
		$bi_wp     = (string) preg_replace( '/-src$/', '', (string) ( $bi['wp_version'] ?? '' ) );
		if ( '' !== $wp_compat_file && $wp_compat_file !== $wp_compat ) {
			throw new RuntimeException( 'ZIP wp_version does not match baseline compatibility version.' );
		}
		if ( '' !== $bi_wp && $bi_wp !== $wp_compat ) {
			throw new RuntimeException( 'build-info.php wp_version does not match baseline compatibility version.' );
		}
		$wp_source_tag    = (string) preg_replace( '/^v/', '', (string) ( $bi['wp_source_tag'] ?? $baseline['tag'] ?? '' ) );
		$wp_source_commit = strtolower( (string) ( $bi['wp_source_commit'] ?? $baseline['commit'] ?? '' ) );
		if ( isset( $baseline['tag'] ) && $wp_source_tag !== (string) $baseline['tag'] ) {
			throw new RuntimeException( 'build-info wp_source_tag disagrees with baseline metadata.' );
		}
		if ( isset( $baseline['commit'] ) && $wp_source_commit !== strtolower( (string) $baseline['commit'] ) ) {
			throw new RuntimeException( 'build-info wp_source_commit disagrees with baseline metadata.' );
		}

		$gutenberg_commit = strtolower( (string) ( $bi['gutenberg_commit'] ?? $pkg_json['gutenberg']['sha'] ?? '' ) );
		$gutenberg_digest = (string) ( $bi['gutenberg_digest'] ?? $pkg_json['gutenberg']['digest'] ?? '' );
		if ( isset( $pkg_json['gutenberg']['sha'] ) && $gutenberg_commit !== strtolower( (string) $pkg_json['gutenberg']['sha'] ) ) {
			throw new RuntimeException( 'build-info gutenberg_commit disagrees with package.json lock.' );
		}
		if ( isset( $pkg_json['gutenberg']['digest'] ) && $gutenberg_digest !== (string) $pkg_json['gutenberg']['digest'] ) {
			throw new RuntimeException( 'build-info gutenberg_digest disagrees with package.json lock.' );
		}

		// Collect verified prior pointers from local files and/or unauthenticated HTTPS URLs.
		$sources = array();
		foreach ( (array) ( $opts['prior_pointers'] ?? array() ) as $p ) { $sources[] = $p; }
		foreach ( (array) ( $opts['prior_urls'] ?? array() ) as $u ) { $sources[] = $u; }
		$collected = sagnis_release_collect_prior_pointers(
			$sources,
			array( 'fetcher' => $fetcher, 'allow_expired' => true, 'now_ts' => $now_ts )
		);
		$prior_pointers = $collected['pointers'];
		// Never carry yanks/sequence from a pointer for another channel or line when sources were explicit.
		$prev_seq          = 0;
		$yanked            = array();
		$min_safe_seq      = (int) ( $opts['minimum_safe_sequence'] ?? 0 );
		$min_safe_version  = null;
		$top_prior         = null;
		foreach ( $prior_pointers as $pp ) {
			if ( $pp['channel'] !== $channel ) {
				throw new RuntimeException( 'Prior pointer channel mismatch: refusing cross-channel sequence/yank carry-over.' );
			}
			$expected_key = sagnis_release_pointer_key_from_payload( $pp );
			if ( ! empty( $opts['line'] ) && ( 'stable-' . $opts['line'] !== $expected_key && 'stable' !== $expected_key ) ) {
				throw new RuntimeException( 'Prior pointer line mismatch.' );
			}
			$prev_seq     = max( $prev_seq, (int) $pp['sequence'] );
			$min_safe_seq = max( $min_safe_seq, (int) ( $pp['minimum_safe_sequence'] ?? 0 ) );
			foreach ( (array) ( $pp['yanked_builds'] ?? array() ) as $yb ) { $yanked[] = $yb; }
			if ( ! empty( $pp['minimum_safe_version'] ) && ( null === $min_safe_version || version_compare( $pp['minimum_safe_version'], $min_safe_version, '>' ) ) ) {
				$min_safe_version = $pp['minimum_safe_version'];
			}
			if ( null === $top_prior || (int) $pp['sequence'] > (int) $top_prior['sequence'] ) {
				$top_prior = $pp;
			}
		}
		foreach ( (array) ( $opts['yank'] ?? array() ) as $yb ) { $yanked[] = $yb; }

		// Prior manifest for change bump classification: explicit file/URL wins; else best-effort verified website manifest.
		$prior_manifest = null;
		if ( ! empty( $opts['prior_manifest'] ) ) {
			$prior_manifest = sagnis_release_load_prior_manifest( $opts['prior_manifest'], $fetcher );
		} elseif ( is_array( $top_prior ) && ! empty( $top_prior['manifest_url'] ) ) {
			try {
				$prior_manifest = sagnis_release_load_prior_manifest( $top_prior['manifest_url'], $fetcher );
			} catch ( Throwable $e ) {
				$prior_manifest = null; // No verified prior manifest reachable: fall back to conservative default bumps.
			}
		}

		$package_url = 'https://github.com/' . $repo . '/releases/download/' . $tag . '/sagnis-' . $artifact_from_tag . '.zip';
		$notes_url   = 'https://github.com/' . $repo . '/releases/tag/' . $tag;
		$facts       = array(
			'version'          => $version,
			'artifact_version' => $artifact_from_tag,
			'build_id'         => $build_id,
			'source_commit'    => $commit,
			'wp_compat'        => $wp_compat,
			'wp_source_tag'    => $wp_source_tag,
			'wp_source_commit' => $wp_source_commit,
			'gutenberg_commit' => $gutenberg_commit,
			'gutenberg_digest' => $gutenberg_digest,
			'wp_db_version'    => (int) $meta['wp_db_version'],
			'requires_php'     => (string) $meta['requires_php'],
			'package_url'      => $package_url,
			'sha256'           => $sha256,
			'size'             => $size,
			'notes_url'        => $notes_url,
		);
		$change_overrides = array(
			'sagnis'    => $opts['change_sagnis'] ?? '',
			'wordpress' => $opts['change_wordpress'] ?? '',
			'gutenberg' => $opts['change_gutenberg'] ?? '',
		);
		$change = sagnis_release_classify_change( $facts, $prior_manifest, $change_overrides );
		if ( isset( $opts['notes_file'] ) && is_file( $opts['notes_file'] ) ) {
			$change = sagnis_release_apply_notes_change( $change, (string) file_get_contents( $opts['notes_file'] ) );
		}

		$manifest_sequence = isset( $opts['sequence'] ) ? (int) $opts['sequence'] : $now_ts;
		$manifest_payload  = sagnis_release_build_manifest_payload( $facts, $change, $manifest_sequence, $now_ts );
		$target            = array(
			'channel'          => $channel,
			'version'          => $manifest_payload['version'],
			'artifact_version' => $manifest_payload['artifact_version'],
			'build_id'         => $manifest_payload['build_id'],
		);
		if ( ! empty( $opts['line'] ) ) {
			if ( 'stable' !== $channel || ! preg_match( '/^\d+\.\d+$/D', (string) $opts['line'] ) ) {
				throw new InvalidArgumentException( '--line is allowed only on stable channel with X.Y format.' );
			}
			$target['line'] = (string) $opts['line'];
		}
		$policy = array(
			'prev_sequence'        => $prev_seq,
			'minimum_safe_sequence' => $min_safe_seq,
			'yanked_builds'        => $yanked,
			'minimum_safe_version' => $min_safe_version,
		);
		$pointer_payload = sagnis_release_build_pointer_payload( $target, $policy, $now_ts );

		$manifest_raw = sagnis_release_sign_envelope( $manifest_payload, $secret, $key_id );
		$pointer_raw  = sagnis_release_sign_envelope( $pointer_payload, $secret, $key_id );
	} finally {
		unset( $secret );
	}

	$manifest_file = rtrim( $out_dir, '/' ) . '/manifest.json';
	$pointer_file  = rtrim( $out_dir, '/' ) . '/channel-pointer.json';
	sagnis_release_write_file( $manifest_file, $manifest_raw );
	sagnis_release_write_file( $pointer_file, $pointer_raw );

	// Immediate post-write verification using sagnis_update_verify_* with pinned/trusted keys.
	$disk_manifest = (string) file_get_contents( $manifest_file );
	$disk_pointer  = (string) file_get_contents( $pointer_file );
	if ( $disk_manifest !== $manifest_raw || $disk_pointer !== $pointer_raw ) {
		throw new RuntimeException( 'Signed output byte comparison failed after write.' );
	}
	$verified_manifest = sagnis_release_require_valid( sagnis_update_verify_release_manifest( $disk_manifest ) );
	$verified_pointer  = sagnis_release_require_valid( sagnis_update_verify_channel_pointer( $disk_pointer, $now_ts ) );
	foreach ( array( 'version', 'artifact_version', 'build_id' ) as $k ) {
		if ( $verified_manifest[ $k ] !== $verified_pointer[ $k ] ) {
			throw new RuntimeException( 'Signed manifest and pointer disagree on ' . $k . '.' );
		}
	}
	if ( $verified_pointer['channel'] !== $channel || $verified_pointer['stage'] !== $channel || $verified_pointer['sequence'] <= $prev_seq ) {
		throw new RuntimeException( 'Signed pointer channel or sequence invariant failed.' );
	}

	return array(
		'manifest_file' => $manifest_file,
		'pointer_file'  => $pointer_file,
		'manifest'      => $verified_manifest,
		'pointer'       => $verified_pointer,
		'prev_sequence' => $prev_seq,
	);
}

if ( realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	try {
		$long = array(
			'zip:', 'checksum:', 'key:', 'key-id::', 'tag:', 'channel:', 'repo::', 'out-dir::',
			'version::', 'build-id::', 'commit::', 'wp-compat::', 'baseline::', 'package-json::',
			'prior-pointer::', 'prior-url::', 'prior-manifest::', 'line::', 'sequence::',
			'yank::', 'minimum-safe-sequence::', 'change-sagnis::', 'change-wordpress::', 'change-gutenberg::',
			'notes-file::', 'trusted-keys::', 'now-ts::',
		);
		$raw = getopt( '', $long );
		$list_opt = static function ( $v ) {
			if ( null === $v || false === $v ) { return array(); }
			return is_array( $v ) ? array_values( $v ) : array( $v );
		};
		sagnis_release_apply_trusted_keys_option( $raw['trusted-keys'] ?? null );
		$opts = array(
			'zip'                 => $raw['zip'] ?? '',
			'checksum'            => $raw['checksum'] ?? '',
			'key'                 => $raw['key'] ?? '',
			'key_id'              => ! empty( $raw['key-id'] ) ? $raw['key-id'] : SAGNIS_RELEASE_DEFAULT_KEY_ID,
			'tag'                 => $raw['tag'] ?? '',
			'channel'             => $raw['channel'] ?? '',
			'repo'                => ! empty( $raw['repo'] ) ? $raw['repo'] : 'sagnis/sagnis-dev',
			'out_dir'             => ! empty( $raw['out-dir'] ) ? $raw['out-dir'] : '.',
			'prior_pointers'      => $list_opt( $raw['prior-pointer'] ?? null ),
			'prior_urls'          => $list_opt( $raw['prior-url'] ?? null ),
			'prior_manifest'      => is_string( $raw['prior-manifest'] ?? null ) ? $raw['prior-manifest'] : '',
			'line'                => is_string( $raw['line'] ?? null ) ? $raw['line'] : '',
			'yank'                => $list_opt( $raw['yank'] ?? null ),
			'change_sagnis'       => is_string( $raw['change-sagnis'] ?? null ) ? $raw['change-sagnis'] : '',
			'change_wordpress'    => is_string( $raw['change-wordpress'] ?? null ) ? $raw['change-wordpress'] : '',
			'change_gutenberg'   => is_string( $raw['change-gutenberg'] ?? null ) ? $raw['change-gutenberg'] : '',
			'notes_file'          => is_string( $raw['notes-file'] ?? null ) ? $raw['notes-file'] : '',
		);
		foreach ( array( 'version', 'build_id', 'commit', 'wp_compat', 'baseline', 'package_json' ) as $k ) {
			$opt_key = str_replace( '_', '-', $k );
			if ( isset( $raw[ $opt_key ] ) && is_string( $raw[ $opt_key ] ) && '' !== $raw[ $opt_key ] ) {
				$opts[ $k ] = $raw[ $opt_key ];
			}
		}
		if ( isset( $raw['sequence'] ) && '' !== $raw['sequence'] ) { $opts['sequence'] = (int) $raw['sequence']; }
		if ( isset( $raw['minimum-safe-sequence'] ) && '' !== $raw['minimum-safe-sequence'] ) { $opts['minimum_safe_sequence'] = (int) $raw['minimum-safe-sequence']; }
		if ( isset( $raw['now-ts'] ) && '' !== $raw['now-ts'] ) { $opts['now_ts'] = (int) $raw['now-ts']; }

		$result = sagnis_sign_release_assets( $opts );
		echo json_encode( array(
			'manifest'         => $result['manifest_file'],
			'channel_pointer'  => $result['pointer_file'],
			'artifact_version' => $result['manifest']['artifact_version'],
			'channel'          => $result['pointer']['channel'],
			'sequence'         => $result['pointer']['sequence'],
			'prev_sequence'    => $result['prev_sequence'],
			'sha256'           => $result['manifest']['sha256'],
			'size'             => $result['manifest']['size'],
		), JSON_UNESCAPED_SLASHES ) . "\n";
		exit( 0 );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'sign-manifest failed: ' . $e->getMessage() . "\n" );
		exit( 1 );
	}
}
