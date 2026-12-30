<?php
/**
 * Standalone PHP regression test for UpdraftPlus 1.26.17 destination site-prefix
 * lookups in includes/migrator-lite.php (Sagnis #246).
 *
 * Runs with plain PHP (no database server required) against the real
 * UpdraftPlus_Migrator_Lite::updraftplus_restored_db() method, comparing unpatched
 * 1.26.17 and the proposal patch in four combinations:
 *
 *   stock   (wp_, wp_2_)          unpatched: PASS, patched: PASS
 *   padded  (wp_00001_, wp_00002_ global wp_blogs/wp_site)
 *                                 unpatched: reproduces wrong-table lookups,
 *                                 patched: PASS
 *
 * Usage:
 *   php tests/sagnis/issue246-updraft-prefix-regression.php --plugin-dir=/path/to/updraftplus
 */

$script_path = __FILE__;
$repo_root   = dirname( __DIR__, 2 );
$opts        = getopt( '', array( 'plugin-dir::', 'patch::', 'child::', 'variant::', 'layout::' ) );

if ( getenv( 'UPDRAFTPLUS_DIR' ) && empty( $opts['plugin-dir'] ) ) {
	$opts['plugin-dir'] = getenv( 'UPDRAFTPLUS_DIR' );
}
if ( empty( $opts['plugin-dir'] ) ) {
	$opts['plugin-dir'] = rtrim( (string) getenv( 'TMPDIR' ), '/' ) . '/sagnis-updraft-246/updraftplus';
}
if ( empty( $opts['patch'] ) ) {
	$opts['patch'] = $repo_root . '/docs/upstream-proposals/issue246/migrator-lite-resolved-prefixes.patch';
}

if ( isset( $opts['child'] ) ) {
	s246_child_run( $opts['plugin-dir'], $opts['variant'], $opts['layout'], $opts['patch'] );
	exit( 0 );
}

echo "UpdraftPlus destination site-prefix regression test (Sagnis #246)\n";
echo "Plugin source: {$opts['plugin-dir']}\n\n";

$cases = array(
	array( 'unpatched', 'stock', true, 'stock layout unpatched 1.26.17 must keep working' ),
	array( 'unpatched', 'padded', false, 'padded layout unpatched 1.26.17 must reproduce the defect' ),
	array( 'patched', 'stock', true, 'stock layout patched must keep stock behavior unchanged' ),
	array( 'patched', 'padded', true, 'padded layout patched must resolve destination site prefixes' ),
);

$failures = 0;
foreach ( $cases as $case ) {
	list( $variant, $layout, $expect_ok, $label ) = $case;
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $script_path )
		. ' --child=1 --variant=' . escapeshellarg( $variant )
		. ' --layout=' . escapeshellarg( $layout )
		. ' --plugin-dir=' . escapeshellarg( $opts['plugin-dir'] )
		. ' --patch=' . escapeshellarg( $opts['patch'] );
	$out_lines = array();
	exec( $cmd . ' 2>&1', $out_lines, $code );
	$out  = implode( "\n", $out_lines );
	$data = json_decode( $out, true );
	if ( ! is_array( $data ) ) {
		echo "[HARNESS ERROR] {$label}: child did not return JSON: {$out}\n";
		++$failures;
		continue;
	}

	$behavior_ok = empty( $data['missing_tables_queried'] ) && ! empty( $data['site1_options_checked'] ) && ! empty( $data['site2_options_checked'] );
	$pass        = ( $code === 0 ) && ( $behavior_ok === $expect_ok );

	echo ( $pass ? '[PASS] ' : '[FAIL] ' ) . $label . "\n";
	echo '       variant=' . $variant . ' layout=' . $layout
		. ' behavior=' . ( $behavior_ok ? 'correct' : 'wrong-table/skip' )
		. ' missing_tables=' . json_encode( $data['missing_tables_queried'] )
		. ' site1_checked=' . ( $data['site1_options_checked'] ? 'yes' : 'no' )
		. ' site2_checked=' . ( $data['site2_options_checked'] ? 'yes' : 'no' ) . "\n";
	if ( ! $pass ) {
		++$failures;
	}
}

echo "\n" . ( $failures ? "FAILED ({$failures} cases)\n" : "ALL 4 CASES PASSED (unpatched reproduces on padded; patch fixes padded and preserves stock)\n" );
exit( $failures ? 1 : 0 );

/**
 * Runs one scenario in its own PHP process (fresh class definitions).
 */
function s246_child_run( $plugin_dir, $variant, $layout, $patch_file ) {
	error_reporting( E_ERROR | E_PARSE );
	$plugin_dir = rtrim( $plugin_dir, '/' );
	$src_file   = $plugin_dir . '/includes/migrator-lite.php';
	if ( ! is_file( $src_file ) ) {
		fwrite( STDERR, "migrator-lite.php not found at {$src_file}\n" );
		exit( 2 );
	}
	if ( ! is_file( $patch_file ) ) {
		fwrite( STDERR, "Patch file not found at {$patch_file}\n" );
		exit( 2 );
	}

	$tmp_dir = sys_get_temp_dir() . '/i246-reg-' . substr( md5( uniqid( '', true ) ), 0, 10 );
	mkdir( $tmp_dir . '/includes', 0755, true );
	copy( $src_file, $tmp_dir . '/includes/migrator-lite.php' );

	if ( 'patched' === $variant ) {
		$cmd = 'cd ' . escapeshellarg( $tmp_dir ) . ' && patch -s -p1 < ' . escapeshellarg( $patch_file ) . ' 2>&1';
		exec( $cmd, $p_out, $p_code );
		if ( $p_code !== 0 ) {
			fwrite( STDERR, "Failed to apply patch: " . implode( "\n", $p_out ) . "\n" );
			exit( 3 );
		}
	}

	define( 'ABSPATH', sys_get_temp_dir() . '/s246-fake-abspath/' );
	define( 'ARRAY_N', 2 );
	define( 'OBJECT', 'OBJECT' );

	$GLOBALS['s246_layout'] = $layout;

	// Minimal WordPress stubs used by UpdraftPlus_Migrator_Lite search/replace methods.
	function __( $s ) { return $s; }
	function esc_html__( $s ) { return $s; }
	function esc_html( $s ) { return $s; }
	function esc_url( $s ) { return $s; }
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
	function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
	function is_multisite() { return true; }
	function get_current_blog_id() { return 1; }
	function switch_to_blog( $id ) { return true; }
	function restore_current_blog() { return true; }
	function wp_clear_scheduled_hook( $h ) {}
	function update_site_option( $k, $v ) { return true; }
	function is_wp_error( $v ) { return false; }
	function do_action( ...$args ) {}
	function apply_filters( $tag, $val ) { return $val; }
	function add_filter( ...$args ) { return true; }
	function add_action( ...$args ) { return true; }

	class UpdraftPlus_Database_Utility {
		public static function escape_table_name( $t ) {
			return '`' . str_replace( '`', '``', $t ) . '`';
		}
	}

	class S246_Logger {
		public function log( ...$args ) {}
		public function log_e( ...$args ) {}
		public function get_table_prefix( $override = false ) { return 'wp_'; }
	}

	class S246_Search_Replace {
		public $srdb_calls = array();
		public function icit_srdb_replacer( $from, $to, $tables, $page ) {
			$this->srdb_calls[] = array_keys( (array) $tables );
			return array(
				'errors'  => array(),
				'tables'  => count( (array) $tables ),
				'rows'    => 0,
				'change'  => 0,
				'updates' => 0,
				'end'     => microtime( true ),
				'start'   => microtime( true ),
			);
		}
	}

	class S246_Restorer_Holder {
		public $search_replace_obj;
		public function __construct() { $this->search_replace_obj = new S246_Search_Replace(); }
	}

	class S246_Wpdb {
		public $base_prefix = 'wp_';
		public $prefix      = 'wp_00001_';
		public $blogid      = 1;
		public $tables_present = array();
		public $row_lookup_tables = array();
		public $var_lookup_tables = array();
		public $missing_tables    = array();

		public function __construct( $layout ) {
			$this->prefix = 'padded' === $layout ? 'wp_00001_' : 'wp_';
			$suf = 'padded' === $layout ? array( 'wp_00001_', 'wp_00002_' ) : array( 'wp_', 'wp_2_' );
			$this->tables_present = array(
				$suf[0] . 'options', $suf[0] . 'posts',
				$suf[1] . 'options', $suf[1] . 'posts',
				'wp_blogs', 'wp_site', 'wp_sitemeta', 'wp_users', 'wp_usermeta',
			);
		}
		public function get_blog_prefix( $blog_id = null ) {
			$blog_id = (int) ( $blog_id ?? $this->blogid );
			if ( 'padded' === $GLOBALS['s246_layout'] ) {
				if ( $blog_id < 1 ) {
					return $this->base_prefix;
				}
				return $this->base_prefix . str_pad( (string) $blog_id, 5, '0', STR_PAD_LEFT ) . '_';
			}
			return ( 0 === $blog_id || 1 === $blog_id ) ? $this->base_prefix : $this->base_prefix . $blog_id . '_';
		}
		private function extract_table( $sql ) {
			if ( preg_match( '/\bFROM\s+`?([a-zA-Z0-9_]+)`?/i', $sql, $m ) ) {
				return $m[1];
			}
			return '';
		}
		private function track( $table ) {
			if ( $table && ! in_array( $table, $this->tables_present, true ) && ! in_array( $table, $this->missing_tables, true ) ) {
				$this->missing_tables[] = $table;
			}
		}
		public function get_row( $sql, $output = null ) {
			$t = $this->extract_table( $sql );
			$this->row_lookup_tables[] = $t;
			$this->track( $t );
			return (object) array( 'option_value' => 'http://old.example.test' );
		}
		public function get_var( $sql ) {
			$t = $this->extract_table( $sql );
			$this->var_lookup_tables[] = $t;
			$this->track( $t );
			return 'http://old.example.test';
		}
		public function get_results( $sql, $output = null ) {
			if ( false !== stripos( $sql, 'SHOW TABLES' ) ) {
				$out = array();
				foreach ( $this->tables_present as $t ) {
					$out[] = array( $t );
				}
				return $out;
			}
			// site / blogs table rows: [id/blog_id, domain, path, site_id]
			return array(
				array( '1', 'new.example.test', '/', '1' ),
				array( '2', 'new.example.test', '/blog2/', '1' ),
			);
		}
		public function query( $sql ) { return true; }
	}

	require $tmp_dir . '/includes/migrator-lite.php';

	$wpdb                 = new S246_Wpdb( $layout );
	$updraftplus          = new S246_Logger();
	$updraftplus_restorer = new S246_Restorer_Holder();
	$GLOBALS['wpdb']                 = $wpdb;
	$GLOBALS['updraftplus']          = $updraftplus;
	$GLOBALS['updraftplus_restorer'] = $updraftplus_restorer;

	$ref  = new ReflectionClass( 'UpdraftPlus_Migrator_Lite' );
	$mig  = $ref->newInstanceWithoutConstructor();

	$set = static function ( $prop, $val ) use ( $ref, $mig ) {
		$p = $ref->getProperty( $prop );
		$p->setAccessible( true );
		$p->setValue( $mig, $val );
	};
	$set( 'base_prefix', 'wp_' );
	$set( 'restore_options', array( 'updraft_restorer_replacesiteurl' => 1 ) );
	$set( 'old_siteurl', 'http://old.example.test' );
	$set( 'old_home', 'http://old.example.test' );
	$set( 'old_content', 'http://old.example.test/wp-content' );
	$set( 'siteurl', 'http://new.example.test' );
	$set( 'home', 'http://new.example.test' );
	$set( 'content', 'http://new.example.test/wp-content' );
	$set( 'restored_blogs', array(
		1 => array( 'domain' => 'new.example.test', 'path' => '/', 'site_id' => 1 ),
		2 => array( 'domain' => 'new.example.test', 'path' => '/blog2/', 'site_id' => 1 ),
	) );
	$set( 'tables_replaced', array() );
	$set( 'report', array( 'tables' => 0, 'rows' => 0, 'change' => 0, 'updates' => 0, 'timetaken' => 0, 'errors' => array() ) );
	$mig->new_blogid = null;

	$mig->updraftplus_restored_db( array(), 'wp_' );

	$p1_prefix = 'padded' === $layout ? 'wp_00001_' : 'wp_';
	$p2_prefix = 'padded' === $layout ? 'wp_00002_' : 'wp_2_';

	echo json_encode(
		array(
			'missing_tables_queried'  => $wpdb->missing_tables,
			'site1_options_checked'  => in_array( $p1_prefix . 'options', $wpdb->row_lookup_tables, true ),
			'site2_options_checked'  => in_array( $p2_prefix . 'options', array_merge( $wpdb->row_lookup_tables, $wpdb->var_lookup_tables ), true ),
			'row_lookup_tables'      => $wpdb->row_lookup_tables,
			'var_lookup_tables'      => $wpdb->var_lookup_tables,
		)
	);

	// Clean up temporary copy.
	unlink( $tmp_dir . '/includes/migrator-lite.php' );
	rmdir( $tmp_dir . '/includes' );
	rmdir( $tmp_dir );
}
