<?php
/**
 * All-in-One WP Migration compatibility checks (#232).
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'SAGNIS_SITE_TABLE_WIDTH', 5 );
define( 'MULTISITE', true );

require ABSPATH . 'wp-includes/plugin.php';

function __( $text, $domain = null ) {
	unset( $domain );
	return $text;
}
function esc_html__( $text, $domain = null ) {
	unset( $domain );
	return $text;
}
function esc_html( $text ) {
	return $text;
}
function is_multisite() {
	return true;
}
function ai1wm_table_prefix( $blog_id = null ) {
	return 'sagnis_' . (int) $blog_id . '_';
}

require ABSPATH . 'wp-includes/sagnis/site-health.php';

$tests = apply_filters( 'site_status_tests', array( 'async' => array(), 'direct' => array() ) );
if ( ! isset( $tests['direct']['sagnis_ai1wm_prefix'] ) ) {
	fwrite( STDERR, "FAIL: migration compatibility health check was not registered.\n" );
	exit( 1 );
}

$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/plugin-compatibility.md' );
foreach ( array( 'All-in-One WP Migration', 'ai1wm_table_prefix()', 'Sagnis Site Health now warns' ) as $needle ) {
	if ( false === strpos( $source, $needle ) ) {
		fwrite( STDERR, "FAIL: compatibility documentation is missing {$needle}.\n" );
		exit( 1 );
	}
}

echo "Sagnis All-in-One WP Migration compatibility tests passed (4 assertions).\n";
