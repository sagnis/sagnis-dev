<?php
/**
 * Static regression checks for safe upstream candidate generation.
 */

$root = dirname( __DIR__, 2 );
$patches = (string) file_get_contents( $root . '/tools/sagnis/patches.sh' );
$intake = (string) file_get_contents( $root . '/tools/sagnis/upstream-intake.sh' );

$failures = 0;
$check = static function ( $condition, $message ) use ( &$failures ) {
	if ( $condition ) {
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: {$message}\n" );
};

$check( strpos( $patches, 'prepare-candidate)' ) !== false, 'patch tooling has candidate generation mode' );
$check( strpos( $patches, 'archive --format=tar HEAD' ) !== false, 'candidate starts from pristine upstream files' );
$check( strpos( $patches, 'refusing to overwrite' ) !== false, 'candidate generation refuses overwrite' );
$check( strpos( $patches, 'git apply --check' ) !== false, 'candidate generation checks every patch before applying' );
$check( strpos( $intake, '--output-dir' ) !== false, 'intake exposes a candidate output directory' );
$check( strpos( $intake, '.sagnis-upstream-candidate.json' ) !== false, 'candidate provenance manifest is emitted' );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "Upstream candidate tests passed (6 assertions).\n";
