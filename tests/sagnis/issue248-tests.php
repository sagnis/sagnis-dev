<?php
/**
 * Issue #248 tracked-limitation tests: verify the W3 Total Cache MSSQL driver limitation
 * is documented with runtime-verified evidence, cross-linked to upstream tracking,
 * and that no Sagnis workaround or vendor patch has been introduced.
 */

$root = dirname( __DIR__, 2 );
$doc_path = $root . '/docs/plugin-compatibility.md';
$note_path = $root . '/docs/upstream-proposals/issue229/w3-total-cache-mssql-driver-note.md';

$failures = array();
function s248_ok( $cond, $msg ) {
	global $failures;
	if ( ! $cond ) {
		$failures[] = $msg;
		fwrite( STDERR, "FAIL: $msg\n" );
	}
}

s248_ok( is_file( $doc_path ) && is_file( $note_path ), 'Compatibility matrix and W3TC MSSQL note docs exist' );
$doc = (string) file_get_contents( $doc_path );
$note = (string) file_get_contents( $note_path );

$w3tc_row = '';
foreach ( explode( "\n", $doc ) as $line ) {
	if ( 0 === strpos( $line, '| [W3 Total Cache]' ) ) {
		$w3tc_row = $line;
		break;
	}
}
s248_ok( '' !== $w3tc_row, 'W3 Total Cache row present in plugin-compatibility.md' );
s248_ok( false !== strpos( $w3tc_row, 'non-loadable in 2.11.1' ), 'W3TC matrix row records MSSQL driver non-loadable in 2.11.1' );
s248_ok( false !== strpos( $w3tc_row, 'SQL_Translations' ) && false !== strpos( $w3tc_row, 'mssql.php' ), 'Matrix row cites SQL_Translations load failure in lib/Db/mssql.php' );
s248_ok( false !== strpos( $w3tc_row, 'get_blog_prefix' ) && false !== strpos( $w3tc_row, 'wpdb_blog_prefix' ), 'Matrix row documents get_blog_prefix bypass of wpdb_blog_prefix' );
s248_ok( false !== strpos( $w3tc_row, 'issues/248' ) && false !== strpos( $w3tc_row, 'upstream-work/issues/25' ), 'Matrix row links #248 and upstream-work#25 tracking' );
s248_ok( false !== strpos( $w3tc_row, 'verified compatible with live database caching' ), 'Matrix row keeps standard driver live-cache verified result intact (#229)' );

foreach (
	array(
		'Class "SQL_Translations" not found' => 'exact load error message',
		'line 30' => 'failure line 30 citation',
		'line 1892' => 'SQL_Translations definition line 1892 citation',
		'643–657' => 'get_blog_prefix lines citation',
		'sqlsrv_connect' => 'connect never reached boundary',
		'sagnis/upstream-work/issues/25' => 'upstream-work#25 URL',
		'not a release blocker' => 'tracked limitation non-blocker status',
	) as $needle => $label
) {
	s248_ok( false !== strpos( $note, $needle ), "Note contains $label ($needle)" );
}

foreach ( array( 'DB_TYPE' => 'DB_TYPE switch', 'sqlsrv' => 'sqlsrv driver extension', 'get_blog_prefix(1)' => 'site 1 prefix focus check', 'get_blog_prefix(2)' => 'site 2 prefix focus check', 'wpdb_blog_prefix' => 'prefix filter check' ) as $needle => $label ) {
	s248_ok( false !== strpos( $note, $needle ), "Future focused test plan covers $label ($needle)" );
}

// Policy check: no Sagnis Core patch or Sagnis PHP workaround for MSSQL / sqlsrv / W3TC mssql driver.
$patch_files = glob( $root . '/patches/core/*.patch' );
foreach ( (array) $patch_files as $pf ) {
	$content = (string) file_get_contents( $pf );
	s248_ok( false === stripos( $content, 'sqlsrv' ) && false === strpos( $content, 'lib/Db/mssql.php' ), 'Core patch ' . basename( $pf ) . ' contains no W3TC MSSQL workaround' );
}
foreach ( (array) glob( $root . '/src/wp-includes/sagnis/*.php' ) as $sf ) {
	$content = (string) file_get_contents( $sf );
	s248_ok( false === stripos( $content, 'sqlsrv_connect' ) && false === strpos( $content, 'lib/Db/mssql.php' ), 'Sagnis module ' . basename( $sf ) . ' contains no MSSQL driver workaround' );
}

if ( ! empty( $failures ) ) {
	fwrite( STDERR, count( $failures ) . " assertion(s) failed.\n" );
	exit( 1 );
}

echo "Issue #248 W3TC MSSQL tracked-limitation checks passed (" . count( $patch_files ) . " Core patches and Sagnis modules verified workaround-free).\n";
