<?php
/**
 * Update Services removal contract tests (#178).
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

$source = '';
foreach ( array(
	'src/wp-admin/options-writing.php',
	'src/wp-admin/options.php',
	'src/wp-admin/includes/schema.php',
	'src/wp-admin/includes/upgrade.php',
	'src/wp-admin/network/site-settings.php',
	'src/wp-includes/comment.php',
	'src/wp-includes/default-filters.php',
	'src/wp-includes/formatting.php',
	'src/wp-includes/sagnis/defaults.php',
) as $file ) {
	$source .= (string) file_get_contents( $root . '/' . $file );
}
$check( false === strpos( $source, 'generic_ping' ), 'generic_ping is absent' );
$check( false === strpos( $source, 'ping_sites' ), 'ping_sites configuration is absent' );
$check( false === strpos( $source, 'enable_update_services_configuration' ), 'Update Services configuration hook is absent' );
$check( false !== strpos( (string) file_get_contents( $root . '/src/wp-includes/comment.php' ), 'function do_all_pingbacks' ), 'pingbacks remain available' );
$check( false !== strpos( (string) file_get_contents( $root . '/src/wp-includes/comment.php' ), 'function do_all_trackbacks' ), 'trackbacks remain available' );
$check( false !== strpos( (string) file_get_contents( $root . '/src/wp-includes/default-filters.php' ), "add_action( 'do_all_pings', 'do_all_pingbacks'" ), 'pingback callback remains registered' );
$check( false !== strpos( (string) file_get_contents( $root . '/src/wp-includes/default-filters.php' ), "add_action( 'do_all_pings', 'do_all_trackbacks'" ), 'trackback callback remains registered' );

echo "Sagnis issue #178 tests passed ({$tests} assertions).\n";
