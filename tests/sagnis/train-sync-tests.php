<?php
/**
 * Tests for the post-Stable train ancestry helper (#143).
 */

$root = dirname( __DIR__, 2 );
$script = $root . '/tools/sagnis/verify-train-sync.php';
$tests_run = 0;
$fail = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests_run, $fail ) {
	$tests_run++;
	if ( ! $condition ) {
		$fail( $message );
	}
};

$tmp = sys_get_temp_dir() . '/sagnis-train-sync-' . bin2hex( random_bytes( 5 ) );
mkdir( $tmp . '/docs/releases', 0777, true );
$run = static function ( $command ) use ( $tmp ) {
	$output = array();
	$status = 0;
	exec( 'cd ' . escapeshellarg( $tmp ) . ' && ' . $command . ' 2>&1', $output, $status );
	return array( $status, implode( "\n", $output ) );
};
$git = static function ( $args ) use ( $run ) {
	return $run( 'git ' . implode( ' ', array_map( 'escapeshellarg', $args ) ) );
};
$git( array( 'init', '-q', '-b', 'main' ) );
$git( array( 'config', 'user.email', 'tests@example.invalid' ) );
$git( array( 'config', 'user.name', 'Train Sync Tests' ) );
file_put_contents( $tmp . '/docs/releases/1.0.0.md', "Frozen 1.0.0 notes\n" );
file_put_contents( $tmp . '/state.txt', "before\n" );
$git( array( 'add', '.' ) );
$git( array( 'commit', '-qm', 'initial' ) );
$git( array( 'tag', 'v1.0.0' ) );
$git( array( 'checkout', '-qb', 'main-after-tag' ) );
file_put_contents( $tmp . '/state.txt', "after\n" );
$git( array( 'commit', '-qam', 'post release change' ) );
$git( array( 'checkout', '-q', 'main' ) );

$invoke = static function ( $args ) use ( $script, $tmp ) {
	$output = array();
	$status = 0;
	exec( 'cd ' . escapeshellarg( $tmp ) . ' && php ' . escapeshellarg( $script ) . ' ' . $args . ' 2>&1', $output, $status );
	return array( $status, implode( "\n", $output ) );
};
list( $status, $output ) = $invoke( '--tag=v1.0.0' );
$check( 0 === $status && false !== strpos( $output, 'already contained' ), 'ancestor tag succeeds' );
list( $status, $output ) = $invoke( '--tag=v1.0.0 --notes=docs/releases/1.0.0.md' );
$check( 1 === $status && false !== strpos( $output, 'must be' ), 'historical notes path is rejected' );
file_put_contents( $tmp . '/docs/releases/1.0.1.md', "New train notes\n" );
list( $status, $output ) = $invoke( '--tag=v1.0.0 --notes=docs/releases/1.0.1.md' );
$check( 0 === $status && false !== strpos( $output, 'present' ), 'new notes path succeeds' );
list( $status, $output ) = $invoke( '--tag=v1.0' );
$check( 1 === $status, 'non-Stable tag is rejected' );

echo "Sagnis train-sync tests passed ({$tests_run} assertions).\n";
