<?php
/**
 * Issue #305 unit tests: wp-config.php Multisite constant insertion placement.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
$GLOBALS['__'] = true;

// Minimal function stubs so installer.php loads cleanly outside full WP bootstrap.
require ABSPATH . 'wp-includes/plugin.php';

// installer.php top-level early ms-layout require needs these only if width > 0; width is 0 in stub.
$GLOBALS['wpdb'] = null;
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() { return false; }
}
function __( $t, $d = null ) { return $t; }
function esc_html__( $t, $d = null ) { return $t; }
function wp_unslash( $v ) { return $v; }

// Load only the function under test by extracting it (avoids installer.php's hook side effects on minimal stubs).
$src = (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/installer.php' );
preg_match( '/function sagnis_insert_multisite_config_constants\(.*?\n\}/s', $src, $m );
if ( ! isset( $m[0] ) ) { fwrite( STDERR, "Helper not found\n" ); exit( 1 ); }
eval( $m[0] );

$assertions = 0;
function ok( $cond, $msg ) { global $assertions; ++$assertions; if ( ! $cond ) { fwrite( STDERR, "FAIL: $msg\n" ); exit( 1 ); } }
function check_case( $cond, $msg ) { global $assertions; ++$assertions; if ( ! $cond ) { fwrite( STDERR, "FAIL: $msg\n" ); exit( 1 ); } }

$consts = "define( 'MULTISITE', true );\n";
$withMarker = "<?php\n\$table_prefix = 'wp_';\n/* That's all, stop editing! Happy publishing. */\nrequire_once ABSPATH . 'wp-settings.php';\n";
$out1 = sagnis_insert_multisite_config_constants( $withMarker, $consts );
check_case( strpos( $out1, "define( 'MULTISITE', true );" ) < strpos( $out1, 'wp-settings.php' ), 'Marker path inserts before wp-settings.php' );

$noMarker = "<?php\ndefine('DB_NAME', 'x');\nrequire_once ABSPATH . 'wp-settings.php';\n";
$out2 = sagnis_insert_multisite_config_constants( $noMarker, $consts );
check_case( strpos( $out2, "define( 'MULTISITE', true );" ) < strpos( $out2, 'wp-settings.php' ), 'Fallback without marker inserts before require_once wp-settings.php line' );
check_case( false !== strpos( $out2, "require_once ABSPATH . 'wp-settings.php';" ), 'wp-settings.php require preserved intact' );

$indented = "<?php\n\trequire ABSPATH . 'wp-settings.php';\n";
$out3 = sagnis_insert_multisite_config_constants( $indented, $consts );
check_case( strpos( $out3, "define( 'MULTISITE', true );" ) < strpos( $out3, 'wp-settings.php' ), 'Fallback handles plain indented require wp-settings.php' );

$noRequire = "<?php\necho 'custom';\n";
$out4 = sagnis_insert_multisite_config_constants( $noRequire, $consts );
check_case( false !== strpos( $out4, "define( 'MULTISITE', true );" ), 'Appends only when no wp-settings.php include line exists' );

echo "Sagnis issue #305 wp-config constants placement tests passed ({$assertions} assertions).\n";
