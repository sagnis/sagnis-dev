<?php
/**
 * CLI enabler for W3 Total Cache database cache config via W3TC's own Config API.
 * Runs BEFORE copying wp-content/db.php so this bootstrap uses stock $wpdb.
 * Usage: php issue229-enable-cache.php <wpDir> <hostWithPort> <resultJsonPath>
 */

$wp_dir     = rtrim( (string) ( $argv[1] ?? '' ), '/' );
$http_host  = (string) ( $argv[2] ?? '127.0.0.1' );
$result_out = (string) ( $argv[3] ?? '' );

$_SERVER['HTTP_HOST']   = $http_host;
$_SERVER['SERVER_NAME'] = preg_replace( '/:.*$/', '', $http_host );
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['PHP_SELF']    = '/index.php';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['SERVER_PORT'] = (string) ( (int) parse_url( 'http://' . $http_host, PHP_URL_PORT ) ?: 80 );
if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}

require $wp_dir . '/wp-load.php';
require_once $wp_dir . '/wp-content/plugins/w3-total-cache/w3-total-cache-api.php';

$w3tc_cfg_dir = WP_CONTENT_DIR . '/w3tc-config';
if ( ! is_dir( $w3tc_cfg_dir ) ) {
	mkdir( $w3tc_cfg_dir, 0755, true );
}
if ( ! is_dir( WP_CONTENT_DIR . '/cache' ) ) {
	mkdir( WP_CONTENT_DIR . '/cache', 0755, true );
}

$res = array( 'written_blogs' => array(), 'errors' => array() );
foreach ( array( 0, 1, 2 ) as $bid ) {
	try {
		$cfg = new \W3TC\Config( $bid );
		$cfg->set( 'dbcache.enabled', true );
		$cfg->set( 'dbcache.engine', 'file' );
		$cfg->set( 'dbcache.lifetime', 3600 );
		$cfg->set( 'dbcache.debug', false );
		$cfg->save();
		$res['written_blogs'][] = $bid;
	} catch ( Throwable $e ) {
		$res['errors'][ $bid ] = $e->getMessage();
	}
}

// Clear W3TC config cache so next processes read fresh config from disk.
if ( class_exists( '\W3TC\ConfigCache' ) ) {
	foreach ( array( 0, 1, 2 ) as $bid ) {
		try { \W3TC\ConfigCache::remove_item( $bid, false ); } catch ( Throwable $e ) {}
	}
}

$res['config_files'] = array_values( array_map( 'basename', glob( $w3tc_cfg_dir . '/*.php' ) ) );
$cfg_now = \W3TC\Dispatcher::config();
$res['dispatcher_config'] = array(
	'dbcache.enabled' => (bool) $cfg_now->get_boolean( 'dbcache.enabled' ),
	'dbcache.engine'  => $cfg_now->get_string( 'dbcache.engine' ),
);
$res['wpdb_class_during_enabler'] = get_class( $wpdb );

file_put_contents( $result_out, json_encode( $res, JSON_UNESCAPED_SLASHES ) );
