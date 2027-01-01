<?php
/**
 * CI storage cleanup workflow and script contract tests.
 */

$root = dirname( __DIR__, 2 );
$tests = 0;
$fail = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests, $fail ) {
	$tests++;
	if ( ! $condition ) {
		$fail( $message );
	}
};

$parse = static function ( $path ) {
	$script = 'require "yaml"; require "json"; $d = YAML.load(File.read(ARGV[0])); $d["on"] = $d.delete(true) if $d.is_a?(Hash) && $d.key?(true); STDOUT.write(JSON.generate($d));';
	$output = array();
	$status = 0;
	exec( 'ruby -ryaml -rjson -e ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $path ) . ' 2>&1', $output, $status );
	return 0 === $status ? json_decode( implode( "\n", $output ), true ) : null;
};

$wf = $parse( $root . '/.github/workflows/ci-storage-cleanup.yml' );
$check( is_array( $wf ), 'ci-storage-cleanup.yml parses with Ruby Psych' );
$check( isset( $wf['on']['schedule'] ) && is_array( $wf['on']['schedule'] ) && count( $wf['on']['schedule'] ) >= 1, 'cleanup runs on a recurring schedule' );
$check( array_key_exists( 'workflow_dispatch', $wf['on'] ), 'cleanup supports manual dispatch' );
$check( true === ( $wf['on']['workflow_dispatch']['inputs']['dry_run']['default'] ?? null ), 'manual dispatch defaults to safe dry-run mode' );

$job = $wf['jobs']['cleanup'] ?? array();
$perms = $job['permissions'] ?? array();
$check( 'write' === ( $perms['actions'] ?? '' ), 'cleanup job has actions: write permission to delete Actions artifacts/caches' );
$check( ! isset( $perms['contents'] ) || 'read' === $perms['contents'], 'cleanup job does not have contents: write' );
$check( false === strpos( json_encode( $wf ), 'releases' ) || false === strpos( json_encode( $job ), 'delete-asset' ), 'cleanup job never calls release asset deletion' );
$check( 'pr-preview-publish' === ( $wf['concurrency']['group'] ?? '' ), 'cleanup serializes with Preview - Publish concurrency group' );
$check( false === ( $wf['concurrency']['cancel-in-progress'] ?? true ), 'cleanup does not cancel in-progress preview publish' );

$scriptPath = $root . '/tools/sagnis/cleanup-ci-storage.mjs';
$check( is_readable( $scriptPath ), 'cleanup script exists and is readable' );
$out = array();
$status = 0;
exec( 'node ' . escapeshellarg( $scriptPath ) . ' --self-test 2>&1', $out, $status );
$check( 0 === $status, 'cleanup script offline fixture self-tests pass: ' . implode( "\n", $out ) );

echo "CI storage cleanup tests passed ({$tests} assertions).\n";
