#!/usr/bin/env php
<?php
/**
 * Renews active signed channel pointers without rebuilding ZIPs or creating product tags/releases.
 *
 * Reads verified prior pointers from sagnis.org and/or update-metadata mirror, carries
 * target IDs, manifest_url, and policy (yanks union + minimum_safe_*), sets
 * sequence = max(time(), prev_sequence + 1), fresh issued_at and expires_at = +14d, and
 * uploads ONLY <pointer-key>-latest.json to the update-metadata mirror.
 *
 * Safe rollover policy: an expired prior pointer still has its signature and full
 * schema verified (via allow_expired helper); runtime verifier defaults are unchanged.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/mirror-lib.php';
require_once __DIR__ . '/signing-lib.php';

function sagnis_refresh_channel_pointers( array $opts, $runner = null, $fetcher = 'sagnis_release_http_get' ) {
	$repo      = (string) ( $opts['repo'] ?? 'sagnis/sagnis-dev' );
	$key_file  = (string) ( $opts['key'] ?? '' );
	$key_id    = (string) ( $opts['key_id'] ?? SAGNIS_RELEASE_DEFAULT_KEY_ID );
	$now_ts    = isset( $opts['now_ts'] ) ? (int) $opts['now_ts'] : time();
	$dry_run   = ! empty( $opts['dry_run'] );
	$require_all = ! empty( $opts['require_all'] );
	$out_dir   = (string) ( $opts['out_dir'] ?? ( sys_get_temp_dir() . '/sagnis-refresh-' . bin2hex( random_bytes( 4 ) ) ) );
	$keys      = isset( $opts['pointer_keys'] ) && is_array( $opts['pointer_keys'] ) && ! empty( $opts['pointer_keys'] )
		? array_values( $opts['pointer_keys'] )
		: array( 'alpha', 'beta', 'stable' );

	if ( ! preg_match( '/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/D', $repo ) ) {
		throw new InvalidArgumentException( 'Invalid repository slug.' );
	}

	$secret = sagnis_release_read_secret_key( $key_file );
	$refreshed = array();
	$skipped   = array();
	try {
		foreach ( $keys as $key ) {
			$parsed = sagnis_release_parse_pointer_key( $key );
			$sources = ( isset( $opts['sources'] ) && is_array( $opts['sources'] ) && isset( $opts['sources'][ $key ] ) )
				? (array) $opts['sources'][ $key ]
				: array(
					'https://sagnis.org/updates/channels/' . $key . '.json',
					'https://github.com/' . $repo . '/releases/download/' . SAGNIS_RELEASE_METADATA_TAG . '/' . $key . '-latest.json',
				);

			$collected = sagnis_release_collect_prior_pointers( $sources, array(
				'fetcher'       => $fetcher,
				'allow_expired' => true, // Rollover: verify signature + full schema even when prior expires_at elapsed.
				'now_ts'        => $now_ts,
			) );

			$priors = array();
			foreach ( $collected['pointers'] as $pp ) {
				if ( $pp['channel'] !== $parsed['channel'] || (string) ( $pp['line'] ?? '' ) !== (string) ( $parsed['line'] ?? '' ) ) {
					throw new RuntimeException( 'Prior pointer channel/line mismatch for pointer key ' . $key . '.' );
				}
				$priors[] = $pp;
			}

			if ( array() === $priors ) {
				if ( $require_all ) {
					throw new RuntimeException( 'No verified prior signed pointer found for required active pointer ' . $key . '.' );
				}
				$skipped[] = $key;
				continue;
			}

			$primary          = null;
			$prev_seq         = 0;
			$min_safe_seq     = 0;
			$min_safe_version = null;
			$yanked           = array();
			foreach ( $priors as $pp ) {
				if ( null === $primary || (int) $pp['sequence'] > (int) $primary['sequence'] ) {
					$primary = $pp;
				}
				$prev_seq     = max( $prev_seq, (int) $pp['sequence'] );
				$min_safe_seq = max( $min_safe_seq, (int) ( $pp['minimum_safe_sequence'] ?? 0 ) );
				foreach ( (array) $pp['yanked_builds'] as $yb ) { $yanked[] = $yb; }
				if ( ! empty( $pp['minimum_safe_version'] ) && ( null === $min_safe_version || version_compare( $pp['minimum_safe_version'], $min_safe_version, '>' ) ) ) {
					$min_safe_version = $pp['minimum_safe_version'];
				}
			}

			$target = array(
				'channel'          => $primary['channel'],
				'version'          => $primary['version'],
				'artifact_version' => $primary['artifact_version'],
				'build_id'         => $primary['build_id'],
			);
			if ( isset( $primary['line'] ) ) {
				$target['line'] = $primary['line'];
			}
			$policy = array(
				'prev_sequence'         => $prev_seq,
				'minimum_safe_sequence' => $min_safe_seq,
				'yanked_builds'         => array_values( array_unique( $yanked ) ),
				'minimum_safe_version'  => $min_safe_version,
			);
			$new_payload = sagnis_release_build_pointer_payload( $target, $policy, $now_ts );
			$raw         = sagnis_release_sign_envelope( $new_payload, $secret, $key_id );

			$out_file = rtrim( $out_dir, '/' ) . '/' . $key . '-latest.json';
			sagnis_release_write_file( $out_file, $raw );

			// Strictly verify the NEW pointer (not expired, full schema, signature) with pinned/trusted keys.
			$disk_raw  = (string) file_get_contents( $out_file );
			$verified  = sagnis_release_require_valid( sagnis_update_verify_channel_pointer( $disk_raw, $now_ts ) );
			if ( $verified['sequence'] <= $prev_seq ) {
				throw new RuntimeException( 'Renewed pointer sequence did not increase for ' . $key . '.' );
			}
			foreach ( array( 'version', 'artifact_version', 'build_id', 'manifest_url', 'channel' ) as $field ) {
				if ( $verified[ $field ] !== $primary[ $field ] ) {
					throw new RuntimeException( 'Renewed pointer changed protected target field ' . $field . ' for ' . $key . '.' );
				}
			}
			foreach ( $yanked as $yb ) {
				if ( ! in_array( $yb, $verified['yanked_builds'], true ) ) {
					throw new RuntimeException( 'Renewed pointer lost a prior yanked build for ' . $key . '.' );
				}
			}

			$mirror_result = null;
			if ( ! $dry_run ) {
				$mirror_result = sagnis_mirror_upload_pointer( $repo, $out_file, $key, $runner );
			}
			$refreshed[] = array(
				'key'          => $key,
				'file'         => $out_file,
				'sequence'     => $verified['sequence'],
				'prev_sequence' => $prev_seq,
				'expires_at'   => $verified['expires_at'],
				'mirror'       => $mirror_result,
			);
		}
	} finally {
		unset( $secret );
	}

	return array( 'dry_run' => $dry_run, 'refreshed' => $refreshed, 'skipped' => $skipped );
}

if ( realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	try {
		$raw = getopt( '', array( 'key:', 'key-id::', 'repo::', 'channels::', 'out-dir::', 'dry-run::', 'require-all::', 'trusted-keys::', 'now-ts::' ) );
		sagnis_release_apply_trusted_keys_option( $raw['trusted-keys'] ?? null );
		$keys = ! empty( $raw['channels'] ) ? array_values( array_filter( array_map( 'trim', explode( ',', (string) $raw['channels'] ) ), 'strlen' ) ) : array( 'alpha', 'beta', 'stable' );
		$opts = array(
			'key'         => $raw['key'] ?? '',
			'key_id'      => ! empty( $raw['key-id'] ) ? $raw['key-id'] : SAGNIS_RELEASE_DEFAULT_KEY_ID,
			'repo'        => ! empty( $raw['repo'] ) ? $raw['repo'] : 'sagnis/sagnis-dev',
			'pointer_keys' => $keys,
			'out_dir'     => ! empty( $raw['out-dir'] ) ? $raw['out-dir'] : ( sys_get_temp_dir() . '/sagnis-refresh-out' ),
			'dry_run'     => isset( $raw['dry-run'] ) && ! in_array( (string) $raw['dry-run'], array( '', '0', 'false' ), true ),
			'require_all' => isset( $raw['require-all'] ) && ! in_array( (string) $raw['require-all'], array( '', '0', 'false' ), true ),
		);
		if ( isset( $raw['now-ts'] ) && '' !== $raw['now-ts'] ) { $opts['now_ts'] = (int) $raw['now-ts']; }
		$res = sagnis_refresh_channel_pointers( $opts );
		echo json_encode( array(
			'dry_run'   => $res['dry_run'],
			'refreshed' => array_map( static fn( $r ) => array( 'key' => $r['key'], 'sequence' => $r['sequence'], 'expires_at' => $r['expires_at'] ), $res['refreshed'] ),
			'skipped'   => $res['skipped'],
		), JSON_UNESCAPED_SLASHES ) . "\n";
		exit( 0 );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'refresh-channel-pointers failed: ' . $e->getMessage() . "\n" );
		exit( 1 );
	}
}
