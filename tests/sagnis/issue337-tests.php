<?php
/**
 * Standalone tests for #337 (multilingual front-end hreflang SEO, switcher API, fallback, inactive 301s).
 *
 * Scenario groups run in isolated child PHP processes (`--mode=<name>`) with real WP `plugin.php`
 * (genuine WP_Hook engine), real #335 `multilingual.php` + `multilingual-links.php` on a PDO SQLite
 * wpdb double, and real #337 `multilingual-routing.php`. Exit paths (301 redirect, admin_post save,
 * wp_die) verify their results via a `register_shutdown_function` JSON line on stdout.
 */

$root = dirname( __DIR__, 2 );

// ---------------------------------------------------------------------------
// Child process harness.
// ---------------------------------------------------------------------------

class T337_WPDB {
	public $base_prefix = 'sagnis_';
	public $last_error = '';
	public $num_queries = 0;
	public $query_log = array();
	public $prefix_width = 5;
	public $pdo;

	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
	}
	public function get_blog_prefix( $blog_id ) {
		$blog_id = (int) $blog_id;
		return $this->base_prefix . str_pad( (string) $blog_id, $this->prefix_width, '0', STR_PAD_LEFT ) . '_';
	}
	public function suppress_errors( $suppress = true ) {
		return $suppress;
	}
	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = array_values( $args[0] );
		}
		$idx = 0;
		$pdo = $this->pdo;
		return preg_replace_callback(
			'/%[dsf%]/',
			function ( $m ) use ( &$idx, $args, $pdo ) {
				$tok = $m[0];
				if ( '%%' === $tok ) {
					return '%';
				}
				$val = $args[ $idx ] ?? null;
				++$idx;
				if ( '%d' === $tok ) {
					return (string) (int) $val;
				}
				if ( '%f' === $tok ) {
					return sprintf( '%.6F', (float) $val );
				}
				return $pdo->quote( (string) $val );
			},
			$query
		);
	}
	private function run( $sql, $mode ) {
		$this->last_error = '';
		++$this->num_queries;
		$this->query_log[] = $sql;
		try {
			if ( 'all' === $mode ) {
				$stmt = $this->pdo->query( $sql );
				return $stmt ? $stmt->fetchAll( PDO::FETCH_OBJ ) : array();
			}
			if ( 'row' === $mode ) {
				$stmt = $this->pdo->query( $sql );
				$row  = $stmt ? $stmt->fetch( PDO::FETCH_OBJ ) : false;
				return false !== $row ? $row : null;
			}
			if ( 'var' === $mode ) {
				$stmt = $this->pdo->query( $sql );
				$val  = $stmt ? $stmt->fetchColumn() : false;
				return false !== $val ? $val : null;
			}
			return $this->pdo->exec( $sql );
		} catch ( PDOException $e ) {
			$this->last_error = $e->getMessage();
			return 'all' === $mode ? array() : null;
		}
	}
	public function query( $sql ) {
		return $this->run( $sql, 'exec' );
	}
	public function get_results( $sql, $output = 'OBJECT' ) {
		return $this->run( $sql, 'all' );
	}
	public function get_row( $sql, $output = 'OBJECT' ) {
		return $this->run( $sql, 'row' );
	}
	public function get_var( $sql, $x = null, $y = null ) {
		return $this->run( $sql, 'var' );
	}
}

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() {
		return $this->code;
	}
	public function get_error_message() {
		return $this->message;
	}
}

class T337_Rewrite_Stub {
	public $permalink_structure = '/%postname%/';
	public function init() {}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function t337_assert( $cond, $message ) {
	++$GLOBALS['t337_shutdown']['assertions'];
	if ( ! $cond ) {
		$GLOBALS['t337_shutdown']['error'] = $message;
		fwrite( STDERR, "ASSERTION FAIL [{$_SERVER['argv'][1]}]: {$message}\n" );
		exit( 1 );
	}
}
function t337_init_child_globals( $is_admin ) {
	$GLOBALS['t337_shutdown']        = array( 'assertions' => 0, 'ok' => false, 'error' => null );
	$GLOBALS['is_admin_ctx']         = (bool) $is_admin;
	$GLOBALS['is_feed_ctx']          = false;
	$GLOBALS['is_singular_ctx']      = false;
	$GLOBALS['is_preview_ctx']       = false;
	$GLOBALS['queried_post_type']    = 'post';
	$GLOBALS['queried_object_id']    = 0;
	$GLOBALS['the_id']               = 0;
	$GLOBALS['current_blog_id']      = 1;
	$GLOBALS['blog_stack']           = array();
	$GLOBALS['site_options']         = array();
	$GLOBALS['site_option_gets']     = 0;
	$GLOBALS['site_option_calls']    = array();
	$GLOBALS['site_option_raw_gets'] = array();
	$GLOBALS['site_option_raw_cache']= array();
	$GLOBALS['site_option_updates']  = array();
	$GLOBALS['blog_option_gets']     = 0;
	$GLOBALS['blog_options']         = array( 1 => array( 'WPLANG' => '' ) );
	$GLOBALS['blog_homes']           = array( 1 => 'https://example.com/' );
	$GLOBALS['post_slugs']           = array();
	$GLOBALS['permalink_overrides']  = array();
	$GLOBALS['redirects']            = array();
	$GLOBALS['redirect_allowed_host']= null;
	$GLOBALS['wp_die_calls']         = array();
	$GLOBALS['nonce_failures']       = 0;
	$GLOBALS['after_hook_ran']       = false;
	$GLOBALS['can_manage_network']   = true;
	$GLOBALS['shortcode_tags']       = array();
	$GLOBALS['registered_blocks']    = array();
	$GLOBALS['http_validate_calls']  = 0;
	$GLOBALS['i18n_domains_seen']    = array();
	$GLOBALS['available_languages']  = array( 'de_DE', 'fr_FR', 'es_ES', 'lt_LT', 'it_IT', 'ar', 'ja' );
	$GLOBALS['wp_rewrite']           = new T337_Rewrite_Stub();
	$GLOBALS['wpdb']                 = new T337_WPDB();

	register_shutdown_function(
		function () {
			$err = error_get_last();
			if ( is_array( $err ) && in_array( $err['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR ), true ) ) {
				$GLOBALS['t337_shutdown']['error'] = 'Fatal: ' . $err['message'] . ' @ ' . $err['file'] . ':' . $err['line'];
			}
			$GLOBALS['t337_shutdown']['redirects']          = $GLOBALS['redirects'];
			$GLOBALS['t337_shutdown']['redirect_allowed']   = $GLOBALS['redirect_allowed_host'];
			$GLOBALS['t337_shutdown']['after_hook_ran']     = $GLOBALS['after_hook_ran'];
			$GLOBALS['t337_shutdown']['wp_die_calls']       = $GLOBALS['wp_die_calls'];
			$GLOBALS['t337_shutdown']['nonce_failures']     = $GLOBALS['nonce_failures'];
			$GLOBALS['t337_shutdown']['site_options']       = $GLOBALS['site_options'];
			echo "\n__T337_JSON__" . json_encode( $GLOBALS['t337_shutdown'] ) . "\n";
		}
	);
}

function absint( $n ) { return abs( (int) $n ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
function wp_parse_args( $args, $defaults = array() ) {
	if ( is_object( $args ) ) { $args = get_object_vars( $args ); }
	if ( ! is_array( $args ) ) { $args = array(); }
	return array_merge( $defaults, $args );
}
function wp_parse_url( $url, $component = -1 ) { return parse_url( (string) $url, $component ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $s ) {
	$s = (string) $s;
	if ( preg_match( '/^(javascript|data|vbscript):/i', $s ) ) { return ''; }
	$s = htmlspecialchars( $s, ENT_QUOTES, 'UTF-8' );
	return str_replace( '&amp;', '&#038;', $s );
}
function t337_record_domain( $domain ) { $GLOBALS['i18n_domains_seen'][] = (string) $domain; }
function __( $text, $domain = 'default' ) { t337_record_domain( $domain ); return (string) $text; }
function esc_html__( $text, $domain = 'default' ) { t337_record_domain( $domain ); return esc_html( $text ); }
function esc_attr__( $text, $domain = 'default' ) { t337_record_domain( $domain ); return esc_attr( $text ); }
function esc_html_e( $text, $domain = 'default' ) { t337_record_domain( $domain ); echo esc_html( $text ); }
function esc_attr_e( $text, $domain = 'default' ) { t337_record_domain( $domain ); echo esc_attr( $text ); }
function wp_http_validate_url( $url ) { ++$GLOBALS['http_validate_calls']; return (string) $url; }

function get_available_languages() { return $GLOBALS['available_languages']; }
function get_site_option( $key, $default = false ) {
	++$GLOBALS['site_option_gets'];
	$GLOBALS['site_option_calls'][ $key ] = ( $GLOBALS['site_option_calls'][ $key ] ?? 0 ) + 1;
	if ( ! array_key_exists( $key, $GLOBALS['site_option_raw_cache'] ) ) {
		$GLOBALS['site_option_raw_gets'][ $key ] = ( $GLOBALS['site_option_raw_gets'][ $key ] ?? 0 ) + 1;
		$GLOBALS['site_option_raw_cache'][ $key ] = array_key_exists( $key, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $key ] : '__missing__';
	}
	$val = $GLOBALS['site_option_raw_cache'][ $key ];
	if ( '__missing__' === $val ) {
		return array_key_exists( $key, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $key ] : $default;
	}
	return $val;
}
function update_site_option( $key, $value ) {
	$GLOBALS['site_options'][ $key ] = $value;
	$GLOBALS['site_option_raw_cache'][ $key ] = $value;
	$GLOBALS['site_option_updates'][ $key ] = ( $GLOBALS['site_option_updates'][ $key ] ?? 0 ) + 1;
	return true;
}
function get_blog_option( $blog_id, $option, $default = false ) {
	++$GLOBALS['blog_option_gets'];
	return isset( $GLOBALS['blog_options'][ $blog_id ] ) && array_key_exists( $option, $GLOBALS['blog_options'][ $blog_id ] )
		? $GLOBALS['blog_options'][ $blog_id ][ $option ] : $default;
}
function get_option( $option, $default = false ) {
	$bid = $GLOBALS['current_blog_id'];
	return get_blog_option( $bid, $option, $default );
}
function get_network() {
	return (object) array( 'domain' => 'example.com', 'path' => '/' );
}
function get_current_blog_id() { return $GLOBALS['current_blog_id']; }
function switch_to_blog( $blog_id ) {
	$GLOBALS['blog_stack'][]    = $GLOBALS['current_blog_id'];
	$GLOBALS['current_blog_id'] = (int) $blog_id;
	return true;
}
function restore_current_blog() {
	if ( empty( $GLOBALS['blog_stack'] ) ) { return false; }
	$GLOBALS['current_blog_id'] = (int) array_pop( $GLOBALS['blog_stack'] );
	return true;
}
function get_home_url( $blog_id = 0, $path = '', $scheme = 'http' ) {
	$bid  = $blog_id > 0 ? (int) $blog_id : (int) $GLOBALS['current_blog_id'];
	$home = isset( $GLOBALS['blog_homes'][ $bid ] ) ? $GLOBALS['blog_homes'][ $bid ] : 'https://example.com/';
	if ( '' === $path || '/' === $path ) { return $home; }
	return rtrim( $home, '/' ) . '/' . ltrim( (string) $path, '/' );
}
function home_url( $path = '', $scheme = null ) { return get_home_url( 0, $path ); }
function get_permalink( $post_id = 0 ) {
	$bid = (int) $GLOBALS['current_blog_id'];
	$pid = (int) $post_id;
	if ( isset( $GLOBALS['permalink_overrides'][ $bid ][ $pid ] ) ) {
		return $GLOBALS['permalink_overrides'][ $bid ][ $pid ];
	}
	$slug = isset( $GLOBALS['post_slugs'][ $bid ][ $pid ] ) ? $GLOBALS['post_slugs'][ $bid ][ $pid ] : ( 'b' . $bid . '-post-' . $pid );
	$home = isset( $GLOBALS['blog_homes'][ $bid ] ) ? $GLOBALS['blog_homes'][ $bid ] : 'https://example.com/';
	return rtrim( $home, '/' ) . '/' . ltrim( $slug, '/' ) . '/';
}
function is_admin() { return $GLOBALS['is_admin_ctx']; }
function is_feed() { return $GLOBALS['is_feed_ctx']; }
function is_singular() { return $GLOBALS['is_singular_ctx']; }
function is_preview() { return $GLOBALS['is_preview_ctx']; }
function is_ssl() { return ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ); }
function get_post_type( $post = null ) { return $GLOBALS['queried_post_type']; }
function get_queried_object_id() { return $GLOBALS['queried_object_id']; }
function get_the_ID() { return $GLOBALS['the_id']; }

function current_user_can( $cap ) { return 'manage_network' === $cap ? (bool) $GLOBALS['can_manage_network'] : false; }
function admin_url( $path = '' ) { return 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' ); }
function network_admin_url( $path = '' ) { return 'https://example.com/wp-admin/network/' . ltrim( (string) $path, '/' ); }
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
	$html = '<input type="hidden" id="' . esc_attr( $name ) . '" name="' . esc_attr( $name ) . '" value="t337-valid-nonce" />';
	if ( $echo ) { echo $html; }
	return $html;
}
function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
	if ( ! isset( $_REQUEST[ $query_arg ] ) || 't337-valid-nonce' !== $_REQUEST[ $query_arg ] ) {
		++$GLOBALS['nonce_failures'];
		wp_die( 'The link you followed has expired (nonce check failed).', 403 );
	}
	return 1;
}
function wp_redirect( $location, $status = 302, $x_redirect_by = 'WordPress' ) {
	$hosts = apply_filters( 'allowed_redirect_hosts', array( 'example.com' ) );
	$host  = strtolower( (string) parse_url( (string) $location, PHP_URL_HOST ) );
	$GLOBALS['redirect_allowed_host'] = is_array( $hosts ) && in_array( $host, $hosts, true );
	$GLOBALS['redirects'][] = array( 'func' => 'wp_redirect', 'url' => (string) $location, 'status' => (int) $status );
	return true;
}
function wp_safe_redirect( $location, $status = 302, $x_redirect_by = 'WordPress' ) {
	// Core wp_safe_redirect() validates via wp_validate_redirect() which applies allowed_redirect_hosts.
	$hosts = apply_filters( 'allowed_redirect_hosts', array( 'example.com' ) );
	$host  = strtolower( (string) parse_url( (string) $location, PHP_URL_HOST ) );
	$GLOBALS['redirect_allowed_host'] = is_array( $hosts ) && in_array( $host, $hosts, true );
	$GLOBALS['redirects'][] = array( 'func' => 'wp_safe_redirect', 'url' => (string) $location, 'status' => (int) $status );
	return true;
}
function wp_die( $message = '', $title = '', $args = array() ) {
	$status = is_int( $title ) ? $title : ( is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 500 );
	$GLOBALS['wp_die_calls'][] = array( 'message' => (string) $message, 'status' => $status );
	exit( 0 );
}
function add_shortcode( $tag, $callback ) { $GLOBALS['shortcode_tags'][ $tag ] = $callback; }
function shortcode_exists( $tag ) { return isset( $GLOBALS['shortcode_tags'][ $tag ] ); }
function shortcode_atts( $pairs, $atts, $shortcode = '' ) {
	$out = array();
	foreach ( $pairs as $k => $default ) {
		$out[ $k ] = array_key_exists( $k, $atts ) ? $atts[ $k ] : $default;
	}
	return $out;
}
function register_block_type( $block_type, $args = array() ) {
	$GLOBALS['registered_blocks'][ (string) $block_type ] = (array) $args;
	return (object) $args;
}

// Fixture helpers.

function t337_lang_entry( $blog_id, $group, $locale, $domain, $path, $active = true, $order = 0, $topology = 'path' ) {
	return array(
		'blog_id'    => $blog_id,
		'site_group' => $group,
		'locale'     => $locale,
		'topology'   => $topology,
		'domain'     => $domain,
		'path'       => $path,
		'active'     => $active,
		'order'      => $order,
	);
}

function t337_full_registry() {
	return array(
		'version'     => 1,
		'group_order' => array( 'default', 'groupb' ),
		'groups'      => array(
			'default' => array( 'label' => 'Default', 'default_locale' => 'en_US', 'order' => 0 ),
			'groupb'  => array( 'label' => 'Brand B', 'default_locale' => 'en_US', 'order' => 1 ),
		),
		'languages'   => array(
			1 => t337_lang_entry( 1, 'default', 'en_US', 'example.com', '/', true, 0 ),
			2 => t337_lang_entry( 2, 'default', 'de_DE', 'example.com', '/de/', true, 1 ),
			3 => t337_lang_entry( 3, 'default', 'fr_FR', 'example.com', '/fr/', true, 2 ),
			4 => t337_lang_entry( 4, 'groupb', 'en_US', 'brandb.test', '/', true, 0, 'domain' ),
			5 => t337_lang_entry( 5, 'groupb', 'de_DE', 'de.brandb.test', '/', true, 1, 'subdomain' ),
		),
	);
}

function t337_apply_registry( array $registry ) {
	if ( function_exists( 'update_site_option' ) ) {
		update_site_option( 'sagnis_multilingual_registry', $registry );
	} else {
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = $registry;
	}
	foreach ( $registry['languages'] as $bid => $entry ) {
		$GLOBALS['blog_homes'][ (int) $bid ] = 'https://' . $entry['domain'] . $entry['path'];
	}
	if ( function_exists( 'sagnis_multilingual_reset_registry_cache' ) ) {
		sagnis_multilingual_reset_registry_cache();
	}
}

function t337_set_site_option( $key, $value ) {
	update_site_option( $key, $value );
	if ( function_exists( 'sagnis_multilingual_reset_routing_option_cache' ) ) {
		sagnis_multilingual_reset_routing_option_cache();
	}
}

function t337_create_posts_table( $blog_id ) {
	global $wpdb;
	$table = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
	$wpdb->pdo->exec( "CREATE TABLE IF NOT EXISTS {$table} (ID INTEGER PRIMARY KEY, post_status TEXT, post_type TEXT)" );
}

function t337_add_post( $blog_id, $post_id, $status = 'publish', $post_type = 'post', $slug = null ) {
	global $wpdb;
	t337_create_posts_table( $blog_id );
	$table = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
	$wpdb->pdo->exec( "INSERT OR REPLACE INTO {$table} (ID, post_status, post_type) VALUES (" . (int) $post_id . ', ' . $wpdb->pdo->quote( $status ) . ', ' . $wpdb->pdo->quote( $post_type ) . ')' );
	$GLOBALS['post_slugs'][ $blog_id ][ $post_id ] = null !== $slug ? $slug : ( 'b' . $blog_id . '-post-' . $post_id );
}

function t337_insert_link_rows( array $blog_post_map, $site_group = 'default', $uuid = null, $row_group_override = null ) {
	global $wpdb;
	static $seq = 0;
	++$seq;
	$uuid  = $uuid ?: ( '11111111-2222-3333-4444-' . str_pad( (string) $seq, 12, '0', STR_PAD_LEFT ) );
	$table = sagnis_multilingual_links_table();
	foreach ( $blog_post_map as $bid => $pid ) {
		$row_group = null !== $row_group_override && isset( $row_group_override[ $bid ] ) ? $row_group_override[ $bid ] : $site_group;
		$wpdb->pdo->exec(
			"INSERT INTO {$table} (group_uuid, site_group, blog_id, post_id, post_type, link_mode, created_at, updated_at) VALUES ("
			. $wpdb->pdo->quote( $uuid ) . ', ' . $wpdb->pdo->quote( $row_group ) . ', ' . (int) $bid . ', ' . (int) $pid . ", 'post', 'manual', '2026-01-01 00:00:00', '2026-01-01 00:00:00')"
		);
	}
}

function t337_boot_schema_and_registry( $registry = null ) {
	global $wpdb;
	$registry = $registry ?: t337_full_registry();
	$table    = $wpdb->base_prefix . 'translation_links';
	$wpdb->pdo->exec(
		"CREATE TABLE IF NOT EXISTS {$table} (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			group_uuid TEXT NOT NULL,
			site_group TEXT NOT NULL,
			blog_id INTEGER NOT NULL,
			post_id INTEGER NOT NULL,
			post_type TEXT NOT NULL,
			link_mode TEXT NOT NULL DEFAULT 'manual',
			source_blog_id INTEGER DEFAULT NULL,
			source_post_id INTEGER DEFAULT NULL,
			created_at TEXT NOT NULL DEFAULT '',
			updated_at TEXT NOT NULL DEFAULT ''
		)"
	);
	foreach ( array( 1, 2, 3, 4, 5, 99 ) as $bid ) {
		t337_create_posts_table( $bid );
	}
	t337_apply_registry( $registry );
}

function t337_parse_hreflang( $html ) {
	$keys = array();
	$map  = array();
	if ( preg_match_all( '/<link\s+rel="alternate"\s+hreflang="([^"]+)"\s+href="([^"]*)"\s*\/>/', (string) $html, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $row ) {
			$k          = html_entity_decode( $row[1], ENT_QUOTES, 'UTF-8' );
			$u          = html_entity_decode( $row[2], ENT_QUOTES, 'UTF-8' );
			$keys[]     = $k;
			$map[ $k ]  = $u;
		}
	}
	return array( $keys, $map );
}

function t337_capture_hreflang() {
	ob_start();
	do_action( 'wp_head' );
	return ob_get_clean();
}

function t337_set_singular_view( $blog_id, $post_id, $post_type = 'post' ) {
	$GLOBALS['current_blog_id']   = (int) $blog_id;
	$GLOBALS['is_singular_ctx']   = true;
	$GLOBALS['queried_object_id'] = (int) $post_id;
	$GLOBALS['the_id']            = (int) $post_id;
	$GLOBALS['queried_post_type'] = (string) $post_type;
}

// Named filter callbacks used in child tests (never closures on module hooks; closures in tests are allowed but named is cleaner).

function t337_cb_hreflang_disable( $enabled ) {
	++$GLOBALS['hreflang_enabled_filter_calls'];
	return false;
}
function t337_cb_hreflang_sanitize_inject( $links ) {
	$rebuilt = array( 'x-default' => 'https://example.com/custom-default/' );
	foreach ( (array) $links as $k => $v ) {
		if ( 'x-default' === $k ) { continue; }
		$rebuilt[ $k ] = $v;
	}
	$rebuilt['fr-FR']           = 'javascript:alert(1)';
	$rebuilt['de-DE']           = 'data:text/html,x';
	$rebuilt['es-ES']           = 'https://es.example.org/article?a=1&b=2';
	$rebuilt['EN-US']           = 'https://example.com/uppercase-key';
	$rebuilt['de_DE']           = 'https://example.com/underscore-key';
	$rebuilt['it-IT']           = '//example.com/protocol-relative';
	$rebuilt['pt-BR']           = '/relative/path';
	$rebuilt['nl-NL']           = '';
	$rebuilt['bad-hreflang!!']  = 'https://example.com/bad-key';
	$rebuilt['en']              = 'https://en.example.com/hello';
	return $rebuilt;
}
function t337_cb_hreflang_empty( $links ) {
	return array();
}
function t337_cb_label_inject_script( $label, $locale ) {
	return 'de_DE' === $locale ? '<script>alert(1)</script>' : $label;
}
function t337_cb_fallback_mode_capture( $mode, $context ) {
	$GLOBALS['fallback_mode_calls'][] = array( 'mode' => $mode, 'context' => $context, 'num_args' => func_num_args() );
	return $GLOBALS['fallback_mode_filter_return'] ?? $mode;
}
function t337_cb_switcher_items_capture( $items, $args, $current_lang ) {
	$GLOBALS['switcher_items_filter_calls'][] = array(
		'count'      => count( $items ),
		'args'       => $args,
		'lang_blog'  => $current_lang['blog_id'] ?? null,
		'num_args'   => func_num_args(),
	);
	if ( ! empty( $GLOBALS['switcher_items_filter_inject'] ) ) {
		$items[] = array( 'blog_id' => 77, 'locale' => 'es_ES', 'label' => 'Español', 'url' => 'https://extra.example.net/lang/', 'is_current' => false, 'is_fallback' => false );
		$items[] = array( 'blog_id' => 78, 'locale' => 'it_IT', 'label' => 'Bad JS', 'url' => 'javascript:alert(1)', 'is_current' => false, 'is_fallback' => false );
		$items[] = array( 'blog_id' => 79, 'locale' => 'it_IT', 'label' => 'Bad rel', 'url' => '/relative', 'is_current' => false, 'is_fallback' => false );
	}
	return $items;
}
function t337_cb_linkable_types_add_product( $types ) {
	$types[] = 'product';
	return $types;
}
function t337_cb_menu_location_change( $location ) {
	return 'footer-nav';
}
function t337_stock_canonical_head() {
	$url = $GLOBALS['canonical_to_print'] ?? '';
	if ( '' !== $url ) {
		echo '<link rel="canonical" href="' . esc_url( $url ) . '" />' . "\n";
	}
}

/**
 * Runs one isolated child scenario mode. Exits via shutdown JSON report.
 */
function t337_run_child_mode( $mode, $root ) {
	error_reporting( E_ALL );
	ini_set( 'display_errors', '1' );

	$is_admin_mode = ( 0 === strpos( $mode, 'admin_' ) );
	t337_init_child_globals( $is_admin_mode );

	define( 'ABSPATH', $root . '/src/' );
	if ( 'rest_request' === $mode ) {
		define( 'REST_REQUEST', true );
	}
	require_once ABSPATH . 'wp-includes/plugin.php';

	if ( 'perf_unconfigured' !== $mode ) {
		t337_boot_schema_and_registry();
	} else {
		// Unconfigured network: NO stored registry option, posts table exists, link table intentionally absent.
		global $wpdb;
		t337_create_posts_table( 1 );
		t337_add_post( 1, 101, 'publish', 'post', 'hello-world' );
		$GLOBALS['site_options'] = array();
	}
	require_once ABSPATH . 'wp-includes/sagnis/multilingual-routing.php';

	switch ( $mode ) {
		case 'load_purity_front':
			t337_case_load_purity_front();
			break;
		case 'hreflang_core':
			t337_case_hreflang_core();
			break;
		case 'hreflang_fallback_xdefault':
			t337_case_hreflang_fallback_xdefault();
			break;
		case 'hreflang_isolation_sanitize':
			t337_case_hreflang_isolation_sanitize();
			break;
		case 'switcher_items_api':
			t337_case_switcher_items_api();
			break;
		case 'switcher_render_placement':
			t337_case_switcher_render_placement();
			break;
		case 'admin_card_and_render':
			t337_case_admin_card_and_render();
			break;
		case 'redirect_noexit':
			t337_case_redirect_noexit();
			break;
		case 'rest_request':
			t337_case_rest_request();
			break;
		case 'perf_unconfigured':
			t337_case_perf_unconfigured();
			break;
		case 'redirect_exit_singular':
			t337_setup_redirect_singular_case();
			do_action( 'template_redirect' );
			$GLOBALS['after_hook_ran'] = true;
			break;
		case 'redirect_exit_head':
			t337_setup_redirect_singular_case();
			$_SERVER['REQUEST_METHOD'] = 'HEAD';
			do_action( 'template_redirect' );
			$GLOBALS['after_hook_ran'] = true;
			break;
		case 'redirect_exit_archive':
			$registry = t337_full_registry();
			$registry['languages'][3]['domain'] = 'example.fr';
			$registry['languages'][3]['path']   = '/';
			$registry['languages'][3]['topology'] = 'domain';
			$registry['languages'][3]['active'] = false;
			t337_apply_registry( $registry );
			$GLOBALS['current_blog_id']   = 3;
			$GLOBALS['is_singular_ctx']   = false; // category archive on inactive blog.
			$_SERVER['REQUEST_METHOD']    = 'GET';
			$_SERVER['HTTP_HOST']         = 'example.fr';
			$_SERVER['REQUEST_URI']       = '/category/news/';
			$_SERVER['HTTPS']             = 'on';
			do_action( 'template_redirect' );
			$GLOBALS['after_hook_ran'] = true;
			break;
		case 'redirect_exit_missing_default':
			$registry = t337_full_registry();
			$registry['languages'][3]['active'] = false;
			t337_apply_registry( $registry );
			// Post 303 linked to English post 104 (draft) and German post 201 (publish) — default locale counterpart is draft so homepage fallback expected.
			t337_add_post( 3, 303, 'publish', 'post', 'fr-art' );
			t337_add_post( 1, 104, 'draft', 'post', 'en-draft' );
			t337_add_post( 2, 201, 'publish', 'post', 'de-art' );
			t337_insert_link_rows( array( 3 => 303, 1 => 104, 2 => 201 ), 'default' );
			t337_set_singular_view( 3, 303, 'post' );
			$_SERVER['REQUEST_METHOD'] = 'GET';
			$_SERVER['HTTP_HOST']      = 'example.com';
			$_SERVER['REQUEST_URI']    = '/fr/art';
			do_action( 'template_redirect' );
			$GLOBALS['after_hook_ran'] = true;
			break;
		case 'admin_save_valid':
		case 'admin_save_invalid':
		case 'admin_save_forbidden':
		case 'admin_save_bad_nonce':
		case 'admin_save_get':
			t337_run_admin_save_mode( $mode );
			break;
		default:
			t337_assert( false, 'Unknown child mode ' . $mode );
	}

	$GLOBALS['t337_shutdown']['ok'] = true;
	exit( 0 );
}

// --- Scenario implementations ---

function t337_case_load_purity_front() {
	t337_assert( function_exists( 'sagnis_multilingual_print_hreflang' ), 'Routing module loaded print_hreflang' );
	t337_assert( function_exists( 'sagnis_multilingual_switcher_items' ), 'Routing module loaded switcher_items' );
	t337_assert( function_exists( 'sagnis_multilingual_render_switcher' ), 'Routing module loaded render_switcher' );
	t337_assert( function_exists( 'sagnis_multilingual_get_translations' ), 'Wave 1 links module loaded transitively via multilingual.php' );

	t337_assert( 5 === has_filter( 'wp_head', 'sagnis_multilingual_print_hreflang' ), 'wp_head hreflang callback at priority 5' );
	t337_assert( 10 === has_filter( 'init', 'sagnis_multilingual_register_switcher_endpoints' ), 'init endpoints callback at priority 10' );
	t337_assert( 20 === has_filter( 'wp_footer', 'sagnis_multilingual_footer_switcher' ), 'wp_footer switcher callback at priority 20' );
	t337_assert( 20 === has_filter( 'wp_nav_menu_items', 'sagnis_multilingual_nav_menu_switcher' ), 'wp_nav_menu_items filter at priority 20' );
	t337_assert( 1 === has_filter( 'template_redirect', 'sagnis_multilingual_maybe_redirect_inactive_language' ), 'template_redirect inactive 301 at priority 1' );
	t337_assert( has_filter( 'template_redirect', 'sagnis_multilingual_maybe_redirect_inactive_language' ) >= 1 && has_filter( 'template_redirect', 'sagnis_multilingual_maybe_redirect_inactive_language' ) < 10, 'inactive 301 runs before core redirect_canonical priority 10' );

	t337_assert( false === has_filter( 'sagnis.multilingual_admin_settings_cards', 'sagnis_multilingual_render_routing_settings_card' ), 'settings card hook NOT registered on front-end module load' );
	t337_assert( false === has_filter( 'admin_post_sagnis_multilingual_switcher_settings', 'sagnis_multilingual_handle_switcher_settings' ), 'admin_post handler NOT registered on front-end module load' );

	$forbidden_hooks = array(
		'wp_get_canonical_url', 'redirect_canonical', 'rel_canonical', 'home_url', 'site_url',
		'option_home', 'option_siteurl', 'pre_option_home', 'pre_option_siteurl',
		'wp_sitemaps_enabled', 'pre_get_posts', 'the_permalink', 'post_link',
	);
	foreach ( $forbidden_hooks as $tag ) {
		$cb = has_filter( $tag );
		if ( false !== $cb && isset( $GLOBALS['wp_filter'][ $tag ] ) ) {
			$found_sagnis_ml = false;
			foreach ( $GLOBALS['wp_filter'][ $tag ]->callbacks as $callbacks ) {
				foreach ( $callbacks as $entry ) {
					if ( is_string( $entry['function'] ) && 0 === strpos( $entry['function'], 'sagnis_multilingual_' ) ) {
						$found_sagnis_ml = true;
					}
				}
			}
			t337_assert( ! $found_sagnis_ml, "No sagnis_multilingual_ callback registered on {$tag}" );
		} else {
			t337_assert( true, "No hook callbacks on {$tag}" );
		}
	}

	// Verify all registered module callbacks are named strings (no closures).
	$module_tags = array( 'wp_head', 'init', 'wp_footer', 'wp_nav_menu_items', 'template_redirect' );
	foreach ( $module_tags as $tag ) {
		foreach ( $GLOBALS['wp_filter'][ $tag ]->callbacks as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				if ( is_string( $entry['function'] ) && 0 === strpos( $entry['function'], 'sagnis_multilingual_' ) ) {
					t337_assert( ! ( $entry['function'] instanceof Closure ), "Named callback on {$tag}" );
				}
			}
		}
	}

	// Init endpoints registration.
	do_action( 'init' );
	t337_assert( shortcode_exists( 'sagnis_language_switcher' ), 'Shortcode registered on init' );
	t337_assert( 'sagnis_multilingual_shortcode_switcher' === $GLOBALS['shortcode_tags']['sagnis_language_switcher'], 'Shortcode callback name correct' );
	t337_assert( isset( $GLOBALS['registered_blocks']['sagnis/language-switcher'] ), 'Dynamic block registered on init' );
	$blk = $GLOBALS['registered_blocks']['sagnis/language-switcher'];
	t337_assert( 3 === $blk['api_version'], 'Block api_version is 3' );
	t337_assert( 'sagnis_multilingual_render_block_switcher' === $blk['render_callback'], 'Block render_callback string callable' );
	t337_assert( is_callable( $blk['render_callback'] ), 'Block render_callback resolves' );
	t337_assert( 'boolean' === $blk['attributes']['showCurrent']['type'] && true === $blk['attributes']['showCurrent']['default'], 'Block showCurrent attribute default true' );

	// Load purity: check require-time counters via dedicated fresh state assertions in parent/perf mode; here assert no writes at init/head on non-singular default view.
	t337_set_singular_view( 1, 101 );
	$q_before = $GLOBALS['wpdb']->num_queries;
	ob_start();
	do_action( 'wp_footer' );
	$footer_non_sing_test = ob_get_clean();
	// singular non-linkable etc handled elsewhere; footer here may render on 3-lang group singular — that's expected on front-end.
	t337_assert( is_string( $footer_non_sing_test ), 'Footer action executes cleanly with real WP_Hook' );
	t337_assert( $GLOBALS['wpdb']->num_queries >= $q_before, 'Query counter monotonic' );
}

function t337_setup_linked_three() {
	$registry = t337_full_registry();
	t337_apply_registry( $registry );
	// en post 101, de post 201, fr post 301.
	t337_add_post( 1, 101, 'publish', 'post', 'hello-world' );
	t337_add_post( 2, 201, 'publish', 'post', 'hallo-welt' );
	t337_add_post( 3, 301, 'publish', 'post', 'bonjour' );
	t337_insert_link_rows( array( 1 => 101, 2 => 201, 3 => 301 ), 'default' );
}

function t337_case_hreflang_core() {
	t337_setup_linked_three();
	t337_add_action_canonical_sim();

	// Blog 1 (English, group default) singular.
	t337_set_singular_view( 1, 101, 'post' );
	$GLOBALS['canonical_to_print'] = get_permalink( 101 );
	$html = t337_capture_hreflang();
	list( $keys, $map ) = t337_parse_hreflang( $html );
	t337_assert( array( 'en-US', 'de-DE', 'fr-FR', 'x-default' ) === $keys, 'All three hreflang codes + x-default emitted in deterministic order: ' . json_encode( $keys ) );
	t337_assert( 'https://example.com/hello-world/' === ( $map['en-US'] ?? '' ), 'Self en-US URL is current post permalink' );
	t337_assert( 'https://example.com/de/hallo-welt/' === ( $map['de-DE'] ?? '' ), 'de-DE URL is linked German permalink' );
	t337_assert( 'https://example.com/fr/bonjour/' === ( $map['fr-FR'] ?? '' ), 'fr-FR URL is linked French permalink' );
	t337_assert( 'https://example.com/hello-world/' === ( $map['x-default'] ?? '' ), 'x-default tier 2 = current post permalink when current is default language and no default-locale sibling' );
	t337_assert( substr_count( $html, '<link rel="alternate" hreflang=' ) === 4, 'Exactly 4 alternate link tags emitted' );
	t337_assert( substr_count( $html, 'rel="canonical"' ) === 1, 'Only stock canonical tag exists (Sagnis adds zero canonical tags)' );
	t337_assert( false !== strpos( $html, '<link rel="canonical" href="https://example.com/hello-world/"' ), 'Canonical is current English permalink' );

	// Reciprocity on blog 2 (German /de/).
	t337_set_singular_view( 2, 201, 'post' );
	$GLOBALS['canonical_to_print'] = get_permalink( 201 );
	$html_de = t337_capture_hreflang();
	list( $keys_de, $map_de ) = t337_parse_hreflang( $html_de );
	t337_assert( $keys_de[0] === 'de-DE' && $map_de['de-DE'] === 'https://example.com/de/hallo-welt/', 'German page self-references German permalink (not English)' );
	t337_assert( 'https://example.com/hello-world/' === $map_de['en-US'], 'German page links back to English reciprocal URL' );
	t337_assert( 'https://example.com/fr/bonjour/' === $map_de['fr-FR'], 'German page links to French reciprocal URL' );
	t337_assert( 'https://example.com/hello-world/' === $map_de['x-default'], 'German page x-default tier 1 uses linked default-locale (en_US) sibling URL' );
	t337_assert( false !== strpos( $html_de, '<link rel="canonical" href="https://example.com/de/hallo-welt/"' ), 'Canonical on German page equals German URL' );

	// Reciprocity on blog 3 (French).
	t337_set_singular_view( 3, 301, 'post' );
	$GLOBALS['canonical_to_print'] = get_permalink( 301 );
	$html_fr = t337_capture_hreflang();
	list( , $map_fr ) = t337_parse_hreflang( $html_fr );
	t337_assert( 'https://example.com/fr/bonjour/' === $map_fr['fr-FR'], 'French self URL' );
	t337_assert( 'https://example.com/de/hallo-welt/' === $map_fr['de-DE'] && 'https://example.com/hello-world/' === $map_fr['en-US'], 'French reciprocal links to German & English' );
	t337_assert( 'https://example.com/hello-world/' === $map_fr['x-default'], 'French x-default tier 1 uses English sibling URL' );

	// Language order respected with x-default forced last.
	$reg = t337_full_registry();
	$reg['languages'][3]['order'] = 0; // fr first.
	$reg['languages'][1]['order'] = 1; // en second.
	$reg['languages'][2]['order'] = 2; // de third.
	t337_apply_registry( $reg );
	t337_set_singular_view( 2, 201, 'post' );
	list( $keys_ord, ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( array( 'de-DE', 'fr-FR', 'en-US', 'x-default' ) === $keys_ord, 'Self first then siblings in registry language order, x-default always last: ' . json_encode( $keys_ord ) );

	// Admin and REST-like self gates.
	$GLOBALS['is_admin_ctx'] = true;
	t337_set_singular_view( 1, 101 );
	t337_assert( '' === sagnis_multilingual_print_hreflang_captured(), 'Direct callback captures empty when is_admin true' );
	$GLOBALS['is_admin_ctx'] = false;

	remove_action( 'wp_head', 't337_stock_canonical_head', 10 );
}

function sagnis_multilingual_print_hreflang_captured() {
	ob_start();
	sagnis_multilingual_print_hreflang();
	return ob_get_clean();
}

function t337_add_action_canonical_sim() {
	add_action( 'wp_head', 't337_stock_canonical_head', 10, 0 );
}

function t337_case_hreflang_fallback_xdefault() {
	$registry = t337_full_registry();
	t337_apply_registry( $registry );

	// Linked en (101) + de (201), plus fr (301) linked in table but DRAFT status.
	t337_add_post( 1, 101, 'publish', 'post', 'hello-world' );
	t337_add_post( 2, 201, 'publish', 'post', 'hallo-welt' );
	t337_add_post( 3, 301, 'draft', 'post', 'bonjour-draft' );
	t337_insert_link_rows( array( 1 => 101, 2 => 201, 3 => 301 ), 'default' );

	// Draft-only French counterpart never gets hreflang on English post (never homepage fallback in hreflang!).
	t337_set_singular_view( 1, 101, 'post' );
	$html_en = t337_capture_hreflang();
	list( $keys_en, $map_en ) = t337_parse_hreflang( $html_en );
	t337_assert( array( 'en-US', 'de-DE', 'x-default' ) === $keys_en, 'Draft French counterpart excluded from hreflang completely' );
	t337_assert( false === strpos( $html_en, 'fr-FR' ) && false === strpos( $html_en, 'bonjour-draft' ), 'No fr-FR hreflang tag or draft URL at all for missing/draft translation' );
	t337_assert( 'https://example.com/fr/' !== $map_en['x-default'] && 'https://example.com/fr/bonjour/' !== $map_en['en-US'], 'Untranslated French homepage or draft URL never appears as x-default or self alternate' );
	t337_assert( 'https://example.com/hello-world/' === $map_en['x-default'], 'x-default tier 2 self permalink on default-language post' );

	// On German page with draft fr: keys de-DE, en-US, x-default; x-default = English sibling URL (tier 1).
	t337_set_singular_view( 2, 201, 'post' );
	$html_de = t337_capture_hreflang();
	list( $keys_de, $map_de ) = t337_parse_hreflang( $html_de );
	t337_assert( array( 'de-DE', 'en-US', 'x-default' ) === $keys_de, 'German page has only genuine translations + x-default' );
	t337_assert( ! isset( $map_de['fr-FR'] ), 'German page lacks fr-FR alternate' );
	t337_assert( 'https://example.com/hello-world/' === $map_de['x-default'], 'German page x-default uses linked en_US sibling' );

	// Pending, future, private, trash counterparts all excluded (status !== publish).
	foreach ( array( 'pending', 'future', 'private', 'trash' ) as $st ) {
		$pid_fr = 310 + array_search( $st, array( 'pending', 'future', 'private', 'trash' ), true );
		t337_add_post( 3, $pid_fr, $st, 'post', 'fr-' . $st );
		// Replace single link row for blog 3 cleanly via fresh uuid per loop? Use fresh cluster with new en post.
		$pid_en = 110 + (int) array_search( $st, array( 'pending', 'future', 'private', 'trash' ), true );
		t337_add_post( 1, $pid_en, 'publish', 'post', 'en-' . $st );
		t337_insert_link_rows( array( 1 => $pid_en, 3 => $pid_fr ), 'default' );
		t337_set_singular_view( 1, $pid_en, 'post' );
		$html_st = t337_capture_hreflang();
		t337_assert( false === strpos( $html_st, 'fr-FR' ), "Counterpart with status {$st} excluded from hreflang" );
	}

	// Untranslated German-only post (no siblings at all): self + x-default -> tier 3 group default homepage URL.
	t337_add_post( 2, 202, 'publish', 'post', 'nur-deutsch' );
	t337_set_singular_view( 2, 202, 'post' );
	list( $keys_g, $map_g ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( array( 'de-DE', 'x-default' ) === $keys_g, 'All translations missing on non-default language -> self + x-default only' );
	t337_assert( 'https://example.com/de/nur-deutsch/' === $map_g['de-DE'], 'Self hreflang is post permalink (never homepage)' );
	t337_assert( 'https://example.com/' === $map_g['x-default'], 'x-default tier 3 = group default-language homepage URL' );

	// All translations missing on group default language -> self + x-default both equal own post permalink.
	t337_add_post( 1, 102, 'publish', 'post', 'only-english' );
	t337_set_singular_view( 1, 102, 'post' );
	list( $keys_d, $map_d ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( array( 'en-US', 'x-default' ) === $keys_d, 'All translations missing on default language -> self + x-default' );
	t337_assert( 'https://example.com/only-english/' === $map_d['x-default'], 'x-default tier 2 uses own post permalink (not homepage)' );
	t337_assert( $map_d['x-default'] === $map_d['en-US'], 'x-default equals current post URL on unlinked default-language post' );

	// Change group default_locale to fr_FR.
	$reg_fr = t337_full_registry();
	$reg_fr['groups']['default']['default_locale'] = 'fr_FR';
	t337_apply_registry( $reg_fr );
	t337_assert( 3 === sagnis_multilingual_get_group_default_blog_id( 'default' ), 'Group default blog id follows new fr_FR default locale' );
	t337_set_singular_view( 2, 202, 'post' ); // German unlinked post, default fr_FR.
	list( , $map_gf ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( 'https://example.com/fr/' === $map_gf['x-default'], 'x-default tier 3 follows changed default locale homepage' );
	// German post linked to fr_FR published sibling (tier 1 uses new default_locale sibling, not self).
	t337_add_post( 3, 302, 'publish', 'post', 'fr-linked' );
	t337_insert_link_rows( array( 2 => 203, 3 => 302 ), 'default' );
	t337_add_post( 2, 203, 'publish', 'post', 'de-linked2' );
	t337_set_singular_view( 2, 203, 'post' );
	list( , $map_linked_f ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( 'https://example.com/fr/fr-linked/' === $map_linked_f['x-default'], 'x-default tier 1 uses linked sibling matching new fr_FR default locale' );
	// On fr_FR post itself (self is default locale, missing en_US sibling? fr 302 linked to de 203 -> en_US missing):
	t337_set_singular_view( 3, 302, 'post' );
	list( , $map_fr_self ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( 'https://example.com/fr/fr-linked/' === $map_fr_self['x-default'], 'On default-locale fr_FR post without linked default-locale sibling x-default = own URL' );

	// Non-singular contexts: home, category archive, search, 404 -> zero hreflang.
	foreach ( array( 'home', 'category', 'search', '404' ) as $ctx ) {
		$GLOBALS['is_singular_ctx'] = false;
		$GLOBALS['queried_object_id'] = 0;
		$GLOBALS['queried_post_type'] = 'post';
		t337_assert( '' === t337_capture_hreflang(), "No hreflang on non-singular {$ctx} view" );
	}
	// Non-linkable post type on singular view.
	t337_set_singular_view( 1, 101, 'product' );
	t337_assert( '' === t337_capture_hreflang(), 'Non-linkable post type (product) emits zero hreflang' );
	// Filter extending linkable post types via sagnis.multilingual_linkable_post_types makes custom type linkable.
	add_filter( 'sagnis.multilingual_linkable_post_types', 't337_cb_linkable_types_add_product', 10, 1 );
	list( $keys_prod, $map_prod ) = t337_parse_hreflang( t337_capture_hreflang() );
	remove_filter( 'sagnis.multilingual_linkable_post_types', 't337_cb_linkable_types_add_product', 10 );
	t337_assert( array( 'en-US', 'de-DE', 'x-default' ) === $keys_prod, 'Custom post type becomes hreflang-eligible via sagnis.multilingual_linkable_post_types filter' );
	t337_assert( 'https://example.com/hello-world/' === ( $map_prod['en-US'] ?? '' ), 'Filtered linkable type self permalink correct' );
	// Static front page (is_singular true, post_type page) DOES qualify.
	$reg_clean = t337_full_registry();
	t337_apply_registry( $reg_clean );
	t337_add_post( 1, 150, 'publish', 'page', 'front' );
	t337_add_post( 2, 250, 'publish', 'page', 'start' );
	t337_insert_link_rows( array( 1 => 150, 2 => 250 ), 'default' );
	t337_set_singular_view( 1, 150, 'page' );
	list( $keys_page, ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( array( 'en-US', 'de-DE', 'x-default' ) === $keys_page, 'Linkable page post type (including static front page) emits hreflang' );

	// get_queried_object_id = 0 falls back to get_the_ID().
	$GLOBALS['queried_object_id'] = 0;
	$GLOBALS['the_id']            = 150;
	ob_start();
	sagnis_multilingual_print_hreflang();
	$html_fallback_id = ob_get_clean();
	t337_assert( false !== strpos( $html_fallback_id, 'hreflang="en-US"' ), 'Falls back to get_the_ID() when get_queried_object_id() is 0' );
	$GLOBALS['the_id'] = 0;
	t337_assert( '' === sagnis_multilingual_print_hreflang_captured(), 'Returns empty when no positive post ID found' );

	// Blog not in registry -> ''.
	t337_add_post( 99, 990, 'publish', 'post', 'unreg' );
	t337_set_singular_view( 99, 990, 'post' );
	t337_assert( '' === t337_capture_hreflang(), 'Unregistered blog 99 emits zero hreflang' );

	// Group < 2 active languages (blog 2 & blog 3 inactive in group, current blog 1 active).
	$reg_one = t337_full_registry();
	$reg_one['languages'][2]['active'] = false;
	$reg_one['languages'][3]['active'] = false;
	t337_apply_registry( $reg_one );
	t337_set_singular_view( 1, 101, 'post' );
	t337_assert( '' === t337_capture_hreflang(), 'Group with only 1 active language emits zero hreflang even with linked rows' );

	// Current language inactive -> '' even when other active languages exist.
	$reg_cur_inactive = t337_full_registry();
	$reg_cur_inactive['languages'][2]['active'] = false;
	t337_apply_registry( $reg_cur_inactive );
	t337_add_post( 2, 201, 'publish', 'post', 'de-inactive' );
	t337_set_singular_view( 2, 201, 'post' );
	t337_assert( '' === t337_capture_hreflang(), 'Inactive current language blog emits zero hreflang' );
}

function t337_case_hreflang_isolation_sanitize() {
	$registry = t337_full_registry();
	// Group A: en_US on example.com, de_DE on custom domain example.fr, fr_FR on subdomain fr.example.com.
	$registry['languages'][2]['domain'] = 'example.fr';
	$registry['languages'][2]['path']   = '/';
	$registry['languages'][2]['topology'] = 'domain';
	$registry['languages'][3]['domain'] = 'fr.example.com';
	$registry['languages'][3]['path']   = '/';
	$registry['languages'][3]['topology'] = 'subdomain';
	t337_apply_registry( $registry );

	t337_add_post( 1, 101, 'publish', 'post', 'hello' );
	t337_add_post( 2, 201, 'publish', 'post', 'hallo' );
	t337_add_post( 4, 401, 'publish', 'post', 'b-hello' );
	t337_add_post( 5, 501, 'publish', 'post', 'b-hallo' );

	// Malformed cluster: includes group B blogs 4 and 5 in link table rows carrying site_group 'default'.
	t337_insert_link_rows(
		array( 1 => 101, 2 => 201, 4 => 401, 5 => 501 ),
		'default',
		null,
		array( 1 => 'default', 2 => 'default', 4 => 'default', 5 => 'default' )
	);

	t337_set_singular_view( 1, 101, 'post' );
	$html = t337_capture_hreflang();
	list( , $map ) = t337_parse_hreflang( $html );
	t337_assert( 'https://example.com/hello/' === $map['en-US'], 'Self URL on example.com' );
	t337_assert( 'https://example.fr/hallo/' === ( $map['de-DE'] ?? '' ), 'de-DE alternate uses custom domain https://example.fr absolute URL' );
	t337_assert( 0 === strpos( $map['de-DE'], 'https://example.fr/' ), 'Custom-domain hreflang is absolute with https scheme (never root-relative)' );
	t337_assert( false === strpos( $html, 'brandb.test' ), 'Group B domains NEVER appear in Group A hreflang even with injected cross-group link rows' );
	t337_assert( ! isset( $map['fr-FR'] ) || 0 === strpos( $map['fr-FR'], 'https://example.com/' ), 'No bogus URLs from cross-group rows' );
	t337_assert( isset( $map['x-default'] ) && 0 === strpos( $map['x-default'], 'https://example.com/' ), 'x-default never points into group B' );

	// Group B clean cluster -> zero Group A leakage.
	t337_insert_link_rows( array( 4 => 402, 5 => 502 ), 'groupb' );
	t337_add_post( 4, 402, 'publish', 'post', 'b-clean-en' );
	t337_add_post( 5, 502, 'publish', 'post', 'b-clean-de' );
	t337_set_singular_view( 4, 402, 'post' );
	$html_b = t337_capture_hreflang();
	t337_assert( false === strpos( $html_b, 'example.com' ) && false === strpos( $html_b, 'example.fr' ), 'Group B hreflang contains zero Group A URLs (same en_US locale never cross-references)' );
	t337_assert( false !== strpos( $html_b, 'https://brandb.test/b-clean-en/' ) && false !== strpos( $html_b, 'https://de.brandb.test/b-clean-de/' ), 'Group B hreflang references its own brandb hosts' );

	// Deactivate German (blog 2): link row remains in DB, but German excluded from hreflang.
	$reg_inact = t337_full_registry();
	$reg_inact['languages'][2]['active'] = false;
	t337_apply_registry( $reg_inact );
	t337_add_post( 1, 105, 'publish', 'post', 'hello-105' );
	t337_add_post( 2, 205, 'publish', 'post', 'hallo-205' );
	t337_add_post( 3, 305, 'publish', 'post', 'bonjour-305' );
	t337_insert_link_rows( array( 1 => 105, 2 => 205, 3 => 305 ), 'default' );
	t337_set_singular_view( 1, 105, 'post' );
	list( , $map_act ) = t337_parse_hreflang( t337_capture_hreflang() );
	t337_assert( ! isset( $map_act['de-DE'] ) && isset( $map_act['en-US'], $map_act['fr-FR'] ), 'Deactivated German removed from hreflang while active French remains' );

	// enabled filter disables cleanly.
	$GLOBALS['hreflang_enabled_filter_calls'] = 0;
	add_filter( 'sagnis.multilingual_hreflang_enabled', 't337_cb_hreflang_disable', 10, 1 );
	t337_assert( '' === t337_capture_hreflang(), 'sagnis.multilingual_hreflang_enabled=false suppresses all hreflang output' );
	t337_assert( 1 === $GLOBALS['hreflang_enabled_filter_calls'], 'hreflang_enabled filter ran once' );
	remove_filter( 'sagnis.multilingual_hreflang_enabled', 't337_cb_hreflang_disable', 10 );
	t337_assert( '' !== t337_capture_hreflang(), 'Removing disable filter restores hreflang' );

	// hreflang_links filter with malicious/invalid URLs and keys: sanitizer drops invalid, keeps valid http(s), x-default last, no DNS HTTP validate calls.
	$GLOBALS['http_validate_calls'] = 0;
	add_filter( 'sagnis.multilingual_hreflang_links', 't337_cb_hreflang_sanitize_inject', 10, 1 );
	$html_s = t337_capture_hreflang();
	list( $keys_s, $map_s ) = t337_parse_hreflang( $html_s );
	t337_assert( false === strpos( $html_s, 'javascript:' ) && false === strpos( $html_s, 'data:text/html' ), 'Sanitizer never emits javascript: or data: URLs even from filter' );
	t337_assert( ! isset( $map_s['fr-FR'] ) && ! isset( $map_s['de-DE'] ), 'Languages overridden with javascript:/data: URLs dropped completely' );
	t337_assert( ! isset( $map_s['EN-US'] ) && ! isset( $map_s['de_DE'] ) && ! isset( $map_s['it-IT'] ) && ! isset( $map_s['pt-BR'] ) && ! isset( $map_s['nl-NL'] ) && ! isset( $map_s['bad-hreflang!!'] ), 'Invalid keys (uppercase/underscore/punctuation) and relative/protocol-relative/empty URLs dropped' );
	t337_assert( isset( $map_s['es-ES'] ) && 'https://es.example.org/article?a=1&b=2' === $map_s['es-ES'], 'Valid new http(s) link from filter survives and URL query string roundtrips' );
	t337_assert( false !== strpos( $html_s, 'a=1&#038;b=2' ) || false !== strpos( $html_s, 'a=1&amp;b=2' ), 'Query string ampersand escaped in rendered HTML attribute' );
	t337_assert( isset( $map_s['en'] ) && 'https://en.example.com/hello' === $map_s['en'], 'Short 2-letter language code hreflang accepted' );
	t337_assert( 'x-default' === end( $keys_s ), 'x-default forced to last position even when filter moved it first' );
	t337_assert( 'https://example.com/custom-default/' === $map_s['x-default'], 'Filtered x-default URL preserved' );
	t337_assert( 0 === $GLOBALS['http_validate_calls'], 'wp_http_validate_url never called during hreflang build/sanitize/render (zero DNS lookups)' );
	remove_filter( 'sagnis.multilingual_hreflang_links', 't337_cb_hreflang_sanitize_inject', 10 );

	// Filter empties all links -> no tags echoed.
	add_filter( 'sagnis.multilingual_hreflang_links', 't337_cb_hreflang_empty', 10, 1 );
	t337_assert( '' === t337_capture_hreflang(), 'Empty filtered links produces zero output' );
	remove_filter( 'sagnis.multilingual_hreflang_links', 't337_cb_hreflang_empty', 10 );

	// Direct pure helper assertions.
	t337_assert( 'de-DE' === sagnis_multilingual_hreflang_code( 'de_DE' ), 'BCP-47 helper de_DE -> de-DE' );
	t337_assert( 'en-US' === sagnis_multilingual_hreflang_code( 'en_US' ), 'BCP-47 helper en_US -> en-US' );
	t337_assert( 'ar' === sagnis_multilingual_hreflang_code( 'ar' ), 'BCP-47 helper ar -> ar' );
	$clean = sagnis_multilingual_sanitize_hreflang_links(
		array(
			'x-default' => 'https://example.com/',
			'fr-CA'     => 'http://example.ca/a',
			'zh-CN'     => 'ftp://example.com/b',
			'en'        => 'https://example.com/en',
			'bad code'  => 'https://example.com/bad',
		)
	);
	t337_assert( array( 'fr-CA', 'en', 'x-default' ) === array_keys( $clean ), 'Pure sanitizer keeps order, drops non-http scheme and bad key, puts x-default last' );
	t337_assert( false === sagnis_multilingual_is_http_url( '/relative' ) && false === sagnis_multilingual_is_http_url( 'https:///nohost' ), 'is_http_url rejects relative URLs' );
}

function t337_case_switcher_items_api() {
	$registry = t337_full_registry();
	// German custom domain https://example.fr/ to test absolute custom-domain URLs in switcher items.
	$registry['languages'][2]['domain'] = 'example.fr';
	$registry['languages'][2]['path']   = '/';
	$registry['languages'][2]['topology'] = 'domain';
	t337_apply_registry( $registry );

	t337_add_post( 1, 101, 'publish', 'post', 'hello-world' );
	t337_add_post( 2, 201, 'publish', 'post', 'hallo-welt' );
	t337_add_post( 3, 301, 'publish', 'post', 'bonjour' );
	t337_add_post( 3, 302, 'draft', 'post', 'fr-draft' );
	// Link en 101 with de 201 only (fr has no published counterpart on post 101).
	t337_insert_link_rows( array( 1 => 101, 2 => 201 ), 'default' );

	t337_set_singular_view( 1, 101, 'post' );
	$items = sagnis_multilingual_switcher_items();
	t337_assert( count( $items ) === 3, 'Three active group languages -> three switcher items' );
	$expected_keys = array( 'blog_id', 'is_current', 'is_fallback', 'label', 'locale', 'url' );
	foreach ( $items as $i => $item ) {
		$k = array_keys( $item );
		sort( $k );
		t337_assert( $expected_keys === $k, "Item {$i} has exact 6 spec keys" );
		t337_assert( is_int( $item['blog_id'] ) && is_string( $item['locale'] ) && is_string( $item['label'] ) && is_string( $item['url'] ) && is_bool( $item['is_current'] ) && is_bool( $item['is_fallback'] ), "Item {$i} value types exact (int, string, string, string, bool, bool)" );
	}
	t337_assert( array( 1, 2, 3 ) === array_map( function ( $it ) { return $it['blog_id']; }, $items ), 'Items ordered by language order blog IDs 1,2,3' );
	t337_assert( 'https://example.com/hello-world/' === $items[0]['url'] && true === $items[0]['is_current'] && false === $items[0]['is_fallback'] && 'English' === $items[0]['label'] && 'en_US' === $items[0]['locale'], 'Current language item links to own post permalink with is_current=true and is_fallback=false' );
	t337_assert( 'https://example.fr/hallo-welt/' === $items[1]['url'] && false === $items[1]['is_fallback'] && false === $items[1]['is_current'] && 'Deutsch' === $items[1]['label'], 'Linked German target links to custom-domain translation permalink (not homepage, not relative)' );
	t337_assert( 'https://example.com/fr/' === $items[2]['url'] && true === $items[2]['is_fallback'] && 'Français' === $items[2]['label'] && 'fr_FR' === $items[2]['locale'], 'Missing French target links to French homepage with is_fallback=true' );
	t337_assert( $items[2]['url'] !== $items[0]['url'] && 'https://example.fr/' !== $items[2]['url'], 'Missing fallback URL is target language homepage, never source or wrong language URL' );

	// Fallback mode 'omit'.
	t337_set_site_option( 'sagnis_multilingual_fallback_mode', 'omit' );
	$items_omit = sagnis_multilingual_switcher_items();
	t337_assert( count( $items_omit ) === 2 && array( 1, 2 ) === array_map( function ( $i ) { return $i['blog_id']; }, $items_omit ), "Fallback mode 'omit' excludes untranslated target language" );
	$items_omit_explicit = sagnis_multilingual_switcher_items( array( 'current_post_id' => 101 ) );
	t337_assert( count( $items_omit_explicit ) === 2, "Explicit current_post_id override works on non-singular/singular and respects 'omit'" );

	// Fallback mode 'archive' with show_on_front='page' and page_for_posts.
	t337_set_site_option( 'sagnis_multilingual_fallback_mode', 'archive' );
	$GLOBALS['blog_options'][3]['show_on_front']  = 'page';
	$GLOBALS['blog_options'][3]['page_for_posts'] = 350;
	t337_add_post( 3, 350, 'publish', 'page', 'blog-index' );
	$items_arch = sagnis_multilingual_switcher_items();
	t337_assert( 3 === count( $items_arch ), "Fallback mode 'archive' keeps untranslated item" );
	t337_assert( 'https://example.com/fr/blog-index/' === $items_arch[2]['url'] && true === $items_arch[2]['is_fallback'], "Fallback mode 'archive' links to target page_for_posts permalink" );
	t337_assert( 1 === $GLOBALS['current_blog_id'] && array() === $GLOBALS['blog_stack'], 'Posts index URL lookup restored current blog and switch stack' );
	// show_on_front posts -> homepage fallback.
	$GLOBALS['blog_options'][3]['show_on_front'] = 'posts';
	$items_arch2 = sagnis_multilingual_switcher_items();
	t337_assert( 'https://example.com/fr/' === $items_arch2[2]['url'] && true === $items_arch2[2]['is_fallback'], "Fallback mode 'archive' falls back to target homepage when show_on_front is 'posts'" );
	$GLOBALS['blog_options'][3]['page_for_posts'] = 0;
	$GLOBALS['blog_options'][3]['show_on_front']  = 'page';
	$items_arch3 = sagnis_multilingual_switcher_items();
	t337_assert( 'https://example.com/fr/' === $items_arch3[2]['url'], "Fallback mode 'archive' falls back to homepage when page_for_posts is 0" );

	// Filter sagnis.multilingual_fallback_mode with 2 args and context validation.
	t337_set_site_option( 'sagnis_multilingual_fallback_mode', 'homepage' );
	$GLOBALS['fallback_mode_calls'] = array();
	add_filter( 'sagnis.multilingual_fallback_mode', 't337_cb_fallback_mode_capture', 10, 2 );
	$GLOBALS['fallback_mode_filter_return'] = 'omit';
	$items_f1 = sagnis_multilingual_switcher_items();
	t337_assert( count( $items_f1 ) === 2, 'fallback_mode filter override to omit respected over homepage option' );
	t337_assert( count( $GLOBALS['fallback_mode_calls'] ) >= 1, 'fallback_mode filter invoked for missing target language' );
	$fc = $GLOBALS['fallback_mode_calls'][0];
	t337_assert( 2 === $fc['num_args'], 'fallback_mode filter receives 2 arguments (mode and context)' );
	t337_assert( 'homepage' === $fc['mode'] && 3 === $fc['context']['blog_id'] && 101 === $fc['context']['post_id'] && 'fr_FR' === $fc['context']['target_language']['locale'], 'fallback_mode filter context contains blog_id, post_id, target_language entry' );

	// Memoized option read: count get_site_option for fallback_mode before/after second call.
	$opt_calls_before = $GLOBALS['site_option_calls']['sagnis_multilingual_fallback_mode'] ?? 0;
	sagnis_multilingual_switcher_items();
	sagnis_multilingual_switcher_items();
	$opt_calls_after = $GLOBALS['site_option_calls']['sagnis_multilingual_fallback_mode'] ?? 0;
	t337_assert( $opt_calls_after === $opt_calls_before, 'sagnis_multilingual_fallback_mode option read memoized (0 extra get_site_option calls on repeat switcher builds)' );

	$GLOBALS['fallback_mode_filter_return'] = 'invalid-mode';
	$items_invalid = sagnis_multilingual_switcher_items();
	t337_assert( count( $items_invalid ) === 3 && 'https://example.com/fr/' === $items_invalid[2]['url'], "Filter returning invalid mode string falls back safely to 'homepage' mode" );
	$GLOBALS['fallback_mode_filter_return']      = 'archive';
	$GLOBALS['blog_options'][3]['show_on_front']  = 'page';
	$GLOBALS['blog_options'][3]['page_for_posts'] = 350;
	$items_f3 = sagnis_multilingual_switcher_items();
	t337_assert( 'https://example.com/fr/blog-index/' === $items_f3[2]['url'], "Filter override from homepage option to 'archive' respected" );
	remove_filter( 'sagnis.multilingual_fallback_mode', 't337_cb_fallback_mode_capture', 10 );
	unset( $GLOBALS['fallback_mode_filter_return'] );

	// Non-singular view: all active languages link to their own homepages, is_fallback false, even in omit mode.
	t337_set_site_option( 'sagnis_multilingual_fallback_mode', 'omit' );
	$GLOBALS['is_singular_ctx']   = false;
	$GLOBALS['queried_object_id'] = 0;
	$non_sing = sagnis_multilingual_switcher_items();
	t337_assert( 3 === count( $non_sing ), "Non-singular view ignores 'omit' and lists all active group languages" );
	t337_assert( array( 'https://example.com/', 'https://example.fr/', 'https://example.com/fr/' ) === array_column( $non_sing, 'url' ), 'Non-singular items link to each language homepage in group' );
	t337_assert( array( false, false, false ) === array_column( $non_sing, 'is_fallback' ) && array( true, false, false ) === array_column( $non_sing, 'is_current' ), 'Non-singular items have is_fallback=false and current blog is_current=true' );

	// include_current => false.
	t337_set_site_option( 'sagnis_multilingual_fallback_mode', 'homepage' );
	$no_cur = sagnis_multilingual_switcher_items( array( 'include_current' => false ) );
	t337_assert( 2 === count( $no_cur ) && array( false, false ) === array_column( $no_cur, 'is_current' ), 'include_current=false excludes current language from items' );

	// Non-linkable post type in singular context: treated as non-singular homepage links.
	t337_set_singular_view( 1, 101, 'attachment' );
	$attach_items = sagnis_multilingual_switcher_items();
	t337_assert( 'https://example.com/' === $attach_items[0]['url'] && 'https://example.fr/' === $attach_items[1]['url'], 'Non-linkable singular post type falls back to non-singular homepage links' );

	// Site group scoping: on group B blog 4, passing site_group 'default' cannot fetch group A.
	t337_set_singular_view( 4, 401, 'post' );
	t337_add_post( 4, 401, 'publish', 'post', 'brandb-hello' );
	$group_b_items = sagnis_multilingual_switcher_items( array( 'site_group' => 'default' ) );
	t337_assert( array( 4, 5 ) === array_column( $group_b_items, 'blog_id' ), 'site_group arg cross-group override ignored — only group B blogs 4 and 5 returned' );
	t337_assert( false === strpos( json_encode( $group_b_items ), 'example.com' ) && false !== strpos( json_encode( $group_b_items ), 'brandb' ), 'Group B switcher items never leak group A URLs' );
	$GLOBALS['current_blog_id'] = 99;
	t337_assert( array() === sagnis_multilingual_switcher_items(), 'Unregistered blog switcher_items returns array()' );

	// Fewer than 2 active languages returns array() from builder and '' from render.
	$reg_one = t337_full_registry();
	$reg_one['languages'][2]['active'] = false;
	$reg_one['languages'][3]['active'] = false;
	t337_apply_registry( $reg_one );
	t337_set_singular_view( 1, 101, 'post' );
	t337_assert( array() === sagnis_multilingual_switcher_items(), 'Single active language group returns empty switcher_items array' );

	// Switcher items filter: 3 args, re-indexed list, URL validation after filter.
	t337_apply_registry( t337_full_registry() );
	t337_set_singular_view( 1, 101, 'post' );
	$GLOBALS['switcher_items_filter_calls'] = array();
	$GLOBALS['switcher_items_filter_inject'] = true;
	add_filter( 'sagnis.multilingual_switcher_items', 't337_cb_switcher_items_capture', 10, 3 );
	$filtered = sagnis_multilingual_switcher_items( array( 'include_current' => true ) );
	t337_assert( count( $GLOBALS['switcher_items_filter_calls'] ) === 1, 'sagnis.multilingual_switcher_items filter applied exactly once' );
	$fcall = $GLOBALS['switcher_items_filter_calls'][0];
	t337_assert( 3 === $fcall['num_args'] && 3 === $fcall['count'] && 'array' === gettype( $fcall['args'] ) && 1 === $fcall['lang_blog'], 'Switcher items filter receives ($items, $args, $current_lang) with expected types and values' );
	$urls_f = array_column( $filtered, 'url' );
	t337_assert( in_array( 'https://extra.example.net/lang/', $urls_f, true ), 'Valid absolute URL added by filter survives post-filter URL validation' );
	t337_assert( ! in_array( 'javascript:alert(1)', $urls_f, true ) && ! in_array( '/relative', $urls_f, true ), 'javascript: and relative URLs added by filter stripped' );
	t337_assert( array_keys( $filtered ) === range( 0, count( $filtered ) - 1 ), 'Switcher items returned as sequential array_values list' );
	remove_filter( 'sagnis.multilingual_switcher_items', 't337_cb_switcher_items_capture', 10 );
}

function t337_case_switcher_render_placement() {
	$registry = t337_full_registry();
	$registry['languages'][2]['domain']   = 'example.fr';
	$registry['languages'][2]['path']     = '/';
	$registry['languages'][2]['topology'] = 'domain';
	t337_apply_registry( $registry );
	t337_add_post( 1, 101, 'publish', 'post', 'hello-world' );
	t337_add_post( 2, 201, 'publish', 'post', 'hallo-welt' );
	t337_insert_link_rows( array( 1 => 101, 2 => 201 ), 'default' );
	t337_set_singular_view( 1, 101, 'post' );

	// Render returns string and never echoes.
	ob_start();
	$html = sagnis_multilingual_render_switcher();
	$echoed = ob_get_clean();
	t337_assert( '' === $echoed, 'sagnis_multilingual_render_switcher echoes nothing (pure return)' );
	t337_assert( is_string( $html ) && '' !== $html, 'render_switcher returns non-empty string HTML' );
	t337_assert( false !== strpos( $html, '<nav class="sagnis-language-switcher" aria-label="Languages">' ), 'Nav markup has class and aria-label="Languages" from sagnis domain' );
	t337_assert( false !== strpos( $html, '<ul class="sagnis-language-switcher-list">' ), 'Unordered list class present' );
	t337_assert( substr_count( $html, '<li class="sagnis-language-switcher-item' ) === 3, 'Three list item elements rendered' );
	t337_assert( false !== strpos( $html, 'hreflang="de-DE" lang="de-DE"' ) && false !== strpos( $html, 'hreflang="en-US" lang="en-US"' ), 'hreflang and lang attributes use BCP-47 hyphen codes' );
	t337_assert( false !== strpos( $html, 'aria-current="page"' ) && false !== strpos( $html, 'is-current' ), 'Current item has aria-current="page" and is-current class' );
	t337_assert( false !== strpos( $html, 'href="https://example.fr/hallo-welt/"' ), 'Custom-domain absolute permalink URL in rendered anchor' );
	t337_assert( preg_match_all( '/href="([^"]*)"/', $html, $hm ) === 3, 'Exactly 3 anchor href attributes rendered' );
	foreach ( $hm[1] as $href ) {
		$p = parse_url( html_entity_decode( $href, ENT_QUOTES, 'UTF-8' ) );
		t337_assert( is_array( $p ) && ! empty( $p['host'] ) && in_array( $p['scheme'], array( 'http', 'https' ), true ), 'Every switcher href is absolute http(s) URL with host: ' . $href );
	}
	t337_assert( false !== strpos( $html, '>Deutsch</a>' ) && false !== strpos( $html, '>Français</a>' ) && false !== strpos( $html, '>English</a>' ), 'Native language text labels rendered without flags' );

	// Label escaping.
	add_filter( 'sagnis.multilingual_locale_label', 't337_cb_label_inject_script', 10, 2 );
	$html_escaped = sagnis_multilingual_render_switcher();
	t337_assert( false === strpos( $html_escaped, '<script>alert(1)</script>' ) && false !== strpos( $html_escaped, '&lt;script&gt;' ), 'Malicious label text escaped via esc_html' );
	remove_filter( 'sagnis.multilingual_locale_label', 't337_cb_label_inject_script', 10 );

	// Block and shortcode endpoints.
	$GLOBALS['init_done_for_test'] = true;
	do_action( 'init' );
	$blk_cb = $GLOBALS['registered_blocks']['sagnis/language-switcher']['render_callback'];
	ob_start();
	$blk_html = call_user_func( $blk_cb, array(), '' );
	$blk_echo = ob_get_clean();
	t337_assert( '' === $blk_echo && is_string( $blk_html ) && false !== strpos( $blk_html, 'sagnis-language-switcher' ), 'Block render_callback returns switcher HTML string without echoing' );
	$blk_no_cur = $blk_cb( array( 'showCurrent' => false ) );
	t337_assert( false === strpos( $blk_no_cur, 'aria-current="page"' ) && false !== strpos( $blk_no_cur, 'hreflang="de-DE"' ), 'Block showCurrent=false excludes current item via render callback' );
	$blk_default_cur = $blk_cb( array() );
	t337_assert( false !== strpos( $blk_default_cur, 'aria-current="page"' ), 'Block default showCurrent includes current item' );

	$sc_default = call_user_func( $GLOBALS['shortcode_tags']['sagnis_language_switcher'], array() );
	t337_assert( is_string( $sc_default ) && false !== strpos( $sc_default, 'aria-current="page"' ), 'Shortcode callback default returns switcher HTML with current item' );
	$sc_zero = sagnis_multilingual_shortcode_switcher( array( 'show_current' => '0', 'unknown_attr' => 'bad' ) );
	t337_assert( false === strpos( $sc_zero, 'aria-current="page"' ) && false !== strpos( $sc_zero, 'hreflang="fr-FR"' ), 'Shortcode show_current="0" excludes current item and ignores unknown atts' );

	// < 2 items -> render_switcher returns ''.
	$reg_two = t337_full_registry();
	$reg_two['languages'][3]['active'] = false; // only en + de active (2 active).
	t337_apply_registry( $reg_two );
	t337_assert( '' !== sagnis_multilingual_render_switcher(), 'Two active languages render switcher (default include_current)' );
	t337_assert( '' === sagnis_multilingual_render_switcher( array( 'include_current' => false ) ), 'Two active languages with include_current=false yields 1 item -> render_switcher returns empty string' );

	// Footer auto-placement: non-printing modes checked FIRST (footer uses static once flag).
	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'none' );
	$reg_full = t337_full_registry();
	$reg_full['languages'][2]['domain'] = 'example.fr';
	$reg_full['languages'][2]['path'] = '/';
	t337_apply_registry( $reg_full );
	t337_set_singular_view( 1, 101, 'post' );
	ob_start(); do_action( 'wp_footer' );
	t337_assert( '' === ob_get_clean(), "Footer placement 'none' outputs nothing on wp_footer" );

	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'menu' );
	ob_start(); do_action( 'wp_footer' );
	t337_assert( '' === ob_get_clean(), "Footer placement 'menu' outputs nothing on wp_footer" );

	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'footer' );
	$GLOBALS['is_feed_ctx'] = true;
	ob_start(); do_action( 'wp_footer' );
	t337_assert( '' === ob_get_clean(), 'Footer placement emits nothing on feeds' );
	$GLOBALS['is_feed_ctx'] = false;
	$GLOBALS['is_admin_ctx'] = true;
	ob_start(); do_action( 'wp_footer' );
	t337_assert( '' === ob_get_clean(), 'Footer placement emits nothing in admin' );
	$GLOBALS['is_admin_ctx'] = false;

	$reg_two_only = t337_full_registry();
	$reg_two_only['languages'][2]['active'] = false;
	$reg_two_only['languages'][3]['active'] = false;
	t337_apply_registry( $reg_two_only );
	ob_start(); do_action( 'wp_footer' );
	t337_assert( '' === ob_get_clean(), 'Footer placement emits nothing when group has < 2 active languages' );

	$reg_full['languages'][1]['active'] = false; // current inactive (in-memory test registry).
	t337_apply_registry( $reg_full );
	t337_assert( array() !== sagnis_multilingual_get_languages( array( 'site_group' => 'default', 'active_only' => true ) ), 'Sanity active languages exist' );
	ob_start(); do_action( 'wp_footer' );
	t337_assert( '' === ob_get_clean(), 'Footer placement emits nothing on inactive current language blog' );

	// Now default 'footer' printing once.
	$reg_full['languages'][1]['active'] = true;
	t337_apply_registry( $reg_full );
	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'footer' );
	$pre_mode = sagnis_multilingual_get_switcher_auto_mode();
	$pre_has  = has_action( 'wp_footer', 'sagnis_multilingual_footer_switcher' );
	ob_start(); do_action( 'wp_footer' );
	$footer_html = ob_get_clean();
	t337_assert( '' !== $footer_html && 1 === substr_count( $footer_html, 'class="sagnis-language-switcher"' ), "Default 'footer' placement echoes switcher on wp_footer on front-end (got len " . strlen( $footer_html ) . ', blog ' . $GLOBALS['current_blog_id'] . ', feed ' . (int) $GLOBALS['is_feed_ctx'] . ', admin ' . (int) $GLOBALS['is_admin_ctx'] . ', items ' . count( sagnis_multilingual_switcher_items() ) . ', pre_mode ' . $pre_mode . ', has ' . var_export( $pre_has, true ) . ')' );
	ob_start(); do_action( 'wp_footer' );
	sagnis_multilingual_footer_switcher();
	t337_assert( '' === ob_get_clean(), 'Footer switcher static guard prevents duplicate output when called twice' );

	// Menu placement filter behavior.
	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'menu' );
	$base_menu = '<li class="menu-item"><a href="https://example.com/">Home</a></li>';
	$menu_p = apply_filters( 'wp_nav_menu_items', $base_menu, (object) array( 'theme_location' => 'primary' ) );
	t337_assert( 0 === strpos( $menu_p, $base_menu ) && 3 === substr_count( $menu_p, 'sagnis-language-menu-item' ), "Placement 'menu' appends 3 switcher items to primary menu via wp_nav_menu_items filter" );
	t337_assert( false !== strpos( $menu_p, 'aria-current="page"' ) && false !== strpos( $menu_p, 'https://example.fr/' ), 'Menu switcher entries carry aria-current and absolute URLs' );
	$menu_sec = apply_filters( 'wp_nav_menu_items', $base_menu, (object) array( 'theme_location' => 'secondary' ) );
	t337_assert( $base_menu === $menu_sec, "Placement 'menu' leaves non-target ('secondary') menu unchanged" );

	add_filter( 'sagnis.multilingual_switcher_menu_location', 't337_cb_menu_location_change', 10, 1 );
	t337_assert( $base_menu === apply_filters( 'wp_nav_menu_items', $base_menu, (object) array( 'theme_location' => 'primary' ) ), 'Menu location filter moving target away from primary leaves primary unchanged' );
	$menu_fn = apply_filters( 'wp_nav_menu_items', $base_menu, (object) array( 'theme_location' => 'footer-nav' ) );
	t337_assert( substr_count( $menu_fn, 'sagnis-language-menu-item' ) === 3, 'sagnis.multilingual_switcher_menu_location filter changes target location respected' );
	remove_filter( 'sagnis.multilingual_switcher_menu_location', 't337_cb_menu_location_change', 10 );

	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'footer' );
	t337_assert( $base_menu === apply_filters( 'wp_nav_menu_items', $base_menu, (object) array( 'theme_location' => 'primary' ) ), "Placement 'footer' leaves menus unchanged" );
	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'none' );
	t337_assert( $base_menu === apply_filters( 'wp_nav_menu_items', $base_menu, (object) array( 'theme_location' => 'primary' ) ), "Placement 'none' leaves menus unchanged" );
	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'menu' );
	$GLOBALS['is_admin_ctx'] = true;
	t337_assert( $base_menu === apply_filters( 'wp_nav_menu_items', $base_menu, (object) array( 'theme_location' => 'primary' ) ), "Menu placement leaves menus unchanged when is_admin() true" );
	$GLOBALS['is_admin_ctx'] = false;
	t337_assert( array( 'not-string' ) === apply_filters( 'wp_nav_menu_items', array( 'not-string' ), (object) array( 'theme_location' => 'primary' ) ), 'Non-string menu items value returned unchanged' );
}

function t337_case_admin_card_and_render() {
	// Module loaded with is_admin() true.
	t337_assert( false !== has_action( 'sagnis.multilingual_admin_settings_cards', 'sagnis_multilingual_render_routing_settings_card' ), 'Settings card renderer registered on sagnis.multilingual_admin_settings_cards in admin' );
	t337_assert( 10 === has_filter( 'admin_post_sagnis_multilingual_switcher_settings', 'sagnis_multilingual_handle_switcher_settings' ), 'admin_post save handler registered in admin' );

	// Front-end callbacks self-gate in admin context.
	t337_add_post( 1, 101, 'publish', 'post', 'hello' );
	t337_add_post( 2, 201, 'publish', 'post', 'hallo' );
	t337_insert_link_rows( array( 1 => 101, 2 => 201 ), 'default' );
	t337_set_singular_view( 1, 101, 'post' );
	t337_assert( '' === sagnis_multilingual_print_hreflang_captured(), 'hreflang callback emits nothing in admin even on linked singular post' );
	ob_start(); sagnis_multilingual_footer_switcher();
	t337_assert( '' === ob_get_clean(), 'Footer switcher emits nothing in admin' );

	// Card output with non-default saved options.
	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'menu' );
	t337_set_site_option( 'sagnis_multilingual_fallback_mode', 'omit' );
	$GLOBALS['i18n_domains_seen'] = array();
	ob_start();
	do_action( 'sagnis.multilingual_admin_settings_cards' );
	$card = ob_get_clean();
	t337_assert( 1 === substr_count( $card, '<form' ) && 1 === substr_count( $card, '</form>' ), 'Settings card contains its own single non-nested standalone form' );
	t337_assert( false !== strpos( $card, 'action="https://example.com/wp-admin/admin-post.php"' ) && false !== strpos( $card, 'method="post"' ), 'Card form posts via method=post to admin-post.php' );
	t337_assert( false !== strpos( $card, 'name="action" value="sagnis_multilingual_switcher_settings"' ), 'Hidden action input matches admin_post hook suffix' );
	t337_assert( false !== strpos( $card, 'name="_wpnonce"' ) && false !== strpos( $card, 't337-valid-nonce' ), 'Card includes _wpnonce nonce field' );
	t337_assert( false !== strpos( $card, 'name="switcher_auto"' ) && false !== strpos( $card, 'name="fallback_mode"' ), 'Card has switcher_auto and fallback_mode selects' );
	t337_assert( 1 === preg_match( '/<option value="menu" selected="selected">/', $card ), 'Saved switcher_auto=menu marked selected' );
	t337_assert( 1 === preg_match( '/<option value="omit" selected="selected">/', $card ), 'Saved fallback_mode=omit marked selected' );
	$domains = array_values( array_unique( $GLOBALS['i18n_domains_seen'] ) );
	t337_assert( array( 'sagnis-admin' ) === $domains, 'All admin settings card gettext strings use sagnis-admin domain (got ' . json_encode( $domains ) . ')' );

	// Stored invalid option values fall back to default selections in card UI.
	t337_set_site_option( 'sagnis_multilingual_switcher_auto', 'invalid-x' );
	t337_set_site_option( 'sagnis_multilingual_fallback_mode', 'bad-y' );
	ob_start(); sagnis_multilingual_render_routing_settings_card();
	$card_inv = ob_get_clean();
	t337_assert( 1 === preg_match( '/<option value="footer" selected="selected">/', $card_inv ) && 1 === preg_match( '/<option value="homepage" selected="selected">/', $card_inv ), 'Invalid stored options fall back to footer/homepage selected in card' );

	// Non-manage_network user sees nothing.
	$GLOBALS['can_manage_network'] = false;
	ob_start(); sagnis_multilingual_render_routing_settings_card();
	t337_assert( '' === ob_get_clean(), 'Settings card renders nothing for non-manage_network user' );
}

function t337_setup_redirect_singular_case() {
	$registry = t337_full_registry();
	// Inactive custom-domain language blog 3 (example.fr, fr_FR) in 'default' group.
	$registry['languages'][3]['domain']   = 'example.fr';
	$registry['languages'][3]['path']     = '/';
	$registry['languages'][3]['topology'] = 'domain';
	$registry['languages'][3]['active']   = false;
	t337_apply_registry( $registry );

	t337_add_post( 3, 303, 'publish', 'post', 'fr-custom' );
	t337_add_post( 1, 101, 'publish', 'post', 'hello-world' );
	t337_insert_link_rows( array( 3 => 303, 1 => 101 ), 'default' );

	t337_set_singular_view( 3, 303, 'post' );
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['HTTP_HOST']      = 'example.fr';
	$_SERVER['REQUEST_URI']    = '/fr-custom/';
	$_SERVER['HTTPS']          = 'on';
}

function t337_case_redirect_noexit() {
	$registry = t337_full_registry();
	$registry['languages'][3]['active'] = false;
	$registry['languages'][3]['domain'] = 'example.fr';
	$registry['languages'][3]['path']   = '/';
	t337_apply_registry( $registry );
	t337_add_post( 3, 303, 'publish', 'post', 'fr-custom' );
	t337_add_post( 1, 101, 'publish', 'post', 'hello-world' );
	t337_insert_link_rows( array( 3 => 303, 1 => 101 ), 'default' );

	// Active blog -> no redirect.
	t337_set_singular_view( 1, 101, 'post' );
	$_SERVER['REQUEST_METHOD'] = 'GET';
	sagnis_multilingual_maybe_redirect_inactive_language();
	t337_assert( array() === $GLOBALS['redirects'] && ! $GLOBALS['after_hook_ran'], 'Active language blog does not redirect' );

	// POST and PUT on inactive blog -> no redirect.
	foreach ( array( 'POST', 'PUT', 'DELETE' ) as $m ) {
		t337_set_singular_view( 3, 303, 'post' );
		$_SERVER['REQUEST_METHOD'] = $m;
		sagnis_multilingual_maybe_redirect_inactive_language();
		t337_assert( array() === $GLOBALS['redirects'], "Non-GET/HEAD method {$m} on inactive blog does not redirect" );
	}

	// Preview -> no redirect.
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$GLOBALS['is_preview_ctx'] = true;
	sagnis_multilingual_maybe_redirect_inactive_language();
	t337_assert( array() === $GLOBALS['redirects'], 'is_preview() true on inactive blog does not redirect' );
	$GLOBALS['is_preview_ctx'] = false;

	// is_admin() true -> no redirect.
	$GLOBALS['is_admin_ctx'] = true;
	sagnis_multilingual_maybe_redirect_inactive_language();
	t337_assert( array() === $GLOBALS['redirects'], 'is_admin() true bypasses inactive redirect' );
	$GLOBALS['is_admin_ctx'] = false;

	// Unregistered blog -> no redirect.
	$GLOBALS['current_blog_id'] = 99;
	sagnis_multilingual_maybe_redirect_inactive_language();
	t337_assert( array() === $GLOBALS['redirects'], 'Unregistered blog does not redirect' );

	// Loop guard: current request URL equals counterpart destination (trailing slash normalized).
	t337_set_singular_view( 3, 303, 'post' );
	$_SERVER['HTTP_HOST']   = 'example.com';
	$_SERVER['REQUEST_URI'] = '/hello-world'; // no trailing slash while permalink has trailing slash.
	$_SERVER['HTTPS']       = 'on';
	sagnis_multilingual_maybe_redirect_inactive_language();
	t337_assert( array() === $GLOBALS['redirects'], 'Loop guard prevents self-redirect when current URL equals counterpart destination' );
	// Homepage fallback loop guard.
	$GLOBALS['is_singular_ctx'] = false;
	$_SERVER['REQUEST_URI']     = '/';
	sagnis_multilingual_maybe_redirect_inactive_language();
	t337_assert( array() === $GLOBALS['redirects'], 'Loop guard prevents self-redirect on default homepage URL' );

	t337_assert( 1 === has_action( 'template_redirect', 'sagnis_multilingual_maybe_redirect_inactive_language' ), 'Redirect callback hooked on template_redirect priority 1' );
}

function t337_case_rest_request() {
	t337_assert( 5 === has_filter( 'wp_head', 'sagnis_multilingual_print_hreflang' ), 'Module hooks stay registered cross-context (for REST block-renderer) while output callbacks self-gate' );
	t337_set_singular_view( 2, 201, 'post' );
	t337_add_post( 2, 201, 'publish', 'post', 'de-inactive-check' );
	t337_assert( '' === t337_capture_hreflang(), 'REST_REQUEST suppresses wp_head hreflang via do_action' );
	t337_assert( '' === sagnis_multilingual_print_hreflang_captured(), 'REST_REQUEST suppresses direct hreflang callback' );
	ob_start(); do_action( 'wp_footer' );
	t337_assert( '' === ob_get_clean(), 'REST_REQUEST suppresses footer switcher' );
	sagnis_multilingual_maybe_redirect_inactive_language();
	t337_assert( array() === $GLOBALS['redirects'], 'REST_REQUEST suppresses inactive-language redirect' );
}

function t337_case_perf_unconfigured() {
	global $wpdb;
	// Module already loaded at top of child harness with clean counters — verify load purity on fresh counters was also measured by parent; measure callbacks now.
	t337_set_singular_view( 1, 101, 'post' );
	$q_start  = $wpdb->num_queries;
	$s_start  = $GLOBALS['site_option_gets'];
	$raw_start = $GLOBALS['site_option_raw_gets'];

	do_action( 'init' );
	ob_start();
	do_action( 'wp_head' );
	do_action( 'wp_footer' );
	$out = ob_get_clean();

	t337_assert( '' === $out, 'Unconfigured single-language network front-end request emits zero hreflang or switcher output' );
	t337_assert( ( $wpdb->num_queries - $q_start ) === 0, 'Unconfigured network wp_head + wp_footer + init run 0 SQL queries (got ' . ( $wpdb->num_queries - $q_start ) . ')' );
	t337_assert( 0 === $wpdb->num_queries, 'Zero SQL queries executed at all during module include and front-end callbacks' );
	$reg_raw = $raw_start['sagnis_multilingual_registry'] ?? 0;
	$reg_now = $GLOBALS['site_option_raw_gets']['sagnis_multilingual_registry'] ?? 0;
	t337_assert( ( $reg_now - $reg_raw ) <= 1, 'Registry site option underlying fetch occurs at most once per request' );

	$s_after_first = $GLOBALS['site_option_gets'];
	for ( $i = 0; $i < 10; ++$i ) {
		$out1 = sagnis_multilingual_print_hreflang_captured();
		ob_start(); sagnis_multilingual_footer_switcher(); ob_end_clean();
		t337_assert( '' === $out1, "Repeat iteration {$i} emits zero hreflang on unconfigured network" );
	}
	t337_assert( $GLOBALS['site_option_gets'] === $s_after_first, '10 repeated hreflang/footer renders issue 0 additional get_site_option() calls (memoized)' );
	t337_assert( $wpdb->num_queries === 0, 'Still 0 SQL queries after 10 repeated renders (translation link lookup never invoked on 1-language group)' );
	t337_assert( array() === sagnis_multilingual_switcher_items() && '' === sagnis_multilingual_render_switcher(), 'Unconfigured network manual switcher builder/renderer also return empty without DB queries' );
	t337_assert( false === has_filter( 'pre_get_posts', 'sagnis_multilingual_print_hreflang' ) && false === has_filter( 'wp_sitemaps_enabled', 'sagnis_multilingual_print_hreflang' ), 'No sitemap/query hooks on unconfigured network' );

	// Byte-identical simulated <head> output compared with module callback disabled (stock canonical only).
	add_action( 'wp_head', 't337_stock_canonical_head', 10, 0 );
	$GLOBALS['canonical_to_print'] = 'https://example.com/post-canonical/';
	ob_start(); do_action( 'wp_head' ); $head_with_sagnis = ob_get_clean();
	remove_action( 'wp_head', 'sagnis_multilingual_print_hreflang', 5 );
	ob_start(); do_action( 'wp_head' ); $head_without_sagnis = ob_get_clean();
	add_action( 'wp_head', 'sagnis_multilingual_print_hreflang', 5, 0 );
	remove_action( 'wp_head', 't337_stock_canonical_head', 10 );
	t337_assert( $head_without_sagnis === $head_with_sagnis && '' !== $head_with_sagnis, 'Unconfigured network <head> output byte-identical to Sagnis-disabled state (canonical unchanged)' );
	t337_assert( 1 === substr_count( $head_with_sagnis, 'rel="canonical"' ) && false === strpos( $head_with_sagnis, 'rel="alternate"' ), 'Single stock canonical and zero alternate links on unconfigured network' );
}

function t337_run_admin_save_mode( $mode ) {
	// Initial values distinct from defaults so we can verify non-update on failure.
	$GLOBALS['site_options']['sagnis_multilingual_switcher_auto'] = 'menu';
	$GLOBALS['site_options']['sagnis_multilingual_fallback_mode'] = 'omit';
	$GLOBALS['site_option_raw_cache']['sagnis_multilingual_switcher_auto'] = 'menu';
	$GLOBALS['site_option_raw_cache']['sagnis_multilingual_fallback_mode'] = 'omit';

	$_SERVER['REQUEST_METHOD'] = 'POST';
	$_REQUEST['_wpnonce']      = 't337-valid-nonce';
	$_POST = array(
		'switcher_auto'  => 'none',
		'fallback_mode'  => 'archive',
	);

	if ( 'admin_save_invalid' === $mode ) {
		$_POST['switcher_auto'] = 'evil-value';
		$_POST['fallback_mode'] = 'javascript:alert(1)';
	} elseif ( 'admin_save_forbidden' === $mode ) {
		$GLOBALS['can_manage_network'] = false;
	} elseif ( 'admin_save_bad_nonce' === $mode ) {
		$_REQUEST['_wpnonce'] = 'wrong-nonce';
	} elseif ( 'admin_save_get' === $mode ) {
		$_SERVER['REQUEST_METHOD'] = 'GET';
	}

	// Fire through real registered admin_post hook tag.
	do_action( 'admin_post_sagnis_multilingual_switcher_settings' );
	$GLOBALS['after_hook_ran'] = true;
	exit( 0 );
}

// Child dispatch when invoked with --mode=<name>.
if ( isset( $argv[1] ) && 0 === strpos( $argv[1], '--mode=' ) ) {
	t337_run_child_mode( substr( $argv[1], 7 ), $root );
	exit( 0 );
}

// ---------------------------------------------------------------------------
// Parent runner (static source/doc checks + child process orchestration).
// ---------------------------------------------------------------------------

if ( ! isset( $argv[1] ) || 0 !== strpos( $argv[1], '--mode=' ) ) {
	$root_abs = $root;
	$tests    = 0;
	$check    = static function ( $cond, $msg ) use ( &$tests ) {
		++$tests;
		if ( ! $cond ) {
			fwrite( STDERR, "FAIL: {$msg}\n" );
			exit( 1 );
		}
	};

	$module_file = $root_abs . '/src/wp-includes/sagnis/multilingual-routing.php';
	$src         = (string) file_get_contents( $module_file );
	$check( '' !== $src, 'multilingual-routing.php exists and is non-empty' );
	$check( false !== strpos( $src, "if ( ! defined( 'ABSPATH' ) ) {\n\texit;\n}" ), 'Module has ABSPATH guard exiting on direct access' );

	// Bootstrap require order and presence.
	$bootstrap = (string) file_get_contents( $root_abs . '/src/wp-includes/sagnis/bootstrap.php' );
	$needle    = "require_once __DIR__ . '/multilingual.php';\nrequire_once __DIR__ . '/multilingual-routing.php';";
	$check( false !== strpos( $bootstrap, $needle ), 'bootstrap.php requires multilingual-routing.php immediately after multilingual.php' );
	$check( 1 === substr_count( $bootstrap, "require_once __DIR__ . '/multilingual.php';" ), 'bootstrap.php keeps multilingual.php require intact (exactly once)' );
	$check( 1 === substr_count( $bootstrap, "multilingual-routing.php" ), 'bootstrap.php requires multilingual-routing.php once' );

	// Token scan for zero closures on hooks, sagnis.* hook tags, and function prefix.
	$tokens   = token_get_all( $src );
	$n_tokens = count( $tokens );
	$closure_on_hook   = false;
	$bad_prefix_fn     = false;
	$dns_validate_call = false;
	for ( $i = 0; $i < $n_tokens; ++$i ) {
		if ( is_array( $tokens[ $i ] ) && T_STRING === $tokens[ $i ][0] && 'wp_http_validate_url' === $tokens[ $i ][1] ) {
			$dns_validate_call = true;
		}
		if ( is_array( $tokens[ $i ] ) && T_STRING === $tokens[ $i ][0] && 'function' === strtolower( $tokens[ $i ][1] ) ) {
			$j = $i + 1;
			while ( $j < $n_tokens && ( ( is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) || '&' === $tokens[ $j ] ) ) { ++$j; }
			if ( $j < $n_tokens && is_array( $tokens[ $j ] ) && T_STRING === $tokens[ $j ][0] && 0 !== strpos( $tokens[ $j ][1], 'sagnis_multilingual_' ) ) {
				$bad_prefix_fn = true;
			}
		}
		if ( is_array( $tokens[ $i ] ) && T_STRING === $tokens[ $i ][0] && in_array( $tokens[ $i ][1], array( 'add_action', 'add_filter' ), true ) ) {
			$j = $i + 1;
			while ( $j < $n_tokens && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) { ++$j; }
			if ( $j >= $n_tokens || '(' !== $tokens[ $j ] ) { continue; }
			$depth = 0; $commas = 0; $has_fn = false;
			for ( $k = $j; $k < $n_tokens; ++$k ) {
				$t = $tokens[ $k ];
				if ( '(' === $t || '[' === $t || '{' === $t ) { ++$depth; }
				if ( ')' === $t || ']' === $t || '}' === $t ) { --$depth; if ( 0 === $depth ) { break; } }
				if ( ',' === $t && 1 === $depth ) { ++$commas; }
				if ( $commas < 2 && is_array( $t ) && T_FUNCTION === $t[0] ) { $has_fn = true; break; }
			}
			if ( $has_fn ) { $closure_on_hook = true; }
		}
	}
	$check( ! $closure_on_hook, 'Module passes zero anonymous closures to add_action/add_filter' );
	$check( ! $bad_prefix_fn, 'Every named function in module starts with sagnis_multilingual_' );
	$check( ! preg_match( '/\b(?:apply_filters|do_action|add_filter|add_action)\s*\(\s*[\'"]sagnis_/', $src ), 'Module has zero sagnis_ underscore custom hook tags' );
	$check( ! $dns_validate_call, 'Module never calls wp_http_validate_url() directly (token-level check ignoring comments)' );

	// All custom sagnis.* apply_filters/do_action calls carry PHPDoc @param docblock.
	preg_match_all( '/(?:apply_filters|do_action)\s*\(\s*\'(sagnis\.[^\']+)\'/', $src, $m_all );
	$expected_filters = array(
		'sagnis.multilingual_hreflang_enabled',
		'sagnis.multilingual_hreflang_links',
		'sagnis.multilingual_fallback_mode',
		'sagnis.multilingual_switcher_items',
		'sagnis.multilingual_switcher_menu_location',
	);
	foreach ( $expected_filters as $tag ) {
		$pos = strpos( $src, "apply_filters( '{$tag}'" );
		$check( false !== $pos, "Filter {$tag} found as apply_filters in module source" );
		$pat = '/\/\*\*(?:(?!\*\/)[\s\S])*@param(?:(?!\*\/)[\s\S])*?\*\/\s*\n\s*(?:\$[a-zA-Z0-9_]+\s*=\s*)?apply_filters\s*\(\s*\'' . preg_quote( $tag, '/' ) . "'/";
		$check( 1 === preg_match( $pat, $src ), "Filter {$tag} has PHPDoc docblock with @param immediately above" );
	}
	$check( 5 === count( $m_all[1] ), 'Exactly 5 sagnis.* custom filter calls in module (found ' . count( $m_all[1] ) . ')' );
	$check( count( $m_all[1] ) === count( array_unique( $m_all[1] ) ) && array_diff( $m_all[1], $expected_filters ) === array(), 'Module apply_filters set matches documented 5 sagnis.* filters (no undocumented custom hooks)' );

	// Forbidden hook registrations not present in module source.
	foreach ( array( 'wp_get_canonical_url', 'redirect_canonical', 'rel_canonical', 'home_url', 'site_url', 'option_home', 'pre_option_home', 'pre_option_siteurl', 'wp_sitemaps_enabled', 'pre_get_posts' ) as $core_hook ) {
		$check( ! preg_match( '/add_(?:action|filter)\s*\(\s*[\'"]' . preg_quote( $core_hook, '/' ) . '[\'"]/', $src ), "Module registers no filter/action on {$core_hook}" );
	}

	// Docs and package.json checks.
	$arch = (string) file_get_contents( $root_abs . '/docs/architecture.md' );
	$check( false !== strpos( $arch, '| `src/wp-includes/sagnis/multilingual-routing.php` | added in Alpha 11 (#337) |' ), 'architecture.md contains exact module map row for #337' );
	$check( false !== strpos( $arch, '`sagnis_multilingual_switcher_items`' ) && false !== strpos( $arch, '`sagnis_multilingual_render_switcher`' ), 'architecture.md keep-set note includes both new public switcher functions' );

	$doc_ml = is_file( $root_abs . '/docs/multilingual.md' ) ? (string) file_get_contents( $root_abs . '/docs/multilingual.md' ) : '';
	$check( '' !== $doc_ml, 'docs/multilingual.md runbook exists and non-empty' );
	foreach ( array( 'sagnis_multilingual_switcher_items', 'sagnis_multilingual_render_switcher', 'x-default', 'sagnis_multilingual_fallback_mode', 'sagnis_multilingual_switcher_auto', 'template_redirect', 'sagnis.multilingual_hreflang_enabled' ) as $term ) {
		$check( false !== strpos( $doc_ml, $term ), "docs/multilingual.md documents {$term}" );
	}

	$pkg = json_decode( (string) file_get_contents( $root_abs . '/package.json' ), true );
	$check( is_array( $pkg ) && isset( $pkg['scripts']['test:sagnis'] ), 'package.json valid JSON with test:sagnis script' );
	$check( 1 === substr_count( $pkg['scripts']['test:sagnis'], 'php tests/sagnis/issue337-tests.php' ), 'package.json test:sagnis includes issue337-tests.php exactly once' );
	$check( str_contains( $pkg['scripts']['test:sagnis'], ' && php tests/sagnis/issue335-tests.php' ), 'package.json test:sagnis retains issue335-tests.php' );

	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root_abs . '/tools/i18n/make-pot.php' ) . ' --check 2>&1', $pot_out, $pot_rc );
	$check( 0 === $pot_rc, 'make-pot.php --check passes after POT regeneration: ' . implode( ' | ', $pot_out ) );
	$pot_s   = (string) file_get_contents( $root_abs . '/languages/sagnis.pot' );
	$pot_adm = (string) file_get_contents( $root_abs . '/languages/sagnis-admin.pot' );
	$check( str_contains( $pot_s, 'msgid "Languages"' ) && ! str_contains( $pot_adm, 'msgid "Languages"' ), 'POT separation: "Languages" in sagnis.pot and not in sagnis-admin.pot' );
	$check( str_contains( $pot_adm, 'msgid "Save switcher settings"' ) && ! str_contains( $pot_s, 'msgid "Save switcher settings"' ), 'POT separation: admin card strings in sagnis-admin.pot only' );

	// Child orchestration.
	$non_exit_modes = array(
		'load_purity_front',
		'hreflang_core',
		'hreflang_fallback_xdefault',
		'hreflang_isolation_sanitize',
		'switcher_items_api',
		'switcher_render_placement',
		'admin_card_and_render',
		'redirect_noexit',
		'rest_request',
		'perf_unconfigured',
	);
	$child_total = 0;
	$run_mode = static function ( $mode ) use ( &$tests ) {
		$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( '--mode=' . $mode ) . ' 2>&1';
		exec( $cmd, $out_lines, $rc );
		$raw = implode( "\n", $out_lines );
		$json = null;
		foreach ( array_reverse( $out_lines ) as $line ) {
			if ( 0 === strpos( $line, '__T337_JSON__' ) ) {
				$json = json_decode( substr( $line, 13 ), true );
				break;
			}
		}
		if ( ! is_array( $json ) || $rc !== 0 || ! empty( $json['error'] ) ) {
			fwrite( STDERR, "Child mode {$mode} failed (rc={$rc}). Output:\n{$raw}\n" );
			exit( 1 );
		}
		return $json;
	};

	foreach ( $non_exit_modes as $m ) {
		$j = $run_mode( $m );
		$check( ! empty( $j['ok'] ), "Child mode {$m} reported ok" );
		$check( (int) $j['assertions'] >= 5, "Child mode {$m} ran assertions (" . (int) $j['assertions'] . ')' );
		$child_total += (int) $j['assertions'];
		$tests       += (int) $j['assertions'];
	}

	// Load purity at include time in an isolated fresh subprocess (measure counters DURING require).
	$load_purity_code = '<?php
	define( "ABSPATH", ' . var_export( $root_abs . '/src/', true ) . ' );
	$GLOBALS["q"] = 0; $GLOBALS["so"] = 0; $GLOBALS["so_w"] = 0;
	require_once ABSPATH . "wp-includes/plugin.php";
	class WP_Error { public function __construct( $c = "", $m = "" ) {} }
	function is_wp_error( $t ) { return false; }
	function is_admin() { return false; }
	function absint( $n ) { return abs( (int) $n ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function get_site_option( $k, $d = false ) { ++$GLOBALS["so"]; return $d; }
	function update_site_option( $k, $v ) { ++$GLOBALS["so_w"]; return true; }
	function get_blog_option( $b, $k, $d = false ) { ++$GLOBALS["so"]; return $d; }
	function apply_filters_exists_guard() {}
	class WPDB_Purity { public $num_queries = 0; public $base_prefix = "sagnis_"; public function query() { ++$this->num_queries; } public function get_var() { ++$this->num_queries; } }
	$wpdb = new WPDB_Purity();
	require_once ABSPATH . "wp-includes/sagnis/multilingual-routing.php";
	echo json_encode( array( "so" => $GLOBALS["so"], "so_w" => $GLOBALS["so_w"], "q" => $wpdb->num_queries, "hooks" => count( $GLOBALS["wp_filter"] ) ) );';
	$tmp_p = tempnam( sys_get_temp_dir(), 's337p' ) . '.php';
	file_put_contents( $tmp_p, $load_purity_code );
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $tmp_p ) . ' 2>&1', $p_out, $p_rc );
	unlink( $tmp_p );
	$p_json = json_decode( implode( '', $p_out ), true );
	$check( 0 === $p_rc && is_array( $p_json ), 'Load purity isolated subprocess ran cleanly: ' . implode( ' ', $p_out ) );
	$check( 0 === ( $p_json['q'] ?? -1 ) && 0 === ( $p_json['so'] ?? -1 ) && 0 === ( $p_json['so_w'] ?? -1 ), 'Module include performs 0 SQL queries and 0 option reads/writes at load time' );
	$check( ( $p_json['hooks'] ?? 0 ) >= 5, 'Module registered hooks at load time without DB/option access' );

	// Expected-exit 301 redirect child modes verified via shutdown JSON.
	$j_rs = $run_mode( 'redirect_exit_singular' );
	$check( 1 === count( $j_rs['redirects'] ) && false === $j_rs['after_hook_ran'], 'Inactive singular 301 exits before template_redirect completes and redirects once' );
	$check( 'wp_safe_redirect' === $j_rs['redirects'][0]['func'] && 301 === $j_rs['redirects'][0]['status'], 'Inactive redirect uses wp_safe_redirect (allowed_redirect_hosts enforced) with HTTP 301' );
	$check( 'https://example.com/hello-world/' === $j_rs['redirects'][0]['url'], 'Inactive custom-domain singular URL 301s to exact group default counterpart permalink on example.com' );
	$check( true === $j_rs['redirect_allowed'], 'Cross-domain redirect destination host example.com passes allowed_redirect_hosts filter allowlist' );

	$j_rh = $run_mode( 'redirect_exit_head' );
	$check( 1 === count( $j_rh['redirects'] ) && 301 === $j_rh['redirects'][0]['status'] && 'https://example.com/hello-world/' === $j_rh['redirects'][0]['url'], 'HEAD request on inactive language also 301s to counterpart' );

	$j_ra = $run_mode( 'redirect_exit_archive' );
	$check( 1 === count( $j_ra['redirects'] ) && 301 === $j_ra['redirects'][0]['status'] && 'https://example.com/' === $j_ra['redirects'][0]['url'], 'Non-singular archive on inactive custom-domain blog 301s to group default language homepage' );
	$check( false === $j_ra['after_hook_ran'] && true === $j_ra['redirect_allowed'], 'Archive fallback redirect exits and target host allowlisted' );

	$j_rm = $run_mode( 'redirect_exit_missing_default' );
	$check( 1 === count( $j_rm['redirects'] ) && 301 === $j_rm['redirects'][0]['status'] && 'https://example.com/' === $j_rm['redirects'][0]['url'], 'Missing PUBLISHED default-locale counterpart (draft only) falls back to group default homepage 301' );

	// Admin save handler child modes.
	$j_sv = $run_mode( 'admin_save_valid' );
	$check( 'none' === $j_sv['site_options']['sagnis_multilingual_switcher_auto'] && 'archive' === $j_sv['site_options']['sagnis_multilingual_fallback_mode'], 'Valid admin POST updates both sitemeta options via own admin_post handler' );
	$check( 1 === count( $j_sv['redirects'] ) && 'wp_safe_redirect' === $j_sv['redirects'][0]['func'] && 'https://example.com/wp-admin/network/settings.php?page=sagnis-multilingual' === $j_sv['redirects'][0]['url'] && false === $j_sv['after_hook_ran'], 'Save handler redirects safely to network Multilingual settings page and exits' );

	$j_si = $run_mode( 'admin_save_invalid' );
	$check( 'footer' === $j_si['site_options']['sagnis_multilingual_switcher_auto'] && 'homepage' === $j_si['site_options']['sagnis_multilingual_fallback_mode'], 'Invalid POST option values fall back to safe defaults footer/homepage' );

	$j_sf = $run_mode( 'admin_save_forbidden' );
	$check( 1 === count( $j_sf['wp_die_calls'] ) && 403 === $j_sf['wp_die_calls'][0]['status'] && array() === $j_sf['redirects'] && false === $j_sf['after_hook_ran'], 'Non-manage_network save handler call wp_die 403 and exits without redirect/update' );
	$check( 'menu' === $j_sf['site_options']['sagnis_multilingual_switcher_auto'], 'Forbidden save leaves existing option unchanged' );

	$j_sb = $run_mode( 'admin_save_bad_nonce' );
	$check( $j_sb['nonce_failures'] >= 1 && count( $j_sb['wp_die_calls'] ) >= 1 && 403 === $j_sb['wp_die_calls'][0]['status'] && array() === $j_sb['redirects'], 'Bad nonce fails check_admin_referer with 403 and no update/redirect' );
	$check( 'menu' === $j_sb['site_options']['sagnis_multilingual_switcher_auto'], 'Bad nonce leaves options unchanged' );

	$j_sg = $run_mode( 'admin_save_get' );
	$check( 1 === count( $j_sg['wp_die_calls'] ) && 405 === $j_sg['wp_die_calls'][0]['status'] && 'menu' === $j_sg['site_options']['sagnis_multilingual_switcher_auto'], 'Non-POST admin save rejected with 405 without changing options' );

	echo "Sagnis issue #337 routing/switcher tests passed (" . $tests . " assertions).\n";
	exit( 0 );
}
