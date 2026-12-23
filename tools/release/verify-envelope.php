#!/usr/bin/env php
<?php
/**
 * Standalone CLI verifier for signed Sagnis release_manifest or channel_pointer files.
 * Uses minimal WP stubs via signing-lib.php and pinned public keys by default.
 *
 * Usage:
 *   php tools/release/verify-envelope.php --file=<envelope.json> \
 *     --expect-type=<release_manifest|channel_pointer> [--expect-version=<X.Y.Z>] \
 *     [--expect-build=<14-digit>] [--expect-artifact=<artifact_version>] [--expect-channel=<channel>] \
 *     [--expect-sha256=<64hex>] [--expect-size=<bytes>] [--expect-manifest=<manifest.json>] \
 *     [--allow-expired] [--trusted-keys=<json-or-file>]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/signing-lib.php';

function sagnis_verify_envelope_cli( array $opts ) {
	$file = (string) ( $opts['file'] ?? '' );
	$type = (string) ( $opts['expect_type'] ?? '' );
	if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
		throw new InvalidArgumentException( 'Envelope file is missing or unreadable.' );
	}
	if ( ! in_array( $type, array( 'release_manifest', 'channel_pointer' ), true ) ) {
		throw new InvalidArgumentException( '--expect-type must be release_manifest or channel_pointer.' );
	}
	$raw      = (string) file_get_contents( $file );
	$now_ts   = isset( $opts['now_ts'] ) ? (int) $opts['now_ts'] : time();
	$payload  = sagnis_release_require_valid( sagnis_release_verify_envelope( $raw, $type, array( 'allow_expired' => ! empty( $opts['allow_expired'] ), 'now_ts' => $now_ts ) ) );

	$expect_map = array(
		'expect_version'  => 'version',
		'expect_build'    => 'build_id',
		'expect_artifact' => 'artifact_version',
		'expect_channel'  => 'channel',
		'expect_sha256'   => 'sha256',
		'expect_size'     => 'size',
	);
	foreach ( $expect_map as $opt_key => $field ) {
		if ( isset( $opts[ $opt_key ] ) && '' !== $opts[ $opt_key ] ) {
			$expected = $opts[ $opt_key ];
			if ( 'expect_size' === $opt_key ) {
				$expected = (int) $expected;
			} elseif ( 'expect_sha256' === $opt_key ) {
				$expected = strtolower( (string) $expected );
			}
			if ( ! isset( $payload[ $field ] ) || $payload[ $field ] !== $expected ) {
				throw new RuntimeException( 'Envelope payload ' . $field . ' does not match expected value.' );
			}
		}
	}

	if ( ! empty( $opts['expect_manifest'] ) ) {
		if ( 'channel_pointer' !== $type ) {
			throw new InvalidArgumentException( '--expect-manifest can only be used with channel_pointer.' );
		}
		$m_raw  = (string) file_get_contents( (string) $opts['expect_manifest'] );
		$m_pay  = sagnis_release_require_valid( sagnis_release_verify_envelope( $m_raw, 'release_manifest', array( 'now_ts' => $now_ts ) ) );
		foreach ( array( 'version', 'artifact_version', 'build_id' ) as $k ) {
			if ( $m_pay[ $k ] !== $payload[ $k ] ) {
				throw new RuntimeException( 'Pointer and manifest disagree on ' . $k . '.' );
			}
		}
		if ( $payload['manifest_url'] !== 'https://sagnis.org/updates/builds/' . $m_pay['artifact_version'] . '.json' ) {
			throw new RuntimeException( 'Pointer manifest_url does not match canonical build manifest URL.' );
		}
	}

	return $payload;
}

if ( realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	try {
		$raw = getopt( '', array(
			'file:', 'expect-type:', 'expect-version::', 'expect-build::', 'expect-artifact::',
			'expect-channel::', 'expect-sha256::', 'expect-size::', 'expect-manifest::',
			'allow-expired::', 'trusted-keys::', 'now-ts::',
		) );
		sagnis_release_apply_trusted_keys_option( $raw['trusted-keys'] ?? null );
		$opts = array(
			'file'            => $raw['file'] ?? '',
			'expect_type'     => $raw['expect-type'] ?? '',
			'expect_version'  => is_string( $raw['expect-version'] ?? null ) ? $raw['expect-version'] : '',
			'expect_build'    => is_string( $raw['expect-build'] ?? null ) ? $raw['expect-build'] : '',
			'expect_artifact' => is_string( $raw['expect-artifact'] ?? null ) ? $raw['expect-artifact'] : '',
			'expect_channel'  => is_string( $raw['expect-channel'] ?? null ) ? $raw['expect-channel'] : '',
			'expect_sha256'   => is_string( $raw['expect-sha256'] ?? null ) ? $raw['expect-sha256'] : '',
			'expect_size'     => is_string( $raw['expect-size'] ?? null ) ? $raw['expect-size'] : '',
			'expect_manifest' => is_string( $raw['expect-manifest'] ?? null ) ? $raw['expect-manifest'] : '',
			'allow_expired'   => isset( $raw['allow-expired'] ) && '0' !== (string) $raw['allow-expired'] && 'false' !== (string) $raw['allow-expired'],
		);
		if ( isset( $raw['now-ts'] ) && '' !== $raw['now-ts'] ) { $opts['now_ts'] = (int) $raw['now-ts']; }
		$payload = sagnis_verify_envelope_cli( $opts );
		echo 'OK ' . $payload['type'] . ' ' . $payload['artifact_version'] . ' sequence=' . $payload['sequence'] . "\n";
		exit( 0 );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'verify-envelope failed: ' . $e->getMessage() . "\n" );
		exit( 1 );
	}
}
