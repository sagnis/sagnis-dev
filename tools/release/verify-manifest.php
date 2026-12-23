#!/usr/bin/env php
<?php
/**
 * Offline user verification CLI for a Sagnis release manifest (`manifest.json`).
 *
 * Usage:
 *   php tools/release/verify-manifest.php <manifest.json> [--expect-version=X.Y.Z] \
 *     [--expect-build=YYYYMMDDHHMMSS] [--check-zip=sagnis-<artifact_version>.zip]
 *
 * Verifies the Ed25519 signature against the pinned production public keys in
 * `update-verify.php` (native sodium or bundled sodium_compat), enforces
 * `release_manifest` payload type, and optionally checks exact base version,
 * exact Build ID, and local ZIP byte size + SHA-256 (`hash_equals`).
 *
 * Runs fully offline without bootstrapping WordPress. Exit 0 on pass, exit 1 with
 * a specific reason on any failure. Trusted keys cannot be overridden by CLI flags.
 *
 * @package Sagnis
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/verify-manifest-lib.php';

$result = sagnis_verify_manifest_cli_main( array_slice( $argv, 1 ) );
if ( ! empty( $result['ok'] ) ) {
	echo $result['message'] . "\n";
	exit( 0 );
}

fwrite( STDERR, $result['message'] . "\n" );
exit( 1 );
