<?php
/**
 * PHP-only mixed-address resolver contract tests (#189).
 */

$root   = dirname( __DIR__, 2 );
$source = (string) file_get_contents( $root . '/src/wp-includes/sagnis/resolver.php' );
$checks = array(
	array( 'function sagnis_resolver_host', 'normalizes request hosts' ),
	array( 'function sagnis_resolver_path', 'normalizes request paths' ),
	array( 'HTTP_HOST', 'uses the direct host and not forwarded headers' ),
	array( 'rawurldecode', 'decodes request paths consistently' ),
	array( '%(?:2f|5c|2e|00)', 'rejects ambiguous encoded paths' ),
	array( 'sagnis_domain_mapping', 'resolves explicit Sagnis mappings' ),
	array( "'active' !==", 'rejects inactive mappings' ),
	array( 'empty( $mapping[\'verified\'] )', 'rejects unverified mappings' ),
	array( 'str_starts_with( $path, $claim_path )', 'supports root and subdirectory addresses' ),
	array( 'usort( $candidates', 'selects the most specific path' ),
	array( 'return false;', 'fails closed for unknown or ambiguous requests' ),
);
foreach ( $checks as $check ) {
	if ( false === strpos( $source, $check[0] ) ) {
		fwrite( STDERR, "FAIL: {$check[1]}\n" );
		exit( 1 );
	}
}
echo 'Sagnis issue #189 tests passed (' . count( $checks ) . " assertions).\n";

// Runtime query-count and segment-boundary checks (#332).
if ( ! function_exists( 'trailingslashit' ) ) {
	function trailingslashit( $string ) {
		return rtrim( (string) $string, '/' ) . '/';
	}
}
if ( ! function_exists( 'maybe_unserialize' ) ) {
	function maybe_unserialize( $value ) {
		$unserialized = @unserialize( (string) $value );
		return false !== $unserialized || 'b:0;' === $value ? $unserialized : $value;
	}
}
if ( ! class_exists( 'WP_Site' ) ) {
	class WP_Site {
		public $blog_id;
		public $site_id;
		public $domain;
		public $path;
		public function __construct( $row ) {
			foreach ( (array) $row as $key => $val ) {
				$this->$key = $val;
			}
		}
	}
}
if ( ! class_exists( 'WP_Network' ) ) {
	class WP_Network {
		public static function get_by_path( $host, $path, $segments = null ) {
			return (object) array( 'domain' => $host, 'path' => $path );
		}
	}
}

class Sagnis_Resolver_Test_WPDB {
	public $base_prefix = 'wp_';
	public $blogs = 'wp_blogs';
	public $queries = array();
	public $prepared = array();
	public $results_queue = array();
	public $var_value = null;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$this->prepared[] = array( 'query' => $query, 'args' => $args );
		foreach ( $args as $arg ) {
			$pos_s = strpos( $query, '%s' );
			$pos_d = strpos( $query, '%d' );
			if ( false !== $pos_d && ( false === $pos_s || $pos_d < $pos_s ) ) {
				$query = substr_replace( $query, (string) (int) $arg, $pos_d, 2 );
			} elseif ( false !== $pos_s ) {
				$query = substr_replace( $query, "'" . addslashes( (string) $arg ) . "'", $pos_s, 2 );
			}
		}
		return $query;
	}

	public function get_results( $sql ) {
		$this->queries[] = $sql;
		if ( empty( $this->results_queue ) ) {
			return array();
		}
		return array_shift( $this->results_queue );
	}

	public function get_var( $sql ) {
		$this->queries[] = $sql;
		return $this->var_value;
	}
}

define( 'ABSPATH', $root . '/src/' );
require_once $root . '/src/wp-includes/sagnis/resolver.php';

$assertions = 0;
$assert     = static function ( $cond, $msg ) use ( &$assertions ) {
	++$assertions;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
};

$invoke = static function ( Sagnis_Resolver_Test_WPDB $wpdb, $host, $uri, $https = '' ) {
	$GLOBALS['wpdb']            = $wpdb;
	$_SERVER['HTTP_HOST']       = $host;
	$_SERVER['REQUEST_URI']     = $uri;
	$_SERVER['HTTPS']           = $https;
	$GLOBALS['sagnis_current_domain_mapping'] = null;
	return sagnis_resolve_request_site();
};

$mapping_row = static function ( $blog_id, $domain, $path, $status = 'active', $verified = true ) {
	return (object) array(
		'blog_id'    => $blog_id,
		'meta_value' => serialize(
			array(
				'domain'   => $domain,
				'path'     => $path,
				'scheme'   => 'http',
				'status'   => $status,
				'verified' => $verified,
			)
		),
	);
};
$blog_row = static function ( $blog_id, $domain, $path ) {
	return (object) array(
		'blog_id' => $blog_id,
		'site_id' => 1,
		'domain'  => $domain,
		'path'    => $path,
	);
};

// 1. Zero mappings in blogmeta: exactly 1 SQL query, no blogs query, returns null.
$wpdb = new Sagnis_Resolver_Test_WPDB();
$wpdb->results_queue = array( array() );
$res = $invoke( $wpdb, 'unmapped.test', '/hello/' );
$assert( null === $res, 'no mappings returns null so Core handles bootstrap' );
$assert( 1 === count( $wpdb->queries ), 'no mappings executes exactly 1 SQL query' );
$assert( false === strpos( $wpdb->queries[0], 'wp_blogs' ), 'no mappings never queries the blogs table' );

// Query failure / missing base_prefix fail safe to null.
$wpdb = new Sagnis_Resolver_Test_WPDB();
$wpdb->results_queue = array( null );
$res = $invoke( $wpdb, 'unmapped.test', '/' );
$assert( null === $res && 1 === count( $wpdb->queries ), 'batch query failure returns null after 1 query' );
$wpdb = new Sagnis_Resolver_Test_WPDB();
$wpdb->base_prefix = '';
$res = $invoke( $wpdb, 'unmapped.test', '/' );
$assert( null === $res && 0 === count( $wpdb->queries ), 'empty base_prefix returns null without queries' );

// 2. Three sites with mappings: at most 2 SQL queries total regardless of blog count.
$wpdb = new Sagnis_Resolver_Test_WPDB();
$wpdb->results_queue = array(
	array(
		$mapping_row( 1, 'one.test', '/foo' ),
		$mapping_row( 2, 'two.test', '/' ),
		$mapping_row( 3, 'three.test', '/bar', 'inactive', false ),
	),
	array( $blog_row( 1, 'one.test', '/old' ), $blog_row( 2, 'two.test', '/two' ), $blog_row( 3, 'three.test', '/three' ) ),
);
$res = $invoke( $wpdb, 'one.test', '/foo/' );
$assert( $res instanceof WP_Site && 1 === (int) $res->blog_id, 'mapping resolves to expected WP_Site' );
$assert( 2 === count( $wpdb->queries ), 'multiple mappings execute at most 2 SQL queries total' );
$assert( false !== strpos( $wpdb->queries[1], 'WHERE blog_id IN (1, 2, 3)' ), 'candidate blogs queried only for mapped blog IDs' );
$assert( '/foo' === $res->path, 'resolved site path assigned from mapping' );

// 3. Segment boundary: /foo matches /foo/ and /foo/bar/ but NOT /foobar/.
foreach ( array( '/foo/', '/foo/bar/' ) as $uri ) {
	$wpdb = new Sagnis_Resolver_Test_WPDB();
	$wpdb->results_queue = array( array( $mapping_row( 5, 'foo.test', '/foo' ) ), array( $blog_row( 5, 'foo.test', '/foo' ) ) );
	$res = $invoke( $wpdb, 'foo.test', $uri );
	$assert( $res instanceof WP_Site && 5 === (int) $res->blog_id, "path /foo matches {$uri}" );
	$assert( 2 === count( $wpdb->queries ), 'boundary match uses at most 2 queries' );
}
$wpdb = new Sagnis_Resolver_Test_WPDB();
$wpdb->results_queue = array( array( $mapping_row( 5, 'foo.test', '/foo' ) ), array( $blog_row( 5, 'foo.test', '/foo' ) ) );
$res = $invoke( $wpdb, 'foo.test', '/foobar/' );
$assert( false === $res, 'mapping path /foo does NOT match /foobar/' );
$assert( 2 === count( $wpdb->queries ), 'non-matching boundary fails closed with 2 queries' );

// Root path '/' still matches root and subpaths cleanly.
foreach ( array( '/', '/anything/deep/' ) as $uri ) {
	$wpdb = new Sagnis_Resolver_Test_WPDB();
	$wpdb->results_queue = array( array( $mapping_row( 6, 'root.test', '/' ) ), array( $blog_row( 6, 'root.test', '/' ) ) );
	$res = $invoke( $wpdb, 'root.test', $uri );
	$assert( $res instanceof WP_Site && 6 === (int) $res->blog_id, "root path '/' matches {$uri}" );
}

// Unverified/inactive mappings still fail closed when host does not match an active claim.
$wpdb = new Sagnis_Resolver_Test_WPDB();
$wpdb->results_queue = array( array( $mapping_row( 7, 'unverified.test', '/', 'active', false ) ), array( $blog_row( 7, 'unverified.test', '/' ) ) );
$res = $invoke( $wpdb, 'other.test', '/' );
$assert( false === $res, 'unverified mappings keep fail-closed false on host miss' );

// Batch loader takes the first (latest meta_id) row per blog_id and ignores invalid payloads.
$wpdb = new Sagnis_Resolver_Test_WPDB();
$first = $mapping_row( 9, 'latest.test', '/latest' );
$older = $mapping_row( 9, 'older.test', '/older' );
$wpdb->results_queue = array( array( $first, $older ) );
$all = sagnis_resolver_all_mappings();
$assert( 1 === count( $all ) && 'latest.test' === $all[9]['domain'], 'batch loader keeps latest row per blog_id' );

// Legacy per-site helper remains available for external callers.
$wpdb->var_value = serialize( array( 'domain' => 'legacy.test' ) );
$legacy = sagnis_resolver_mapping( 9 );
$assert( is_array( $legacy ) && 'legacy.test' === $legacy['domain'], 'sagnis_resolver_mapping remains functional' );

echo "Sagnis issue #189 resolver runtime tests passed ({$assertions} assertions).\n";
