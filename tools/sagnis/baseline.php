<?php
/**
 * Prints a field from canonical wordpress-baseline.json for CI/release shell steps.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$key = isset( $argv[1] ) ? (string) $argv[1] : '';
$baseline = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/wordpress-baseline.json' ), true );
if ( ! is_array( $baseline ) || ! isset( $baseline[ $key ] ) || ! is_scalar( $baseline[ $key ] ) ) {
	fwrite( STDERR, "Unknown baseline field: {$key}\n" );
	exit( 1 );
}
echo (string) $baseline[ $key ];
