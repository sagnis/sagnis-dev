#!/usr/bin/env php
<?php
/**
 * CLI wrapper for safe update-metadata mirror uploads (used by release.yml publish job).
 *
 * Usage:
 *   php tools/release/update-metadata-mirror.php --mode=build-manifest --artifact=<artifact_version> --file=manifest.json [--repo=sagnis/sagnis-dev]
 *   php tools/release/update-metadata-mirror.php --mode=pointer --pointer-key=<alpha|beta|stable|stable-X.Y> --file=channel-pointer.json [--repo=sagnis/sagnis-dev]
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/mirror-lib.php';

if ( realpath( $argv[0] ) === realpath( __FILE__ ) ) {
	try {
		$opts = getopt( '', array( 'mode:', 'artifact::', 'pointer-key::', 'channel::', 'line::', 'file:', 'repo::', 'trusted-keys::' ) );
		sagnis_release_apply_trusted_keys_option( $opts['trusted-keys'] ?? null );
		$repo = ! empty( $opts['repo'] ) ? (string) $opts['repo'] : 'sagnis/sagnis-dev';
		if ( ! preg_match( '/^[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+$/D', $repo ) ) {
			throw new InvalidArgumentException( 'Invalid repository slug.' );
		}
		$mode = (string) ( $opts['mode'] ?? '' );
		$file = (string) ( $opts['file'] ?? '' );
		if ( 'build-manifest' === $mode ) {
			$result = sagnis_mirror_upload_build_manifest( $repo, $file, (string) ( $opts['artifact'] ?? '' ) );
		} elseif ( 'pointer' === $mode ) {
			$key = is_string( $opts['pointer-key'] ?? null ) && '' !== $opts['pointer-key'] ? (string) $opts['pointer-key'] : (string) ( $opts['channel'] ?? '' );
			if ( ! empty( $opts['line'] ) && false === strpos( $key, '-' ) ) {
				$key .= '-' . $opts['line'];
			}
			$result = sagnis_mirror_upload_pointer( $repo, $file, $key );
		} else {
			throw new InvalidArgumentException( '--mode must be build-manifest or pointer.' );
		}
		echo json_encode( $result, JSON_UNESCAPED_SLASHES ) . "\n";
		exit( 0 );
	} catch ( Throwable $e ) {
		fwrite( STDERR, 'update-metadata-mirror failed: ' . $e->getMessage() . "\n" );
		exit( 1 );
	}
}
