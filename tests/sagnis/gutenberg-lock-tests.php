<?php
/**
 * Static regression checks for immutable Gutenberg lock handling.
 */

$root = dirname( __DIR__, 2 );
$script = (string) file_get_contents( $root . '/tools/sagnis/verify-gutenberg-lock.mjs' );
$locks = json_decode( (string) file_get_contents( $root . '/tools/sagnis/gutenberg-locks.json' ), true );

$failures = 0;
$check = static function ( $condition, $message ) use ( &$failures ) {
	if ( $condition ) {
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: {$message}\n" );
};

$check( is_array( $locks['7.2.0'] ?? null ), 'current WordPress baseline has a Gutenberg lock' );
$check( preg_match( '/^[a-f0-9]{40}$/i', $locks['7.2.0']['sha'] ?? '' ) === 1, 'lock has a full source SHA' );
$check( preg_match( '/^sha256:[a-f0-9]{64}$/i', $locks['7.2.0']['digest'] ?? '' ) === 1, 'lock has an immutable OCI digest' );
$check( strpos( $script, 'No Gutenberg lock exists' ) !== false, 'unknown WordPress tags fail closed' );
$check( strpos( $script, 'manifest?.layers?.[0]' ) !== false, 'verification checks the artifact layer digest' );
$check( strpos( $script, 'org.opencontainers.image.revision' ) !== false, 'verification checks source provenance' );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "Gutenberg lock tests passed (6 assertions).\n";
