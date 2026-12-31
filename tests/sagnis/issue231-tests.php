<?php
/**
 * Issue #231 regression tests: programmatic WP_INSTALLING bootstrap prepares
 * padded table layout before replacement wp_install() runs.
 */

$mode = '';
foreach ( $argv as $arg ) {
	if ( 0 === strpos( $arg, '--child=' ) ) {
		$mode = substr( $arg, 8 );
	}
}

if ( '' !== $mode ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
	define( 'WP_INSTALLING', true );

	$GLOBALS['test_blog_installed']    = 'existing_db' === $mode;
	$GLOBALS['test_seeded_width']      = 'existing_width' === $mode ? '5' : null;
	$GLOBALS['test_dbdelta_calls']     = array();
	$GLOBALS['test_sitemeta_inserts']  = array();

	require ABSPATH . 'wp-includes/plugin.php';

	function is_multisite() {
		return false;
	}
	function is_blog_installed() {
		return $GLOBALS['test_blog_installed'];
	}
	function wp_die( $msg = '' ) {
		throw new RuntimeException( 'wp_die: ' . $msg );
	}
	function esc_html__( $text, $domain = null ) {
		unset( $domain );
		return $text;
	}
	function wp_get_db_schema( $scope = 'all', $blog_id = null ) {
		unset( $blog_id );
		return array( 'scope' => $scope );
	}
	function dbDelta( $queries = '', $execute = true ) {
		$GLOBALS['test_dbdelta_calls'][] = $queries;
		return array();
	}
	function wp_roles() {
		static $r = null;
		if ( ! $r ) {
			$r = new class() {
				public $site_id = 0;
				public function for_site( $site_id ) {
					$this->site_id = (int) $site_id;
				}
			};
		}
		return $r;
	}

	class FakeLayoutWpdb {
		public $base_prefix = 'test_';
		public $prefix      = 'test_';
		public $blogid      = 1;
		public $sitemeta    = 'test_sitemeta';
		public $site        = 'test_site';
		public $blogs       = 'test_blogs';
		public $usermeta    = 'test_usermeta';
		public $users       = 'test_users';
		public $options     = 'test_00001_options';
		public $last_error  = '';

		public function suppress_errors( $suppress = true ) {
			return true;
		}
		public function prepare( $query, ...$args ) {
			return $query . ' /* ' . json_encode( $args ) . ' */';
		}
		public function get_var( $sql ) {
			// Width metadata lookup in sitemeta.
			if ( false !== strpos( $sql, 'sagnis_site_table_width' ) && false !== strpos( $sql, 'test_sitemeta' ) ) {
				return $GLOBALS['test_seeded_width'];
			}
			// Marker lookup during bootstrap is skipped under WP_INSTALLING.
			return null;
		}
		public function tables( $scope = 'all', $prefix = true, $blog_id = 0 ) {
			if ( 'blog' === $scope ) {
				return array( 'posts' => 'posts', 'options' => 'options', 'postmeta' => 'postmeta', 'usermeta' => 'usermeta' );
			}
			return array( 'users' => 'users', 'usermeta' => 'usermeta' );
		}
		public function set_blog_id( $blog_id, $network_id = 0 ) {
			$this->blogid = (int) $blog_id;
			$blog_prefix  = apply_filters( 'wpdb_blog_prefix', $this->base_prefix, $this->blogid, $this->base_prefix );
			$this->prefix = $blog_prefix;
			$this->options = $blog_prefix . 'options';
			return $blog_id;
		}
		public function get_blog_prefix( $blog_id = null ) {
			$blog_id = (int) ( $blog_id ?? $this->blogid );
			$p       = $this->base_prefix;
			return apply_filters( 'wpdb_blog_prefix', $p, $blog_id, $this->base_prefix );
		}
		public function insert( $table, $row ) {
			$GLOBALS['test_sitemeta_inserts'][] = array( 'table' => $table, 'row' => $row );
			if ( 'test_sitemeta' === $table && 'sagnis_site_table_width' === ( $row['meta_key'] ?? '' ) ) {
				$GLOBALS['test_seeded_width'] = (string) $row['meta_value'];
			}
			return true;
		}
	}

	$wpdb = new FakeLayoutWpdb();
	$GLOBALS['wpdb'] = $wpdb;

	require ABSPATH . 'wp-includes/sagnis/installer.php';

	$before_hook_dbdelta  = count( $GLOBALS['test_dbdelta_calls'] );
	$before_hook_inserts  = count( $GLOBALS['test_sitemeta_inserts'] );
	$before_hook_prefix   = $wpdb->prefix;

	$GLOBALS['test_before_schema_actions'] = 0;
	add_action(
		'sagnis.before_install_schema',
		static function () {
			++$GLOBALS['test_before_schema_actions'];
		},
		9999
	);

	// Simulate wp-settings.php firing plugins_loaded (still before wp-load returns).
	do_action( 'plugins_loaded' );
	$after_bootstrap_before_schema_actions = $GLOBALS['test_before_schema_actions'];

	// Calling again after the hook must be a complete no-op.
	sagnis_site_table_prepare_layout();
	sagnis_site_table_prepare_layout();
	sagnis_run_before_install_schema_once();
	sagnis_run_before_install_schema_once();
	do_action( 'wp_before_install_schema' );

	echo json_encode(
		array(
			'prefix'              => $wpdb->prefix,
			'blog1'               => $wpdb->get_blog_prefix( 1 ),
			'blog2'               => $wpdb->get_blog_prefix( 2 ),
			'width_const'         => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? SAGNIS_SITE_TABLE_WIDTH : null,
			'dbdelta_count'       => count( $GLOBALS['test_dbdelta_calls'] ),
			'inserts_count'       => count( $GLOBALS['test_sitemeta_inserts'] ),
			'before_hook_dbdelta' => $before_hook_dbdelta,
			'before_hook_inserts' => $before_hook_inserts,
			'before_hook_prefix'  => $before_hook_prefix,
			'before_schema_after_bootstrap' => $after_bootstrap_before_schema_actions,
			'before_schema_after_repeat'    => $GLOBALS['test_before_schema_actions'],
			'multisite_wrapper_hook_priority' => has_action( 'wp_install', 'sagnis_initialize_multisite_from_wp_install' ),
			'multisite_wrapper_exists'         => function_exists( 'sagnis_initialize_multisite_from_wp_install' ),
			'old_multisite_direct_hook_absent' => false === has_action( 'wp_install', 'sagnis_initialize_multisite_on_install' ),
		)
	);
	exit( 0 );
}

$assertions = 0;
$check      = static function ( $condition, $message ) use ( &$assertions ) {
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
};

$run = static function ( $mode ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --child=' . escapeshellarg( $mode ) . ' 2>&1';
	exec( $cmd, $out, $rc );
	if ( 0 !== $rc ) {
		fwrite( STDERR, "Child {$mode} failed: " . implode( "\n", $out ) . "\n" );
		exit( 1 );
	}
	return json_decode( implode( "\n", $out ), true );
};

$fresh = $run( 'fresh' );
$check( 5 === $fresh['width_const'], 'Fresh WP_INSTALLING bootstrap defines SAGNIS_SITE_TABLE_WIDTH=5 before installer runs' );
$check( 'test_00001_' === $fresh['prefix'] && 'test_00001_' === $fresh['blog1'], 'Site 1 blog prefix becomes padded test_00001_' );
$check( 'test_00002_' === $fresh['blog2'], 'Site 2 resolves to padded test_00002_ through prefix filter' );
$check( 1 === $fresh['dbdelta_count'] && 1 === $fresh['inserts_count'], 'Fresh layout preparation is idempotent: one dbDelta and one width marker despite repeat calls' );
$check( 0 === $fresh['before_hook_dbdelta'] && 0 === $fresh['before_hook_inserts'] && 'test_' === $fresh['before_hook_prefix'], 'Layout prep runs on plugins_loaded, not prematurely during installer.php include' );
$check( 1 === $fresh['before_schema_after_bootstrap'] && 1 === $fresh['before_schema_after_repeat'], 'sagnis.before_install_schema fires once on WP_INSTALLING bootstrap despite repeat and wp_before_install_schema calls' );

$existing = $run( 'existing_db' );
$check( null === $existing['width_const'], 'Existing installed database never gets SAGNIS_SITE_TABLE_WIDTH defined during prep' );
$check( 'test_' === $existing['prefix'] && 0 === $existing['dbdelta_count'] && 0 === $existing['inserts_count'], 'Existing database layout is completely untouched' );
$check( 0 === $existing['before_schema_after_bootstrap'] && 1 === $existing['before_schema_after_repeat'], 'sagnis.before_install_schema once-guard still fires once on a later schema hook when bootstrap prep was skipped' );
$check( $fresh['multisite_wrapper_exists'] && 100 === $fresh['multisite_wrapper_hook_priority'] && $fresh['old_multisite_direct_hook_absent'], 'wp_install registers sagnis_initialize_multisite_from_wp_install at priority 100 instead of direct callback' );

$existing_width = $run( 'existing_width' );
$check( 'test_00001_' === $existing_width['prefix'] && 5 === $existing_width['width_const'], 'Existing persisted width meta adopts padded prefix' );
$check( 0 === $existing_width['dbdelta_count'] && 0 === $existing_width['inserts_count'], 'Existing width meta is adopted without dbDelta or duplicate inserts' );

// Idempotency within one request: direct repeat calls do not add extra writes.
// Verified by source guard presence plus child re-invocation check via include logic:
$src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/wp-includes/sagnis/installer.php' );
$check( false !== strpos( $src, 'sagnis_multisite_constant_blog_is_main()' ), 'WP_HOME/WP_SITEURL Multisite constant override restricted to main site so subsite options resolve' );
$check( false !== strpos( $src, 'function sagnis_site_table_prepare_layout()' ) && false !== strpos( $src, 'static $sagnis_preparing = false;' ), 'Layout prep has re-entrancy guard' );

printf( "Sagnis issue #231 programmatic layout tests passed (%d assertions).\n", $assertions );
