<?php
/**
 * Standalone tests for the Alpha 5 Sagnis Site Health check.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

require ABSPATH . 'wp-includes/plugin.php';

function esc_html( $value ) {
	return (string) $value;
}

function esc_html__( $text, $domain = null ) {
	unset( $domain );
	return $text;
}

function __( $text, $domain = null ) {
	unset( $domain );
	return $text;
}

function sagnis_core_upgrade_has_sodium() {
	return (bool) $GLOBALS['alpha5_sodium_available'];
}

require ABSPATH . 'wp-includes/sagnis/site-health.php';

$tests = apply_filters( 'site_status_tests', array( 'async' => array(), 'direct' => array() ) );
if ( ! isset( $tests['async']['sagnis_sodium'] ) ) {
	fwrite( STDERR, "Assertion failed: Sagnis Site Health test was not registered.\n" );
	exit( 1 );
}

$GLOBALS['alpha5_sodium_available'] = true;
$good = sagnis_site_health_sodium_test();
if ( 'good' !== $good['status'] ) {
	fwrite( STDERR, "Assertion failed: available Sodium was not reported as good.\n" );
	exit( 1 );
}

$GLOBALS['alpha5_sodium_available'] = false;
$bad = sagnis_site_health_sodium_test();
if ( 'critical' !== $bad['status'] ) {
	fwrite( STDERR, "Assertion failed: unavailable Sodium was not reported as critical.\n" );
	exit( 1 );
}

echo "Sagnis Alpha 5 Site Health tests passed (3 assertions).\n";
