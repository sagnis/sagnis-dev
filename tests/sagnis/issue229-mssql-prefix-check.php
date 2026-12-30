<?php
/**
 * Unmodified load test of W3 Total Cache legacy MSSQL driver file lib/Db/mssql.php (no file edits).
 * Usage: php issue229-mssql-prefix-check.php <path-to-mssql.php>
 */

$mssql_file = $argv[1] ?? '';
if ( ! is_file( $mssql_file ) ) {
	fwrite( STDERR, "Missing mssql.php\n" );
	exit( 2 );
}

define( 'WP_DEBUG', false );

try {
	require $mssql_file;
	$loaded = true;
	$err    = null;
} catch ( Throwable $e ) {
	$loaded = false;
	$err    = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file_basename' => basename( $e->getFile() ), 'line' => $e->getLine() );
}

echo json_encode( array(
	'file' => 'lib/Db/mssql.php',
	'unmodified_file_require_loaded' => $loaded,
	'load_error' => $err,
	'w3tc_base_class_defined_after_attempt' => class_exists( 'W3TC\\DbCache_WpdbBase', false ),
	'w3tc_sql_translations_class_defined_after_attempt' => class_exists( 'W3TC\\SQL_Translations', false ),
	'global_sql_translations_class_defined' => class_exists( 'SQL_Translations', false ),
), JSON_UNESCAPED_SLASHES );
