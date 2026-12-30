<?php
/**
 * Issue #300 regression tests: Multisite constants restored before object cache init.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$assertions = 0;
$check      = static function ( $cond, $msg ) use ( &$assertions ) {
	++$assertions;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
};

// 1. Static load order in wp-settings.php and patch 0001.
$settings = (string) file_get_contents( ABSPATH . 'wp-settings.php' );
$p_setdb  = strpos( $settings, 'wp_set_wpdb_vars();' );
$p_msl    = strpos( $settings, "require ABSPATH . WPINC . '/sagnis/ms-layout.php';" );
$p_cache  = strpos( $settings, 'wp_start_object_cache();' );
$p_deflt  = strpos( $settings, "require ABSPATH . WPINC . '/default-filters.php';" );
$p_boot   = strpos( $settings, "require ABSPATH . WPINC . '/sagnis/bootstrap.php';" );
$p_msinit = strpos( $settings, "require ABSPATH . WPINC . '/ms-settings.php';" );

$check( false !== $p_msl && false !== $p_cache && $p_setdb < $p_msl && $p_msl < $p_cache, 'ms-layout.php loads after wp_set_wpdb_vars() and before wp_start_object_cache()' );
$check( $p_cache < $p_deflt && $p_deflt < $p_boot && $p_boot < $p_msinit, 'Bootstrap v1 module load order default-filters < Sagnis bootstrap < ms-settings remains unchanged' );

$patch = (string) file_get_contents( dirname( ABSPATH ) . '/patches/core/0013-editable-site-domain-path.patch' );
unset( $patch );
$p0001 = (string) file_get_contents( dirname( ABSPATH ) . '/patches/core/0001-load-sagnis-bootstrap.patch' );
$check( false !== strpos( $p0001, "require ABSPATH . WPINC . '/sagnis/ms-layout.php';" ), 'Patch 0001 contains pre-object-cache ms-layout.php require' );

$installerSrc = (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/installer.php' );
$check( false !== strpos( $installerSrc, "require_once __DIR__ . '/ms-layout.php';" ), 'installer.php still loads ms-layout.php when required directly' );

// 2. Behavioral test: real WP_Object_Cache with simulated marker-bootstrapped constants.
$GLOBALS['t300_opts'] = array(
	'wp_sitemeta'       => array( 'sagnis_site_table_width' => '5' ),
	'wp_00001_options'  => array( 'sagnis_multisite_network' => serialize( array( 'domain' => 'net.example.test', 'path' => '/' ) ) ),
);
$GLOBALS['blog_id'] = 1;

function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['t300_filters'][ $tag ] = array( $cb, $args );
	return true;
}
function apply_filters( $tag, $value, ...$args ) {
	if ( isset( $GLOBALS['t300_filters'][ $tag ] ) ) {
		list( $cb, $num ) = $GLOBALS['t300_filters'][ $tag ];
		$value = $cb( $value, ...array_slice( $args, 0, max( 0, $num - 1 ) ) );
	}
	return $value;
}
function maybe_unserialize( $v ) {
	$u = @unserialize( (string) $v );
	return false === $u && 'b:0;' !== $v ? $v : $u;
}
function is_multisite() {
	return defined( 'MULTISITE' ) && MULTISITE;
}
function get_current_blog_id() {
	return (int) $GLOBALS['blog_id'];
}

// Minimal $wpdb stub matching the queries made by ms-layout.php before bootstrap.
class T300_WPDB_Stub {
	public $base_prefix = 'wp_';
	public $prefix      = 'wp_';
	public $options     = 'wp_options';
	public $sitemeta    = 'wp_sitemeta';
	public $last_error  = '';
	public $blogid      = 1;
	public $tables_map  = array();

	public function suppress_errors( $s = true ) {
		return true;
	}
	public function prepare( $sql, ...$args ) {
		if ( isset( $args[0] ) && is_string( $args[0] ) ) {
			$sql = str_replace( '%i', $args[0], $sql );
		}
		return $sql;
	}
	public function get_var( $sql ) {
		// sitemeta width lookup
		if ( false !== strpos( $sql, 'wp_sitemeta' ) ) {
			return $GLOBALS['t300_opts']['wp_sitemeta']['sagnis_site_table_width'] ?? null;
		}
		// marker lookup from current options table
		if ( false !== strpos( $sql, $this->options ) ) {
			return $GLOBALS['t300_opts'][ $this->options ]['sagnis_multisite_network'] ?? null;
		}
		return null;
	}
	public function set_blog_id( $id ) {
		$this->blogid = (int) $id;
		$old          = $this->prefix;
		$this->prefix = apply_filters( 'wpdb_blog_prefix', 'wp_' . $id . '_', $id, 'wp_' );
		$this->options = $this->prefix . 'options';
		return $old;
	}
	public function tables( $scope ) {
		return array();
	}
}
$GLOBALS['wpdb'] = new T300_WPDB_Stub();

// Simulate wp-settings.php sequence: wp_set_wpdb_vars ran (base_prefix set).
// Simulate a DB drop-in (e.g. LudicrousDB) starting default object cache before ms-layout.php.
require ABSPATH . 'wp-includes/class-wp-object-cache.php';
function wp_using_ext_object_cache() { return false; }
function wp_cache_init() { $GLOBALS['wp_object_cache'] = new WP_Object_Cache(); }
$pre_cache = new WP_Object_Cache();
$GLOBALS['wp_object_cache'] = $pre_cache;
require ABSPATH . 'wp-includes/sagnis/ms-layout.php';
$cache = $wp_object_cache;
$check( $cache !== $pre_cache, 'ms-layout.php rebuilt default cache that a DB drop-in initialized before Multisite constants were restored' );
$ref   = new ReflectionProperty( 'WP_Object_Cache', 'multisite' );
$ref->setAccessible( true );
$check( is_multisite() && true === $ref->getValue( $cache ), 'WP_Object_Cache constructed after ms-layout.php has multisite flag = true' );
$check( $GLOBALS['wpdb']->options === 'wp_00001_options' && defined( 'SAGNIS_SITE_TABLE_WIDTH' ) && SAGNIS_SITE_TABLE_WIDTH === 5, 'Site 1 options table bound to padded prefix before Multisite init' );

$cache->add_global_groups( array( 'sites' ) );
$cache->set( 'blogname', 'Site One Name', 'options' );
$cache->switch_to_blog( 2 );
$GLOBALS['blog_id'] = 2;
$check( $cache->get( 'blogname', 'options' ) === false, 'Cache miss for site 2 option instead of leaking site 1 cached value' );
$cache->set( 'blogname', 'Site Two Name', 'options' );
$cache->switch_to_blog( 1 );
$GLOBALS['blog_id'] = 1;
$check( $cache->get( 'blogname', 'options' ) === 'Site One Name', 'Site 1 cached option intact after switching to site 2 and back' );

printf( "Sagnis issue #300 object cache initialization tests passed (%d assertions).\n", $assertions );
