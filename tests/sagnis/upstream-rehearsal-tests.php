<?php
/**
 * Static regression checks for the non-published upstream rehearsal.
 */

$root = dirname( __DIR__, 2 );
$script = (string) file_get_contents( $root . '/tools/sagnis/upstream-rehearsal.sh' );

$failures = 0;
$check = static function ( $condition, $message ) use ( &$failures ) {
	if ( $condition ) {
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: {$message}\n" );
};

$check( strpos( $script, 'upstream-matrix.sh" report' ) !== false, 'rehearsal invokes matrix planning' );
$check( strpos( $script, 'validate-upstream-candidate.sh' ) !== false, 'rehearsal validates the candidate' );
$check( strpos( $script, '"mutations" => false' ) !== false, 'rehearsal reports no mutations' );
$check( strpos( $script, '"published" => false' ) !== false, 'rehearsal reports no publication' );
$check( strpos( $script, 'refusing to overwrite' ) !== false, 'rehearsal refuses output overwrite' );
$check( strpos( $script, 'git push' ) === false, 'rehearsal never pushes' );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "Upstream rehearsal tests passed (6 assertions).\n";
