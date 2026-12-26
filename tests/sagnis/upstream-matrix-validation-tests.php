<?php
/**
 * Static regression checks for matrix planning and candidate validation.
 */

$root = dirname( __DIR__, 2 );
$matrix = (string) file_get_contents( $root . '/tools/sagnis/upstream-matrix.sh' );
$validator = (string) file_get_contents( $root . '/tools/sagnis/validate-upstream-candidate.sh' );

$failures = 0;
$check = static function ( $condition, $message ) use ( &$failures ) {
	if ( $condition ) {
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: {$message}\n" );
};

$check( strpos( $matrix, 'candidate-needed' ) !== false, 'matrix reports missing candidates' );
$check( strpos( $matrix, 'existing-candidate' ) !== false, 'matrix deduplicates existing candidates' );
$check( strpos( $matrix, '"mutations" => false' ) !== false, 'matrix is explicitly report-only' );
$check( strpos( $validator, '.sagnis-upstream-candidate.json' ) !== false, 'validator requires provenance' );
$check( strpos( $validator, 'admin-ajax.php' ) !== false, 'validator checks Sagnis core removals' );
$check( strpos( $validator, 'conflict markers' ) !== false, 'validator rejects unresolved conflicts' );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "Upstream matrix and validation tests passed (6 assertions).\n";
