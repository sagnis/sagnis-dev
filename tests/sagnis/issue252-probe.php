<?php
/**
 * HTTP probe for #252 native MySQL/MariaDB boundary tests (runs via php -S in wp-content/s252-probe.php).
 */

$token_file = dirname( __DIR__ ) . '/wp-content/mu-plugins/s252-auth.php';
if ( is_file( $token_file ) ) {
	require_once $token_file;
}
$exp = defined( 'S252_PROBE_TOKEN' ) ? (string) S252_PROBE_TOKEN : '';
$got = (string) ( $_SERVER['HTTP_X_S252_TOKEN'] ?? '' );
if ( '' === $exp || ! hash_equals( $exp, $got ) ) {
	http_response_code( 403 );
	echo 'forbidden';
	exit;
}

$pf = (string) ( $_SERVER['HTTP_X_S252_PAYLOAD_FILE'] ?? '' );
$P  = json_decode( (string) ( is_file( $pf ) ? file_get_contents( $pf ) : '' ), true );
if ( ! is_array( $P ) ) {
	$P = array();
}

if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
@set_time_limit( 0 );

$GLOBALS['S252_OUT'] = array( 'action' => (string) ( $P['action'] ?? 'inspect' ), 'completed' => false, 'flushed' => false );
function s252_flush() {
	if ( ! empty( $GLOBALS['S252_OUT']['flushed'] ) ) {
		return;
	}
	$GLOBALS['S252_OUT']['flushed'] = true;
	$GLOBALS['S252_OUT']['last_php_error'] = error_get_last();
	if ( ! headers_sent() ) {
		http_response_code( 200 );
		header( 'Content-Type: application/json' );
	}
	echo "\n===S252JSON===\n" . json_encode( $GLOBALS['S252_OUT'], JSON_UNESCAPED_SLASHES );
}
register_shutdown_function( 's252_flush' );

require dirname( __DIR__ ) . '/wp-load.php';
$GLOBALS['S252_OUT']['wp_load_completed'] = true;
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';

$action = (string) ( $P['action'] ?? 'inspect' );
$out    = &$GLOBALS['S252_OUT'];

try {
	global $wpdb;

	if ( 'inspect' === $action ) {
		$out['state'] = array(
			'wpdb_class'          => get_class( $wpdb ),
			'is_multisite'        => is_multisite(),
			'blog_id'             => get_current_blog_id(),
			'prefix'              => $wpdb->prefix,
			'base_prefix'         => $wpdb->base_prefix,
			'min_width_const'     => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? (int) SAGNIS_SITE_TABLE_WIDTH : null,
			'get_blog_prefix_1'   => $wpdb->get_blog_prefix( 1 ),
			'get_blog_prefix_2'   => $wpdb->get_blog_prefix( 2 ),
			'get_blog_prefix_99'  => $wpdb->get_blog_prefix( 99 ),
			'get_blog_prefix_100' => $wpdb->get_blog_prefix( 100 ),
			'next_site_id'        => sagnis_site_table_get_next_site_id_for_preflight(),
			'blogs_rows'          => $wpdb->get_col( "SELECT blog_id FROM {$wpdb->blogs} ORDER BY blog_id" ),
		);
		if ( function_exists( 'sagnis_site_health_site_table_headroom_test' ) ) {
			$sh = sagnis_site_health_site_table_headroom_test();
			$out['site_health_headroom'] = array( 'status' => $sh['status'] ?? null, 'test' => $sh['test'] ?? null, 'badge_color' => $sh['badge']['color'] ?? null );
		}
	} elseif ( 'create_blog' === $action ) {
		if ( ! empty( $P['extra_table'] ) ) {
			$extra_table = (string) $P['extra_table'];
			add_filter( 'sagnis.site_table_preflight_additional_tables', static function ( $tables ) use ( $extra_table ) {
				$tables[] = $extra_table;
				return $tables;
			}, 10, 1 );
		}
		$domain = (string) ( $P['domain'] ?? parse_url( home_url(), PHP_URL_HOST ) );
		$port   = (int) parse_url( home_url(), PHP_URL_PORT );
		if ( $port && false === strpos( $domain, ':' ) ) {
			$domain .= ':' . $port;
		}
		$path  = (string) ( $P['path'] ?? '/site-' . substr( md5( (string) microtime() ), 0, 6 ) . '/' );
		$title = (string) ( $P['title'] ?? 'S252 Site' );
		$res   = wpmu_create_blog( $domain, $path, $title, 1, array( 'public' => 1 ), 1 );
		if ( is_wp_error( $res ) ) {
			$out['create_result'] = array( 'wp_error' => $res->get_error_code(), 'message' => $res->get_error_message(), 'data' => $res->get_error_data() );
		} else {
			$out['create_result'] = $res;
			if ( is_numeric( $res ) ) {
				$bid = (int) $res;
				switch_to_blog( $bid );
				update_option( 'blogname', 'S252 Blog ' . $bid );
				$pid = wp_insert_post( array( 'post_title' => 'S252_MARKER_POST_BLOG_' . $bid, 'post_content' => 'Boundary test post', 'post_status' => 'publish', 'post_author' => 1, 'post_type' => 'post' ) );
				$out['blog_info'] = array(
					'blog_id'         => get_current_blog_id(),
					'prefix'          => $wpdb->prefix,
					'get_blog_prefix' => $wpdb->get_blog_prefix( $bid ),
					'options_table'   => $wpdb->options,
					'posts_table'     => $wpdb->posts,
					'blogname'        => get_option( 'blogname' ),
					'marker_post_id'  => $pid,
					'insert_error'    => $wpdb->last_error,
				);
				restore_current_blog();
			}
		}
		$out['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$out['blog_id_after'] = get_current_blog_id();
		$out['preflight_last'] = isset( $GLOBALS['sagnis_last_site_table_preflight'] ) ? array(
			'site_id' => $GLOBALS['sagnis_last_site_table_preflight']['site_id'],
			'min_width' => $GLOBALS['sagnis_last_site_table_preflight']['min_width'],
			'exceeds_min_width' => $GLOBALS['sagnis_last_site_table_preflight']['exceeds_min_width'],
			'longest_length' => $GLOBALS['sagnis_last_site_table_preflight']['longest_length'],
			'valid' => $GLOBALS['sagnis_last_site_table_preflight']['valid'],
		) : null;
	} elseif ( 'direct_wp_insert_site' === $action ) {
		// Also verify direct wp_insert_site() callers hit the same pre-write preflight.
		$domain = (string) parse_url( home_url(), PHP_URL_HOST );
		$port   = (int) parse_url( home_url(), PHP_URL_PORT );
		if ( $port ) { $domain .= ':' . $port; }
		$res = wp_insert_site( array( 'domain' => $domain, 'path' => '/direct-' . substr( md5( (string) microtime() ), 0, 6 ) . '/', 'title' => 'Direct Site' ) );
		$out['direct_insert_result'] = is_wp_error( $res ) ? array( 'wp_error' => $res->get_error_code(), 'message' => $res->get_error_message() ) : $res;
	}

	$out['completed'] = true;
} catch ( Throwable $e ) {
	$out['top_exception'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage() );
}

s252_flush();
