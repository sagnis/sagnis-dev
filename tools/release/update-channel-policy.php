#!/usr/bin/env php
<?php
/**
 * Signs a new channel_pointer policy update from verified prior pointer(s) without
 * rebuilding ZIPs, creating product tags/releases, or modifying immutable build manifests.
 *
 * Use cases: yanking a build (`--yank=<full-artifact_version>`), raising
 * `minimum_safe_sequence` / `minimum_safe_version`, or retargeting a channel to an
 * already-signed immutable build (`--target-manifest=<manifest.json>`).
 *
 * Prior pointers and optional target manifest are ALWAYS signature- and schema-verified
 * with pinned public keys before policy is carried forward. Prior `yanked_builds` are
 * always union-carried (never silently cleared), `minimum_safe_sequence` never decreases,
 * and `minimum_safe_version` never decreases. Sequence is strictly higher than any prior
 * pointer sequence and expires_at is issued_at + 14 days.
 *
 * Usage:
 *   php tools/release/update-channel-policy.php \
 *     --prior=<prior-pointer.json> [--prior=<another-source.json|https-url>] \
 *     --key=<0600-private-key.b64> [--key-id=sagnis-primary-2026] \
 *     [--yank=<artifact_version>]... [--minimum-safe-sequence=<int>] \
 *     [--minimum-safe-version=<X.Y.Z>] [--target-manifest=<manifest.json>] \
 *     [--sequence=<int>] [--out=<channel-pointer.json>] [--now-ts=<int>]
 *
 * Private key is read ONLY from a 0600 non-symlink file path, never argv or env.
 *
 * @package Sagnis
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/signing-lib.php';

/**
 * Pure/library policy update signer. Returns verified payload, envelope file path, and pointer key.
 *
 * Options:
 * - prior (string[]|string): local file paths (or allowlisted https URLs) of prior pointers.
 * - key (string): 0600 base64 private key file.
 * - key_id (string): key ID for envelope (default sagnis-primary-2026; recovery uses sagnis-recovery-2026).
 * - yank (string[]): additional full artifact strings to yank (unioned with prior yanks).
 * - minimum_safe_sequence (int|null): new floor for minimum_safe_sequence (max with prior).
 * - minimum_safe_version (string|null): new floor for minimum_safe_version (max with prior).
 * - target_manifest (string|null): optional local signed release_manifest JSON path to retarget to.
 * - sequence (int|null): optional explicit sequence (must be strictly > max prior sequence).
 * - out (string|null): output file path (default <pointer-key>-latest.json in out_dir or cwd).
 * - out_dir (string|null): output directory when out omitted.
 * - now_ts (int|null): injectable Unix timestamp for deterministic tests.
 * - trusted_keys (array|null): in-process unit test key map seam (never exposed as CLI flag).
 */
function sagnis_update_channel_policy_sign( array $opts ) {
	$prior_list = $opts['prior'] ?? array();
	if ( is_string( $prior_list ) ) {
		$prior_list = array( $prior_list );
	}
	if ( ! is_array( $prior_list ) || array() === $prior_list ) {
		throw new InvalidArgumentException( 'At least one --prior signed channel pointer source is required.' );
	}

	$key_file = (string) ( $opts['key'] ?? '' );
	$key_id   = ! empty( $opts['key_id'] ) ? (string) $opts['key_id'] : SAGNIS_RELEASE_DEFAULT_KEY_ID;
	if ( ! sagnis_release_key_id_valid( $key_id ) ) {
		throw new InvalidArgumentException( 'Invalid key_id format.' );
	}
	$now_ts = isset( $opts['now_ts'] ) ? (int) $opts['now_ts'] : time();

	$added_yanks = array_values( (array) ( $opts['yank'] ?? array() ) );
	foreach ( $added_yanks as $yb ) {
		if ( ! sagnis_update_is_artifact_string( $yb ) ) {
			throw new InvalidArgumentException( 'Every --yank value must be a full artifact version (<base> or <base>-build.<14 digits>).' );
		}
	}

	$min_seq_opt = isset( $opts['minimum_safe_sequence'] ) ? (int) $opts['minimum_safe_sequence'] : 0;
	if ( $min_seq_opt < 0 ) {
		throw new InvalidArgumentException( '--minimum-safe-sequence must be >= 0.' );
	}
	$min_ver_opt = isset( $opts['minimum_safe_version'] ) ? (string) $opts['minimum_safe_version'] : null;
	if ( null !== $min_ver_opt && '' !== $min_ver_opt && ! sagnis_update_is_base_version( $min_ver_opt ) ) {
		throw new InvalidArgumentException( '--minimum-safe-version must be strict base SemVer X.Y.Z.' );
	}
	$min_ver_opt = ( null !== $min_ver_opt && '' !== $min_ver_opt ) ? $min_ver_opt : null;

	$key_filter = null;
	if ( isset( $opts['trusted_keys'] ) && is_array( $opts['trusted_keys'] ) && ! empty( $opts['trusted_keys'] ) ) {
		$extra_keys = $opts['trusted_keys'];
		$key_filter = static function ( $default ) use ( $extra_keys ) {
			return array_merge( is_array( $default ) ? $default : array(), $extra_keys );
		};
		add_filter( 'sagnis.update_trusted_keys', $key_filter, 10, 1 );
	}

	try {
		$sources = array();
		foreach ( $prior_list as $src ) {
			if ( ! is_string( $src ) || '' === $src ) {
				throw new InvalidArgumentException( 'Invalid empty --prior source.' );
			}
			if ( str_starts_with( $src, 'https://' ) ) {
				$allowed_site = sagnis_update_is_allowed_https_url( $src, array( 'sagnis.org', 'www.sagnis.org' ) );
				$mirror_path  = '/sagnis/sagnis-dev/releases/download/' . SAGNIS_RELEASE_METADATA_TAG . '/';
				$allowed_mir  = sagnis_update_is_allowed_https_url( $src, array( 'github.com' ) ) && str_starts_with( (string) parse_url( $src, PHP_URL_PATH ), $mirror_path ) && str_ends_with( $src, '.json' );
				if ( ! $allowed_site && ! $allowed_mir ) {
					throw new InvalidArgumentException( 'Remote --prior URL is not an allowlisted sagnis.org or update-metadata mirror URL.' );
				}
			} elseif ( str_contains( $src, '://' ) ) {
				throw new InvalidArgumentException( '--prior URLs must use https://.' );
			}
			$sources[] = $src;
		}

		$collected = sagnis_release_collect_prior_pointers( $sources, array(
			'fetcher'       => 'sagnis_release_http_get',
			'allow_expired' => true, // Safe rollover: signature + full schema still verified.
			'now_ts'        => $now_ts,
		) );
		$priors = $collected['pointers'];
		if ( array() === $priors ) {
			throw new RuntimeException( 'No verified prior pointer could be loaded; refusing to reset sequence or yanks.' );
		}

		$channel = null;
		$line    = null;
		$prev_seq = 0;
		$min_safe_seq = 0;
		$min_safe_ver = null;
		$yanked = array();

		foreach ( $priors as $pp ) {
			if ( null === $channel ) {
				$channel = $pp['channel'];
				$line    = isset( $pp['line'] ) && '' !== $pp['line'] ? $pp['line'] : null;
			} elseif ( $pp['channel'] !== $channel || (string) ( $pp['line'] ?? '' ) !== (string) ( $line ?? '' ) ) {
				throw new RuntimeException( 'All --prior pointers must belong to the same channel and line.' );
			}
			$prev_seq     = max( $prev_seq, (int) $pp['sequence'] );
			$min_safe_seq = max( $min_safe_seq, (int) ( $pp['minimum_safe_sequence'] ?? 0 ) );
			foreach ( (array) $pp['yanked_builds'] as $yb ) { $yanked[] = $yb; }
			if ( ! empty( $pp['minimum_safe_version'] ) ) {
				if ( null === $min_safe_ver || version_compare( $pp['minimum_safe_version'], $min_safe_ver, '>' ) ) {
					$min_safe_ver = $pp['minimum_safe_version'];
				}
			}
		}

		foreach ( $added_yanks as $yb ) { $yanked[] = $yb; }
		$yanked = array_values( array_unique( $yanked ) );
		sort( $yanked, SORT_STRING );

		$min_safe_seq = max( $min_safe_seq, $min_seq_opt );
		if ( null !== $min_ver_opt ) {
			$min_safe_ver = null === $min_safe_ver || version_compare( $min_ver_opt, $min_safe_ver, '>' ) ? $min_ver_opt : $min_safe_ver;
		}

		// Highest-sequence prior determines default target when priors differ.
		$primary = $priors[0];
		foreach ( $priors as $pp ) {
			if ( (int) $pp['sequence'] > (int) $primary['sequence'] ) { $primary = $pp; }
		}
		$target = array( 'channel' => $channel );
		$target['version']          = (string) $primary['version'];
		$target['artifact_version'] = (string) $primary['artifact_version'];
		$target['build_id']         = (string) $primary['build_id'];
		if ( null !== $line ) {
			$target['line'] = $line;
		}

		if ( ! empty( $opts['target_manifest'] ) ) {
			$tm_path = (string) $opts['target_manifest'];
			if ( ! is_file( $tm_path ) || ! is_readable( $tm_path ) ) {
				throw new InvalidArgumentException( '--target-manifest file is missing or unreadable.' );
			}
			$tm_payload = sagnis_release_require_valid( sagnis_update_verify_release_manifest( (string) file_get_contents( $tm_path ), $now_ts ) );
			$target['version']          = (string) $tm_payload['version'];
			$target['artifact_version'] = (string) $tm_payload['artifact_version'];
			$target['build_id']         = (string) $tm_payload['build_id'];
			if ( in_array( $target['artifact_version'], $yanked, true ) ) {
				throw new RuntimeException( 'Target artifact is in yanked_builds; refusing to point a channel at a yanked build.' );
			}
		} elseif ( in_array( $target['artifact_version'], $added_yanks, true ) ) {
			// Pure policy yank of the current target is allowed (clients mark installed/target unavailable),
			// but pointer target itself is left unchanged unless --target-manifest moves it to a safe build.
		}

		$policy = array(
			'prev_sequence'         => $prev_seq,
			'minimum_safe_sequence' => $min_safe_seq,
			'yanked_builds'         => $yanked,
			'minimum_safe_version'  => $min_safe_ver,
		);
		$payload = sagnis_release_build_pointer_payload( $target, $policy, $now_ts );
		if ( isset( $opts['sequence'] ) && null !== $opts['sequence'] && '' !== $opts['sequence'] ) {
			$explicit_seq = (int) $opts['sequence'];
			if ( $explicit_seq <= $prev_seq || $explicit_seq < $min_safe_seq ) {
				throw new InvalidArgumentException( 'Explicit --sequence must be strictly greater than prior sequence and >= minimum_safe_sequence.' );
			}
			$payload['sequence'] = $explicit_seq;
		}
		if ( $payload['sequence'] <= $prev_seq ) {
			throw new RuntimeException( 'Computed sequence did not increase over prior sequence.' );
		}
		// Validate minimum_safe_sequence never exceeds sequence (clients block otherwise).
		if ( $min_safe_seq > $payload['sequence'] ) {
			throw new RuntimeException( 'minimum_safe_sequence cannot exceed new pointer sequence.' );
		}
		$payload = sagnis_release_require_valid( sagnis_update_validate_channel_pointer_payload( $payload, $now_ts ) );

		$secret = sagnis_release_read_secret_key( $key_file );
		try {
			$raw = sagnis_release_sign_envelope( $payload, $secret, $key_id );
		} finally {
			unset( $secret );
		}

		$pointer_key = sagnis_release_pointer_key_from_payload( $payload );
		$out_file    = ! empty( $opts['out'] )
			? (string) $opts['out']
			: rtrim( (string) ( $opts['out_dir'] ?? getcwd() ), '/\\' ) . '/' . $pointer_key . '-latest.json';
		sagnis_release_write_file( $out_file, $raw );

		// Strict non-expired verification of the written file (throws WP_Error-derived RuntimeException on failure).
		$verified_disk = sagnis_release_require_valid( sagnis_update_verify_channel_pointer( (string) file_get_contents( $out_file ), $now_ts ) );
		if ( $verified_disk['sequence'] !== $payload['sequence'] ) {
			throw new RuntimeException( 'Written pointer failed post-write sequence verification.' );
		}

		return array(
			'file'         => $out_file,
			'pointer_key'  => $pointer_key,
			'payload'      => $verified_disk,
			'prev_sequence' => $prev_seq,
		);
	} finally {
		if ( null !== $key_filter && function_exists( 'remove_filter' ) ) {
			remove_filter( 'sagnis.update_trusted_keys', $key_filter, 10 );
		}
	}
}

if ( realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	try {
		$long = array(
			'prior:', 'key:', 'key-id::', 'yank:', 'minimum-safe-sequence::',
			'minimum-safe-version::', 'target-manifest::', 'sequence::', 'out::', 'out-dir::', 'now-ts::',
		);
		$raw = getopt( '', $long );
		$list_opt = static function ( $v ) {
			if ( null === $v || false === $v ) { return array(); }
			return is_array( $v ) ? array_values( $v ) : array( $v );
		};
		$opts = array(
			'prior' => $list_opt( $raw['prior'] ?? null ),
			'key'   => $raw['key'] ?? '',
		);
		if ( ! empty( $raw['key-id'] ) ) { $opts['key_id'] = $raw['key-id']; }
		if ( isset( $raw['yank'] ) ) { $opts['yank'] = $list_opt( $raw['yank'] ); }
		if ( isset( $raw['minimum-safe-sequence'] ) && '' !== $raw['minimum-safe-sequence'] ) { $opts['minimum_safe_sequence'] = (int) $raw['minimum-safe-sequence']; }
		if ( isset( $raw['minimum-safe-version'] ) && '' !== $raw['minimum-safe-version'] ) { $opts['minimum_safe_version'] = $raw['minimum-safe-version']; }
		if ( ! empty( $raw['target-manifest'] ) ) { $opts['target_manifest'] = $raw['target-manifest']; }
		if ( isset( $raw['sequence'] ) && '' !== $raw['sequence'] ) { $opts['sequence'] = (int) $raw['sequence']; }
		if ( ! empty( $raw['out'] ) ) { $opts['out'] = $raw['out']; }
		if ( ! empty( $raw['out-dir'] ) ) { $opts['out_dir'] = $raw['out-dir']; }
		if ( isset( $raw['now-ts'] ) && '' !== $raw['now-ts'] ) { $opts['now_ts'] = (int) $raw['now-ts']; }

		$res = sagnis_update_channel_policy_sign( $opts );
		echo json_encode( array(
			'channel_pointer' => $res['file'],
			'pointer_key'     => $res['pointer_key'],
			'sequence'        => $res['payload']['sequence'],
			'prev_sequence'   => $res['prev_sequence'],
			'artifact_version' => $res['payload']['artifact_version'],
			'yanked_builds'   => $res['payload']['yanked_builds'],
			'minimum_safe_sequence' => $res['payload']['minimum_safe_sequence'],
			'minimum_safe_version'  => $res['payload']['minimum_safe_version'] ?? null,
			'expires_at'      => $res['payload']['expires_at'],
		), JSON_UNESCAPED_SLASHES ) . "\n";
		exit( 0 );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'update-channel-policy failed: ' . $e->getMessage() . "\n" );
		exit( 1 );
	}
}
