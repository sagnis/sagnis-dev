<?php
/**
 * Static regression checks for the safe upstream intake tool.
 */

$root = dirname( __DIR__, 2 );
$tool = (string) file_get_contents( $root . '/tools/sagnis/upstream-intake.sh' );
$docs = (string) file_get_contents( $root . '/docs/upstream-sync.md' );

$failures = 0;
$check = static function ( $condition, $message ) use ( &$failures ) {
	if ( $condition ) {
		return;
	}
	++$failures;
	fwrite( STDERR, "FAIL: {$message}\n" );
};

$check( strpos( $tool, 'git ls-remote --refs --tags' ) !== false, 'intake reads immutable remote tag refs' );
$check( strpos( $tool, 'refs/tags/([0-9]+[.][0-9]+[.][0-9]+)$' ) !== false, 'intake accepts stable tags only' );
$check( strpos( $tool, 'git clone --quiet --filter=blob:none --no-checkout' ) !== false, 'prepare mode uses a detached temporary checkout' );
$check( strpos( $tool, 'patches.sh" prepare-candidate' ) !== false, 'prepare mode validates patches strictly' );
$check( strpos( $tool, 'git push' ) === false, 'intake never pushes' );
$check( strpos( $tool, 'gh release' ) === false, 'intake never publishes releases' );
$check( strpos( $docs, 'main → alpha → beta → stable' ) !== false, 'runbook documents promotion order' );
$check( strpos( $docs, 'RC and beta tags are ignored' ) !== false, 'runbook documents stable-tag filtering' );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "Upstream intake tests passed (8 assertions).\n";
