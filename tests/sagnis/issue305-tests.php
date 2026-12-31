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

preg_match( '/function sagnis_installer_write_wp_config_atomic\(.*?\n\}/s', $src, $mw );
if ( ! isset( $mw[0] ) ) { fwrite( STDERR, "Atomic write helper not found\n" ); exit( 1 ); }
eval( $mw[0] );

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

// Marker appearing twice: only the first is replaced; the second marker line stays intact.
$marker       = "/* That's all, stop editing! Happy publishing. */";
$doubleMarker = "<?php\n// {$marker}\n// {$marker}\n";
$outDouble    = sagnis_insert_multisite_config_constants( $doubleMarker, $consts );
check_case( 1 === substr_count( $outDouble, "define( 'MULTISITE', true );" ), 'Only one constants block inserted when marker occurs twice' );
check_case( 2 === substr_count( $outDouble, $marker ), 'Both marker occurrences still present after single replacement' );
check_case( strpos( $outDouble, $marker ) < strpos( $outDouble, $marker, strpos( $outDouble, $marker ) + 1 ), 'First marker replaced in place' );

// Marker-less config ending with closing tag: constants stay inside PHP tags and pass php -l.
$closingTagCfg = "<?php\ndefine('DB_NAME', 'x');\n?>\n";
$outClosing    = sagnis_insert_multisite_config_constants( $closingTagCfg, $consts );
check_case( false !== strpos( $outClosing, "define( 'MULTISITE', true );" ) && strpos( $outClosing, "define( 'MULTISITE', true );" ) < strrpos( $outClosing, '?>' ), 'Constants inserted before trailing ?> closing tag' );
check_case( substr_count( $outClosing, '?>' ) === 1, 'Exactly one closing tag remains' );

// Atomic wp-config.php writer behavior.
$tmp_dir = sys_get_temp_dir() . '/sagnis-issue305-' . bin2hex( random_bytes( 4 ) );
if ( ! mkdir( $tmp_dir, 0700, true ) ) { fwrite( STDERR, "Failed to create temp dir\n" ); exit( 1 ); }

$lint_file = $tmp_dir . '/lint-config.php';
check_case( true === sagnis_installer_write_wp_config_atomic( $lint_file, $outClosing ), 'Atomic writer writes new file' );
$lint_out = array();
$lint_rc  = 1;
exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $lint_file ) . ' 2>&1', $lint_out, $lint_rc );
check_case( 0 === $lint_rc, 'Generated config with trailing closing tag passes php -l' );

$cfg_file = $tmp_dir . '/wp-config.php';
check_case( true === sagnis_installer_write_wp_config_atomic( $cfg_file, "<?php\n\$v = 1;\n" ), 'Atomic writer creates target' );
chmod( $cfg_file, 0640 );
check_case( true === sagnis_installer_write_wp_config_atomic( $cfg_file, "<?php\n\$v = 2;\n" ), 'Atomic writer overwrites target' );
check_case( "<?php\n\$v = 2;\n" === file_get_contents( $cfg_file ), 'Overwritten content matches expected bytes' );
check_case( 0640 === ( fileperms( $cfg_file ) & 0777 ), 'Atomic writer preserves target file permissions' );

$missing_dir_target = $tmp_dir . '/nonexistent-subdir/wp-config.php';
check_case( false === sagnis_installer_write_wp_config_atomic( $missing_dir_target, "<?php\nBAD\n" ), 'Atomic writer returns false for non-existent directory' );
check_case( "<?php\n\$v = 2;\n" === file_get_contents( $cfg_file ), 'Existing config untouched on failed write' );

// Force rename failure (target is a non-empty directory): temp file must be cleaned up.
$dir_target = $tmp_dir . '/dir-target.php';
mkdir( $dir_target );
file_put_contents( $dir_target . '/keep', '1' );
check_case( false === sagnis_installer_write_wp_config_atomic( $dir_target, '<?php $x = 1;' ), 'Atomic writer returns false when rename target is a non-empty directory' );
$leftovers = glob( $tmp_dir . '/*.sagnis-tmp-*' );
check_case( is_array( $leftovers ) && 0 === count( $leftovers ), 'No .sagnis-tmp-* temp files left behind after failures or success' );

// Hook registration capture in an isolated subprocess: no init closure auto-conversion, wp_install hook intact.
$probe_file = $tmp_dir . '/hook-probe.php';
$abspath    = ABSPATH;
$probe_code = "<?php\ndefine('ABSPATH', " . var_export( $abspath, true ) . ");\ndefine('WPINC', 'wp-includes');\n"
	. "require ABSPATH . 'wp-includes/plugin.php';\n"
	. "\$GLOBALS['wpdb'] = null;\n"
	. "function __(\$t, \$d = null) { return \$t; }\n"
	. "function esc_html__(\$t, \$d = null) { return \$t; }\n"
	. "function is_multisite() { return false; }\n"
	. "require ABSPATH . 'wp-includes/sagnis/installer.php';\n"
	. "global \$wp_filter;\n"
	. "\$init_closures = 0; \$init_total = 0;\n"
	. "if ( isset( \$wp_filter['init'] ) ) { foreach ( \$wp_filter['init']->callbacks as \$cbs ) { foreach ( \$cbs as \$cb ) { ++\$init_total; if ( \$cb['function'] instanceof Closure ) { ++\$init_closures; } } } }\n"
	. "\$wp_install_cbs = array();\n"
	. "if ( isset( \$wp_filter['wp_install'] ) ) { foreach ( \$wp_filter['wp_install']->callbacks as \$cbs ) { foreach ( \$cbs as \$cb ) { \$wp_install_cbs[] = \$cb['function']; } } }\n"
	. "echo json_encode( array( 'init_total' => \$init_total, 'init_closures' => \$init_closures, 'wp_install' => \$wp_install_cbs ) );\n";
file_put_contents( $probe_file, $probe_code );
$probe_out = array();
$probe_rc  = 1;
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $probe_file ) . ' 2>&1', $probe_out, $probe_rc );
check_case( 0 === $probe_rc, 'Hook capture subprocess exits cleanly: ' . implode( "\n", $probe_out ) );
$probe_json = json_decode( implode( "\n", $probe_out ), true );
check_case( is_array( $probe_json ) && 0 === $probe_json['init_total'] && 0 === $probe_json['init_closures'], 'installer.php registers NO init hooks (unauthenticated auto-conversion removed)' );
check_case( is_array( $probe_json ) && in_array( 'sagnis_initialize_multisite_from_wp_install', $probe_json['wp_install'], true ), 'wp_install hook registers sagnis_initialize_multisite_from_wp_install wrapper' );
check_case( is_array( $probe_json ) && ! in_array( 'sagnis_initialize_multisite_on_install', $probe_json['wp_install'], true ), 'wp_install hook does not pass WP_User directly into $allow_sqlite parameter' );

$install_php = (string) file_get_contents( ABSPATH . 'wp-admin/install.php' );
$upgrade_php = (string) file_get_contents( ABSPATH . 'wp-admin/includes/upgrade.php' );
check_case( (bool) preg_match( '/sagnis_initialize_multisite_on_install\(\s*new WP_User\(\s*\$result\[\'user_id\'\]\s*\)\s*,\s*true\s*\)/', $install_php ), 'install.php explicitly calls multisite initializer with allow_sqlite=true' );
check_case( false === strpos( $upgrade_php, 'sagnis_initialize_multisite_on_install' ), 'upgrade.php no longer contains inline multisite initializer (narrowed 0012)' );
check_case( (bool) preg_match( '/function sagnis_initialize_multisite_from_wp_install\( \$user \) \{\s*sagnis_initialize_multisite_on_install\( \$user, true \);/s', $src ), 'wp_install wrapper delegates with allow_sqlite=true' );

// Recursive cleanup of temporary artifacts.
$rii = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $tmp_dir, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::CHILD_FIRST
);
foreach ( $rii as $file ) {
	if ( $file->isDir() ) {
		rmdir( $file->getPathname() );
	} else {
		unlink( $file->getPathname() );
	}
}
rmdir( $tmp_dir );

echo "Sagnis issue #305 wp-config constants placement tests passed ({$assertions} assertions).\n";
