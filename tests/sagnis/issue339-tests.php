<?php
/**
 * Standalone cross-ticket integration tests for #339 (Alpha 11 native multilingual).
 *
 * Runs isolated child PHP processes (`--mode=<name>`) against a PDO SQLite `$wpdb` double
 * loading the REAL modules together with WordPress hooks (`plugin.php` style):
 *   - src/wp-includes/sagnis/multilingual.php              (#335)
 *   - src/wp-includes/sagnis/multilingual-links.php        (#335-B, also required by multilingual.php)
 *   - src/wp-includes/sagnis/multilingual-routing.php      (#337)
 *   - src/wp-includes/sagnis/multilingual-integrations.php (#338)
 *   - src/wp-admin/sagnis/multilingual-admin.php           (#336, in admin child contexts)
 *
 * All child runs are fully offline (stubbed `wp_safe_remote_get` / pack downloads and DNS
 * filter overrides for reachability tests — zero external network calls, zero Docker).
 */

$root = dirname( __DIR__, 2 );

if ( isset( $argv[1] ) && 0 === strpos( $argv[1], '--mode=' ) ) {
	$mode = substr( $argv[1], 7 );

	define( 'ABSPATH', $root . '/src/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );
	define( 'OBJECT', 'OBJECT' );

	error_reporting( E_ALL );

	$admin_modes = array(
		'admin_cards_together',
		'handler_create_bad_nonce',
		'handler_create_bad_cap',
		'handler_create_mode_create_ok',
		'handler_create_mode_duplicate_ok',
		'handler_link_existing_bad_nonce',
		'handler_link_existing_bad_cap',
		'handler_link_existing_ok',
		'handler_unlink_bad_nonce',
		'handler_unlink_bad_cap',
		'handler_unlink_ok',
		'handler_unlink_2member_singleton',
		'handler_switcher_bad_nonce',
		'handler_switcher_bad_cap',
		'handler_switcher_good',
	);

	$GLOBALS['t339_assertions']        = 0;
	$GLOBALS['t339_failures']          = array();
	$GLOBALS['t339_mode']              = $mode;
	$GLOBALS['php_warnings']           = array();
	$GLOBALS['doing_it_wrong']         = array();
	$GLOBALS['hooks']                  = array();
	$GLOBALS['filter_stack']           = array();
	$GLOBALS['site_options']           = array();
	$GLOBALS['network_options']        = array();
	$GLOBALS['option_write_log']       = array();
	$GLOBALS['site_option_writes']     = array();
	$GLOBALS['blog_options']           = array();
	$GLOBALS['transients']             = array();
	$GLOBALS['current_blog_id']        = 1;
	$GLOBALS['blog_stack']             = array();
	$GLOBALS['switch_calls']           = 0;
	$GLOBALS['restore_calls']          = 0;
	$GLOBALS['network_id']             = 1;
	$GLOBALS['network_domain']         = 'example.test';
	$GLOBALS['network_path']           = '/';
	$GLOBALS['wp_blogs']               = array();
	$GLOBALS['next_blog_id']           = 1;
	$GLOBALS['wpmu_create_blog_calls'] = 0;
	$GLOBALS['wpmu_delete_blog_calls'] = 0;
	$GLOBALS['users']                  = array( 1 => 'admin', 2 => 'editor1', 3 => 'contributor1' );
	$GLOBALS['user_id']                = 1;
	$GLOBALS['super_admin_ids']        = array( 1 );
	$GLOBALS['user_roles']             = array( 1 => array( 1 => 'administrator' ) );
	$GLOBALS['is_admin_ctx']           = in_array( $mode, $admin_modes, true );
	$GLOBALS['is_network_admin_ctx']   = $GLOBALS['is_admin_ctx'];
	$GLOBALS['available_languages']    = array( 'de_DE', 'fr_FR', 'lt_LT' );
	$GLOBALS['pack_download_calls']    = array();
	$GLOBALS['http_get_calls']         = array();
	$GLOBALS['http_get_response']      = array( 'response' => array( 'code' => 200 ) );
	$GLOBALS['routing_flags']          = array( 'is_singular' => false, 'is_feed' => false, 'is_preview' => false, 'post_type' => 'post' );
	$GLOBALS['queried_object_id']      = 0;
	$GLOBALS['throw_permalink_for']    = array();
	$GLOBALS['meta_boxes']             = array();
	$GLOBALS['shortcodes']             = array();
	$GLOBALS['blocks_registered']      = array();
	$GLOBALS['rest_fields']            = array();
	$GLOBALS['redirect_url']           = null;
	$GLOBALS['redirect_status']        = null;
	$GLOBALS['redirects']              = array();
	$GLOBALS['wp_die_called']          = null;
	$GLOBALS['nonce_checks']           = array();
	$GLOBALS['t339_verify_after']      = null;

	set_error_handler(
		static function ( $severity, $message, $file = '', $line = 0 ) {
			if ( ! ( error_reporting() & $severity ) ) {
				return true;
			}
			$GLOBALS['php_warnings'][] = $message . ' (' . $file . ':' . $line . ')';
			return true;
		},
		E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE | E_DEPRECATED
	);

	require_once ABSPATH . 'wp-includes/class-wp-error.php';

	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
	function __( $text, $domain = 'default' ) { unset( $domain ); return $text; }
	function _e( $text, $domain = 'default' ) { echo __( $text, $domain ); }
	function _x( $text, $context, $domain = 'default' ) { unset( $context, $domain ); return $text; }
	function _n( $single, $plural, $number, $domain = 'default' ) { unset( $domain ); return 1 === (int) $number ? $single : $plural; }
	function esc_html__( $text, $domain = 'default' ) { return htmlspecialchars( __( $text, $domain ), ENT_QUOTES, 'UTF-8' ); }
	function esc_attr__( $text, $domain = 'default' ) { return htmlspecialchars( __( $text, $domain ), ENT_QUOTES, 'UTF-8' ); }
	function esc_html_e( $text, $domain = 'default' ) { echo esc_html__( $text, $domain ); }
	function esc_attr_e( $text, $domain = 'default' ) { echo esc_attr__( $text, $domain ); }
	function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
	function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
	function esc_url_raw( $url ) { return (string) $url; }
	function wp_kses_post( $text ) { return (string) $text; }
	function _doing_it_wrong( $fn, $message, $version ) { $GLOBALS['doing_it_wrong'][] = $fn . ': ' . $message . ' (' . $version . ')'; }
	function absint( $n ) { return abs( (int) $n ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
	function sanitize_user( $u, $strict = false ) { unset( $strict ); return preg_replace( '/[^a-z0-9_\-]/i', '', (string) $u ); }
	function sanitize_title( $s ) { $s = strtolower( trim( (string) $s ) ); $s = preg_replace( '/[^a-z0-9]+/', '-', $s ); return trim( $s, '-' ); }
	function wp_unslash( $value ) {
		if ( is_array( $value ) ) { return array_map( 'wp_unslash', $value ); }
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
	function wp_slash( $value ) {
		if ( is_array( $value ) ) { return array_map( 'wp_slash', $value ); }
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
	function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
	function wp_parse_args( $args, $defaults = array() ) { return array_merge( is_array( $defaults ) ? $defaults : array(), is_array( $args ) ? $args : array() ); }
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
	function number_format_i18n( $n, $decimals = 0 ) { unset( $decimals ); return (string) $n; }
	function wp_sprintf( $pattern, ...$args ) { return vsprintf( $pattern, $args ); }
	function wp_json_encode( $data, $options = 0 ) { return json_encode( $data, $options ); }
	function wp_is_uuid( $uuid, $version = null ) {
		if ( ! is_string( $uuid ) ) { return false; }
		if ( is_numeric( $version ) ) {
			if ( 4 !== (int) $version ) { return false; }
			return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid );
		}
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid );
	}
	function wp_generate_uuid4() {
		$hex = bin2hex( random_bytes( 16 ) );
		$hex[12] = '4';
		$c = hexdec( $hex[16] );
		$hex[16] = dechex( ( $c & 0x3 ) | 0x8 );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}
	function selected( $selected, $current = true, $display = true ) {
		$out = (string) $selected === (string) $current ? ' selected="selected"' : '';
		if ( $display ) { echo $out; }
		return $out;
	}
	function disabled( $disabled, $current = true, $display = true ) {
		$out = (string) $disabled === (string) $current ? ' disabled="disabled"' : '';
		if ( $display ) { echo $out; }
		return $out;
	}
	function checked( $checked, $current = true, $display = true ) {
		$out = (string) $checked === (string) $current ? ' checked="checked"' : '';
		if ( $display ) { echo $out; }
		return $out;
	}

	// Hooks (`plugin.php` equivalent).
	function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hooks'][ $tag ][ (int) $priority ][] = array( 'cb' => $cb, 'args' => (int) $accepted_args );
		return true;
	}
	function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) { return add_filter( $tag, $cb, $priority, $accepted_args ); }
	function remove_filter( $tag, $cb, $priority = 10 ) {
		if ( empty( $GLOBALS['hooks'][ $tag ][ (int) $priority ] ) ) { return false; }
		$found = false;
		foreach ( $GLOBALS['hooks'][ $tag ][ (int) $priority ] as $i => $item ) {
			if ( $item['cb'] === $cb ) { unset( $GLOBALS['hooks'][ $tag ][ (int) $priority ][ $i ] ); $found = true; }
		}
		$GLOBALS['hooks'][ $tag ][ (int) $priority ] = array_values( $GLOBALS['hooks'][ $tag ][ (int) $priority ] );
		return $found;
	}
	function remove_action( $tag, $cb, $priority = 10 ) { return remove_filter( $tag, $cb, $priority ); }
	function has_filter( $tag, $cb = false ) {
		if ( empty( $GLOBALS['hooks'][ $tag ] ) ) { return false; }
		if ( false === $cb ) { return true; }
		foreach ( $GLOBALS['hooks'][ $tag ] as $priority => $items ) {
			foreach ( $items as $item ) { if ( $item['cb'] === $cb ) { return (int) $priority; } }
		}
		return false;
	}
	function has_action( $tag, $cb = false ) { return has_filter( $tag, $cb ); }
	function apply_filters( $tag, $value, ...$extra ) {
		$GLOBALS['filter_stack'][] = $tag;
		try {
			if ( ! empty( $GLOBALS['hooks'][ $tag ] ) ) {
				$levels = $GLOBALS['hooks'][ $tag ];
				ksort( $levels );
				foreach ( $levels as $callbacks ) {
					foreach ( $callbacks as $item ) {
						$all   = array_merge( array( $value ), $extra );
						$value = call_user_func_array( $item['cb'], array_slice( $all, 0, $item['args'] ) );
					}
				}
			}
		} finally {
			array_pop( $GLOBALS['filter_stack'] );
		}
		return $value;
	}
	function do_action( $tag, ...$args ) {
		$GLOBALS['filter_stack'][] = $tag;
		try {
			if ( ! empty( $GLOBALS['hooks'][ $tag ] ) ) {
				$levels = $GLOBALS['hooks'][ $tag ];
				ksort( $levels );
				foreach ( $levels as $callbacks ) {
					foreach ( $callbacks as $item ) {
						call_user_func_array( $item['cb'], array_slice( $args, 0, $item['args'] ) );
					}
				}
			}
		} finally {
			array_pop( $GLOBALS['filter_stack'] );
		}
	}

	// Options, network, blogs.
	function get_site_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $key ] : $default; }
	function update_site_option( $key, $value ) {
		$GLOBALS['site_option_writes'][] = $key;
		$GLOBALS['site_options'][ $key ] = $value;
		return true;
	}
	function add_site_option( $key, $value ) {
		if ( array_key_exists( $key, $GLOBALS['site_options'] ) ) { return false; }
		return update_site_option( $key, $value );
	}
	function get_network_option( $network_id, $key, $default = false ) {
		$k = (int) $network_id . ':' . $key;
		return array_key_exists( $k, $GLOBALS['network_options'] ) ? $GLOBALS['network_options'][ $k ] : $default;
	}
	function add_network_option( $network_id, $key, $value ) {
		$k = (int) $network_id . ':' . $key;
		if ( array_key_exists( $k, $GLOBALS['network_options'] ) ) { return false; }
		$GLOBALS['network_options'][ $k ] = $value;
		return true;
	}
	function update_network_option( $network_id, $key, $value ) { $GLOBALS['network_options'][ (int) $network_id . ':' . $key ] = $value; return true; }
	function delete_network_option( $network_id, $key ) { unset( $GLOBALS['network_options'][ (int) $network_id . ':' . $key ] ); return true; }
	function get_current_network_id() { return (int) $GLOBALS['network_id']; }
	function get_network( $id = null ) { if ( ! empty( $GLOBALS['t339_simulate_core_get_network'] ) ) { if ( ! class_exists( 'WP_Network' ) ) { return WP_Network::get_instance( 1 ); } return (object) array( 'id' => 1, 'domain' => (string) $GLOBALS['network_domain'], 'path' => (string) $GLOBALS['network_path'] ); } unset( $id ); return (object) array( 'id' => 1, 'domain' => (string) $GLOBALS['network_domain'], 'path' => (string) $GLOBALS['network_path'] ); }
	function is_multisite() { return true; }
	function is_subdomain_install() { return false; }
	function is_ssl() { return false; }
	function get_current_blog_id() { return (int) $GLOBALS['current_blog_id']; }
	function get_blog_option( $blog_id, $name, $default = false ) {
		$bid = (int) $blog_id;
		return array_key_exists( $name, $GLOBALS['blog_options'][ $bid ] ?? array() ) ? $GLOBALS['blog_options'][ $bid ][ $name ] : $default;
	}
	function get_option( $name, $default = false ) { return get_blog_option( get_current_blog_id(), $name, $default ); }
	function get_available_languages() { return apply_filters( 'get_available_languages', $GLOBALS['available_languages'] ); }
	function update_option( $name, $value ) {
		$bid = get_current_blog_id();
		if ( 'WPLANG' === $name && '' !== $value && ! in_array( $value, get_available_languages(), true ) ) {
			$value = isset( $GLOBALS['blog_options'][ $bid ][ $name ] ) ? $GLOBALS['blog_options'][ $bid ][ $name ] : '';
		}
		$GLOBALS['option_write_log'][] = array( $bid, $name );
		$GLOBALS['blog_options'][ $bid ][ $name ] = $value;
		return true;
	}
	function get_home_url( $blog_id = null, $path = '', $scheme = null ) {
		unset( $scheme );
		$bid  = null === $blog_id ? get_current_blog_id() : (int) $blog_id;
		$home = isset( $GLOBALS['blog_options'][ $bid ]['home'] ) ? (string) $GLOBALS['blog_options'][ $bid ]['home'] : '';
		if ( '' === $path ) { return $home; }
		return untrailingslashit( $home ) . trailingslashit( $path );
	}
	function home_url( $path = '', $scheme = null ) { return get_home_url( null, $path, $scheme ); }
	function get_site_url( $blog_id = null, $path = '', $scheme = null ) {
		unset( $scheme );
		$bid  = null === $blog_id ? get_current_blog_id() : (int) $blog_id;
		$site = isset( $GLOBALS['blog_options'][ $bid ]['siteurl'] ) ? (string) $GLOBALS['blog_options'][ $bid ]['siteurl'] : '';
		if ( '' === $path ) { return $site; }
		return untrailingslashit( $site ) . '/' . ltrim( $path, '/' );
	}
	function admin_url( $path = '', $scheme = 'admin' ) { return get_site_url( get_current_blog_id(), 'wp-admin/' . ltrim( (string) $path, '/' ), $scheme ); }
	function get_admin_url( $blog_id = null, $path = '', $scheme = 'admin' ) {
		unset( $scheme );
		$bid = null === $blog_id ? get_current_blog_id() : (int) $blog_id;
		return get_site_url( $bid, 'wp-admin/' . ltrim( (string) $path, '/' ) );
	}
	function network_admin_url( $path = '' ) { return 'http://' . $GLOBALS['network_domain'] . '/wp-admin/network/' . ltrim( (string) $path, '/' ); }
	function domain_exists( $domain, $path, $network_id = 1 ) {
		unset( $network_id );
		foreach ( $GLOBALS['wp_blogs'] as $row ) {
			if ( strtolower( (string) $row->domain ) === strtolower( (string) $domain ) && $row->path === $path ) {
				return (int) $row->blog_id;
			}
		}
		return 0;
	}
	function get_site( $blog_id = null ) {
		$bid = (int) $blog_id;
		return isset( $GLOBALS['wp_blogs'][ $bid ] ) ? $GLOBALS['wp_blogs'][ $bid ] : null;
	}
	function clean_blog_cache( $blog ) { unset( $blog ); }
	function wp_update_site( $site_id, $data ) {
		$bid = (int) $site_id;
		if ( ! isset( $GLOBALS['wp_blogs'][ $bid ] ) ) { return new WP_Error( 'site_not_exist', 'Missing site' ); }
		foreach ( array( 'domain', 'path', 'public' ) as $f ) {
			if ( array_key_exists( $f, $data ) ) { $GLOBALS['wp_blogs'][ $bid ]->$f = $data[ $f ]; }
		}
		return $bid;
	}
	function wp_set_current_user( $id ) { $GLOBALS['user_id'] = (int) $id; return (object) array( 'ID' => (int) $id ); }
	function get_current_user_id() { return (int) $GLOBALS['user_id']; }
	class T339_User {
		public $ID;
		public function __construct( $id ) { $this->ID = (int) $id; }
		public function exists() { return isset( $GLOBALS['users'][ $this->ID ] ); }
	}
	function get_userdata( $id ) { return ( isset( $GLOBALS['users'][ (int) $id ] ) ) ? new T339_User( (int) $id ) : false; }
	function is_super_admin( $user_id = 0 ) {
		$uid = (int) $user_id;
		return in_array( $uid, $GLOBALS['super_admin_ids'], true ) && isset( $GLOBALS['users'][ $uid ] );
	}
	function t339_role_caps( $role ) {
		switch ( $role ) {
			case 'administrator':
				return array( 'manage_network' => true, 'manage_options' => true, 'install_languages' => true, 'edit_posts' => true, 'edit_post' => true, 'edit_others_posts' => true, 'publish_posts' => true, 'edit_published_posts' => true, 'delete_posts' => true );
			case 'editor':
				return array( 'edit_posts' => true, 'edit_post' => true, 'edit_others_posts' => true, 'publish_posts' => true, 'edit_published_posts' => true, 'delete_posts' => true );
			case 'author':
				return array( 'edit_posts' => true, 'edit_post' => true, 'publish_posts' => true, 'edit_published_posts' => true, 'delete_posts' => true );
			case 'contributor':
				return array( 'edit_posts' => true, 'edit_post' => true );
			default:
				return array();
		}
	}
	function is_user_member_of_blog( $user_id, $blog_id = null ) {
		$bid = null === $blog_id ? get_current_blog_id() : (int) $blog_id;
		return isset( $GLOBALS['user_roles'][ $bid ][ (int) $user_id ] );
	}
	function add_user_to_blog( $blog_id, $user_id, $role ) {
		$allow = array( 'administrator', 'editor', 'author', 'contributor', 'subscriber' );
		if ( ! in_array( $role, $allow, true ) || ! isset( $GLOBALS['users'][ (int) $user_id ] ) ) {
			return new WP_Error( 'invalid_role', 'Invalid role or user' );
		}
		$GLOBALS['user_roles'][ (int) $blog_id ][ (int) $user_id ] = (string) $role;
		return true;
	}
	function user_can( $user_id, $cap, ...$args ) {
		$uid = (int) $user_id;
		if ( ! isset( $GLOBALS['users'][ $uid ] ) ) { return false; }
		if ( is_super_admin( $uid ) ) { return true; }
		$bid  = get_current_blog_id();
		$role = $GLOBALS['user_roles'][ $bid ][ $uid ] ?? '';
		if ( 'edit_post' === $cap && ! empty( $args[0] ) ) {
			$post = get_post( (int) $args[0] );
			if ( ! is_object( $post ) ) { return false; }
			$cap = ( (int) $post->post_author === $uid ) ? 'edit_posts' : 'edit_others_posts';
		}
		$caps = t339_role_caps( $role );
		return ! empty( $caps[ $cap ] );
	}
	function current_user_can( $cap, ...$args ) { return user_can( get_current_user_id(), $cap, ...$args ); }

	// Blog switching with `$wpdb` prefix rebinding and `$wp_rewrite` re-init (like core).
	class T339_Rewrite {
		public $permalink_structure = '';
		public $init_count = 0;
		public $blog_marker = 1;
		public function init() { ++$this->init_count; }
	}
	$GLOBALS['wp_rewrite'] = new T339_Rewrite();

	function switch_to_blog( $blog_id ) {
		global $wpdb;
		$prev = get_current_blog_id();
		$GLOBALS['blog_stack'][] = $prev;
		$GLOBALS['current_blog_id'] = (int) $blog_id;
		++$GLOBALS['switch_calls'];
		if ( is_object( $wpdb ) ) { $wpdb->set_blog_id( (int) $blog_id ); }
		$GLOBALS['wp_rewrite']->permalink_structure = get_option( 'permalink_structure', '' );
		$GLOBALS['wp_rewrite']->blog_marker = (int) $blog_id;
		$GLOBALS['wp_rewrite']->init();
		do_action( 'switch_blog', (int) $blog_id, $prev, 'switch' );
		return true;
	}
	function restore_current_blog() {
		global $wpdb;
		if ( empty( $GLOBALS['blog_stack'] ) ) { return false; }
		$prev = get_current_blog_id();
		$cur  = (int) array_pop( $GLOBALS['blog_stack'] );
		$GLOBALS['current_blog_id'] = $cur;
		++$GLOBALS['restore_calls'];
		if ( is_object( $wpdb ) ) { $wpdb->set_blog_id( $cur ); }
		$GLOBALS['wp_rewrite']->permalink_structure = get_option( 'permalink_structure', '' );
		$GLOBALS['wp_rewrite']->blog_marker = $cur;
		$GLOBALS['wp_rewrite']->init();
		do_action( 'switch_blog', $cur, $prev, 'restore' );
		return true;
	}
	function ms_is_switched() { return ! empty( $GLOBALS['blog_stack'] ); }

	function get_locale() {
		$wplang = get_option( 'WPLANG', '' );
		$locale = is_string( $wplang ) && '' !== $wplang ? $wplang : 'en_US';
		return apply_filters( 'locale', $locale );
	}
	function language_attributes( $doctype = 'html' ) {
		unset( $doctype );
		$code = str_replace( '_', '-', get_locale() );
		echo 'dir="ltr" lang="' . esc_attr( $code ) . '"';
	}

	// Front-end conditional tags controlled by test globals.
	function is_admin() { return (bool) $GLOBALS['is_admin_ctx']; }
	function is_network_admin() { return (bool) $GLOBALS['is_network_admin_ctx']; }
	function is_singular() { return (bool) ( $GLOBALS['routing_flags']['is_singular'] ?? false ); }
	function is_feed() { return (bool) ( $GLOBALS['routing_flags']['is_feed'] ?? false ); }
	function is_preview() { return (bool) ( $GLOBALS['routing_flags']['is_preview'] ?? false ); }
	function is_home() { return empty( $GLOBALS['routing_flags']['is_singular'] ); }
	function is_archive() { return false; }
	function is_front_page() { return false; }
	function is_404() { return false; }
	function is_search() { return false; }
	function get_post_type( $post = null ) {
		if ( is_object( $post ) && isset( $post->post_type ) ) { return $post->post_type; }
		return (string) ( $GLOBALS['routing_flags']['post_type'] ?? 'post' );
	}
	function get_queried_object_id() { return (int) $GLOBALS['queried_object_id']; }
	function get_the_ID() { return (int) $GLOBALS['queried_object_id']; }
	function post_type_exists( $pt ) { return in_array( (string) $pt, array( 'post', 'page', 'book' ), true ); }

	// Transients & admin helpers.
	function set_transient( $key, $value, $expiration = 0 ) { unset( $expiration ); $GLOBALS['transients'][ $key ] = $value; return true; }
	function get_transient( $key ) { return array_key_exists( $key, $GLOBALS['transients'] ) ? $GLOBALS['transients'][ $key ] : false; }
	function delete_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); return true; }
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		$out = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( 'nonce-' . (string) $action ) . '" />';
		if ( $referer ) { $out .= '<input type="hidden" name="_wp_http_referer" value="/wp-admin/" />'; }
		if ( $display ) { echo $out; }
		return $out;
	}
	function wp_create_nonce( $action = -1 ) { return 'nonce-' . (string) $action; }
	function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
		$GLOBALS['nonce_checks'][] = (string) $action;
		$given = isset( $_POST[ $query_arg ] ) && is_string( $_POST[ $query_arg ] ) ? $_POST[ $query_arg ] : '';
		if ( '' === $given || ! hash_equals( 'nonce-' . (string) $action, $given ) ) {
			wp_die( 'The link you followed has expired (nonce check failed).', 403 );
		}
		return true;
	}
	function wp_die( $message = '', $title = '', $args = array() ) {
		unset( $args );
		$code = is_int( $title ) ? $title : 500;
		$GLOBALS['wp_die_called'] = array( 'message' => (string) $message, 'code' => $code );
		exit( 99 );
	}
	function wp_safe_redirect( $location, $status = 302 ) {
		$GLOBALS['redirect_url']    = (string) $location;
		$GLOBALS['redirect_status'] = (int) $status;
		$GLOBALS['redirects'][]     = array( 'func' => 'wp_safe_redirect', 'url' => (string) $location, 'status' => (int) $status );
		return true;
	}
	function wp_redirect( $location, $status = 302 ) {
		$GLOBALS['redirect_url']    = (string) $location;
		$GLOBALS['redirect_status'] = (int) $status;
		$GLOBALS['redirects'][]     = array( 'func' => 'wp_redirect', 'url' => (string) $location, 'status' => (int) $status );
		return true;
	}
	function add_meta_box( $id, $title, $cb, $screen = null, $context = 'advanced', $priority = 'default' ) {
		$GLOBALS['meta_boxes'][ $id ] = array( 'title' => $title, 'cb' => $cb, 'screen' => $screen, 'context' => $context, 'priority' => $priority );
	}
	function get_current_screen() {
		return (object) array( 'base' => 'post', 'post_type' => (string) ( $GLOBALS['routing_flags']['post_type'] ?? 'post' ) );
	}
	function add_submenu_page( $parent, $title, $menu_title, $cap, $slug, $cb = '' ) { unset( $parent, $title, $menu_title, $cap, $cb ); return $slug; }
	function add_shortcode( $tag, $cb ) { $GLOBALS['shortcodes'][ $tag ] = $cb; }
	function register_block_type( $name, $args = array() ) { $GLOBALS['blocks_registered'][ $name ] = $args; return (object) array( 'name' => $name ); }
	function register_rest_field( $type, $name, $args ) { $GLOBALS['rest_fields'][ (string) $type ][ (string) $name ] = $args; }

	// Network HTTP / packs — stubbed so tests NEVER touch external network.
	function wp_safe_remote_get( $url, $args = array() ) { $GLOBALS['http_get_calls'][] = array( $url, $args ); return $GLOBALS['http_get_response']; }
	function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0; }
	function wp_download_language_pack( $locale ) {
		$GLOBALS['pack_download_calls'][] = (string) $locale;
		if ( ! in_array( $locale, $GLOBALS['available_languages'], true ) ) { $GLOBALS['available_languages'][] = $locale; }
		return (string) $locale;
	}
	function wp_can_install_language_pack() { return true; }

	// SQLite wpdb double (real link table + unique indexes + per-blog posts/postmeta tables).
	class T339_SQLite_WPDB {
		public $base_prefix = 'sagnis_';
		public $prefix = 'sagnis_00001_';
		public $posts = 'sagnis_00001_posts';
		public $postmeta = 'sagnis_00001_postmeta';
		public $blogs = 'sagnis_blogs';
		public $sitemeta = 'sagnis_sitemeta';
		public $blogid = 1;
		public $last_error = '';
		public $insert_id = 0;
		public $num_queries = 0;
		public $pdo;
		public $suppress_errors_flag = false;
		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		}
		public function get_blog_prefix( $blog_id ) {
			return $this->base_prefix . str_pad( (string) (int) $blog_id, 5, '0', STR_PAD_LEFT ) . '_';
		}
		public function set_blog_id( $blog_id ) {
			$this->blogid = (int) $blog_id;
			$this->prefix = $this->get_blog_prefix( $blog_id );
			$this->posts = $this->prefix . 'posts';
			$this->postmeta = $this->prefix . 'postmeta';
		}
		public function get_charset_collate() { return ''; }
		public function suppress_errors( $suppress = true ) { $prev = $this->suppress_errors_flag; $this->suppress_errors_flag = (bool) $suppress; return $prev; }
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = array_values( $args[0] ); }
			$idx  = 0;
			$self = $this;
			return preg_replace_callback(
				'/%[dsf%]/',
				static function ( $m ) use ( &$idx, $args, $self ) {
					$tok = $m[0];
					if ( '%%' === $tok ) { return '%'; }
					$val = $args[ $idx ] ?? null;
					++$idx;
					if ( '%d' === $tok ) { return (string) (int) $val; }
					if ( '%f' === $tok ) { return sprintf( '%.6F', (float) $val ); }
					return $self->pdo->quote( (string) $val );
				},
				$query
			);
		}
		private function raw_run( $sql, $mode ) {
			$this->last_error = '';
			if ( preg_match( "/^SHOW TABLES LIKE '([^']*)'$/i", trim( (string) $sql ), $m ) ) {
				$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->pdo->quote( str_replace( '\\_', '_', $m[1] ) );
			}
			++$this->num_queries;
			$trim = trim( $sql );
			$up   = strtoupper( $trim );
			try {
				if ( 0 === strpos( $up, 'START TRANSACTION' ) ) { $this->pdo->exec( 'BEGIN' ); return true; }
				if ( 'COMMIT' === $up || 'ROLLBACK' === $up ) { $this->pdo->exec( $up ); return true; }
				if ( 'all' === $mode ) { $stmt = $this->pdo->query( $sql ); return $stmt ? $stmt->fetchAll( PDO::FETCH_OBJ ) : array(); }
				if ( 'row' === $mode ) { $stmt = $this->pdo->query( $sql ); $r = $stmt ? $stmt->fetch( PDO::FETCH_OBJ ) : false; return false !== $r ? $r : null; }
				if ( 'var' === $mode ) { $stmt = $this->pdo->query( $sql ); $v = $stmt ? $stmt->fetchColumn() : false; return false !== $v ? $v : null; }
				return $this->pdo->exec( $sql );
			} catch ( PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( 'all' === $mode ) { return array(); }
				if ( 'row' === $mode || 'var' === $mode ) { return null; }
				return false;
			}
		}
		public function query( $sql ) { return $this->raw_run( $sql, 'exec' ); }
		public function get_results( $sql, $output = OBJECT ) { unset( $output ); return $this->raw_run( $sql, 'all' ); }
		public function get_row( $sql, $output = OBJECT ) { unset( $output ); return $this->raw_run( $sql, 'row' ); }
		public function get_var( $sql ) { return $this->raw_run( $sql, 'var' ); }
		public function insert( $table, $data, $format = null ) {
			unset( $format );
			$cols = array_keys( $data );
			$vals = array();
			foreach ( $data as $v ) { $vals[] = null === $v ? 'NULL' : ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) ); }
			$res = $this->raw_run( "INSERT INTO {$table} (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', $vals ) . ')', 'exec' );
			if ( false !== $res ) { $this->insert_id = (int) $this->pdo->lastInsertId(); }
			return $res;
		}
		public function update( $table, $data, $where, $format = null, $where_format = null ) {
			unset( $format, $where_format );
			$sets = array();
			foreach ( $data as $k => $v ) { $sets[] = $k . ' = ' . ( null === $v ? 'NULL' : $this->pdo->quote( (string) $v ) ); }
			$ws = array();
			foreach ( $where as $k => $v ) { $ws[] = $k . ' = ' . $this->pdo->quote( (string) $v ); }
			return $this->raw_run( "UPDATE {$table} SET " . implode( ', ', $sets ) . ' WHERE ' . implode( ' AND ', $ws ), 'exec' );
		}
		public function delete( $table, $where, $where_format = null ) {
			unset( $where_format );
			$parts = array();
			foreach ( $where as $k => $v ) { $parts[] = $k . ' = ' . $this->pdo->quote( (string) $v ); }
			return $this->raw_run( "DELETE FROM {$table} WHERE " . implode( ' AND ', $parts ), 'exec' );
		}
	}

	function dbDelta( $queries, $execute = true ) { unset( $queries, $execute ); return array(); }

	function t339_create_blog_tables( $bid ) {
		global $wpdb;
		$p = $wpdb->get_blog_prefix( (int) $bid );
		$wpdb->pdo->exec( "CREATE TABLE {$p}posts (ID INTEGER PRIMARY KEY AUTOINCREMENT, post_author INTEGER NOT NULL DEFAULT 1, post_title TEXT NOT NULL DEFAULT '', post_content TEXT NOT NULL DEFAULT '', post_excerpt TEXT NOT NULL DEFAULT '', post_status TEXT NOT NULL DEFAULT 'draft', post_type TEXT NOT NULL DEFAULT 'post', post_name TEXT NOT NULL DEFAULT '')" );
		$wpdb->pdo->exec( "CREATE TABLE {$p}postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)" );
	}

	function wp_installing( $is_installing = null ) {
		static $installing = false;
		if ( null !== $is_installing ) {
			$old = $installing;
			$installing = (bool) $is_installing;
			return $old;
		}
		return $installing;
	}
	function wpmu_create_blog( $domain, $path, $title, $user_id, $options = array(), $network_id = 1 ) {
		unset( $network_id );
		global $wpdb;
		// Mirror core wpmu_create_blog() side effect that leaves wp_installing(true) enabled.
		if ( ! wp_installing() ) { wp_installing( true ); }
		++$GLOBALS['wpmu_create_blog_calls'];
		$pre = apply_filters( 'pre_wp_insert_site', null, array( 'domain' => $domain, 'path' => $path, 'title' => $title ) );
		if ( is_wp_error( $pre ) ) { return $pre; }
		if ( domain_exists( $domain, $path ) ) { return new WP_Error( 'blog_taken', 'Site already exists.' ); }
		$bid    = ++$GLOBALS['next_blog_id'];
		$public = isset( $options['public'] ) ? (int) $options['public'] : 1;
		$GLOBALS['wp_blogs'][ $bid ] = (object) array( 'blog_id' => $bid, 'id' => $bid, 'site_id' => 1, 'domain' => $domain, 'path' => $path, 'public' => $public, 'archived' => 0, 'deleted' => 0, 'spam' => 0 );
		t339_create_blog_tables( $bid );
		$pt = $wpdb->get_blog_prefix( $bid ) . 'posts';
		$wpdb->pdo->exec( "INSERT INTO {$pt} (ID, post_title, post_content, post_status, post_type) VALUES (1, 'Hello world!', '', 'publish', 'post')" );
		$wpdb->pdo->exec( "INSERT INTO {$pt} (ID, post_title, post_content, post_status, post_type) VALUES (2, 'Sample Page', '', 'publish', 'page')" );
		$home = untrailingslashit( 'http://' . $domain . $path );
		$GLOBALS['blog_options'][ $bid ] = array(
			'WPLANG'              => array_key_exists( 'WPLANG', $options ) ? $options['WPLANG'] : '',
			'home'                => $home,
			'siteurl'             => $home,
			'blogname'            => strip_tags( (string) $title ),
			'blog_public'         => $public,
			'permalink_structure' => '/%year%/%monthnum%/%day%/%postname%/',
			'template'            => 'twentytwentyfive',
			'stylesheet'          => 'twentytwentyfive',
			'show_on_front'       => 'posts',
			'page_for_posts'      => 0,
		);
		return $bid;
	}
	function wpmu_delete_blog( $blog_id, $drop = false ) { unset( $drop ); ++$GLOBALS['wpmu_delete_blog_calls']; unset( $GLOBALS['wp_blogs'][ (int) $blog_id ] ); return true; }

	function get_permalink( $post_id = 0 ) {
		$pid = is_object( $post_id ) ? (int) $post_id->ID : (int) $post_id;
		if ( ! empty( $GLOBALS['throw_permalink_for'][ $pid ] ) ) {
			throw new RuntimeException( 'Simulated permalink resolution exception for ' . $pid );
		}
		$bid  = get_current_blog_id();
		$home = isset( $GLOBALS['blog_options'][ $bid ]['home'] ) ? (string) $GLOBALS['blog_options'][ $bid ]['home'] : 'http://example.test';
		return untrailingslashit( $home ) . '/2026/01/post-' . $pid . '/';
	}
	function wp_insert_post( $postarr, $wp_error = false ) {
		unset( $wp_error );
		global $wpdb;
		$cur  = get_current_blog_id();
		$data = array(
			'post_author'   => isset( $postarr['post_author'] ) ? (int) $postarr['post_author'] : (int) $GLOBALS['user_id'],
			'post_title'    => isset( $postarr['post_title'] ) ? (string) wp_unslash( $postarr['post_title'] ) : '',
			'post_content'  => isset( $postarr['post_content'] ) ? (string) wp_unslash( $postarr['post_content'] ) : '',
			'post_excerpt'  => isset( $postarr['post_excerpt'] ) ? (string) wp_unslash( $postarr['post_excerpt'] ) : '',
			'post_status'   => isset( $postarr['post_status'] ) ? (string) $postarr['post_status'] : 'draft',
			'post_type'     => isset( $postarr['post_type'] ) ? (string) $postarr['post_type'] : 'post',
			'post_name'     => isset( $postarr['post_name'] ) ? (string) $postarr['post_name'] : '',
		);
		$wpdb->insert( $wpdb->get_blog_prefix( $cur ) . 'posts', $data );
		if ( ! $wpdb->insert_id ) { return new WP_Error( 'db_insert_error', (string) $wpdb->last_error ); }
		$pid = (int) $wpdb->insert_id;
		if ( '' === $data['post_name'] ) {
			$name = '' !== $data['post_title'] ? sanitize_title( $data['post_title'] ) : 'draft';
			$wpdb->pdo->exec( $wpdb->prepare( "UPDATE {$wpdb->get_blog_prefix( $cur )}posts SET post_name = %s WHERE ID = %d", $name . '-' . $pid, $pid ) );
		}
		return $pid;
	}
	function get_post( $post_id = 0 ) {
		global $wpdb;
		$pid = is_object( $post_id ) ? (int) $post_id->ID : (int) $post_id;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->get_blog_prefix( get_current_blog_id() )}posts WHERE ID = %d", $pid ) );
		return is_object( $row ) ? $row : null;
	}
	function wp_delete_post( $post_id, $force_delete = false ) {
		unset( $force_delete );
		global $wpdb;
		$bid = get_current_blog_id();
		$pid = (int) $post_id;
		if ( ! isset( $GLOBALS['wp_blogs'][ $bid ] ) ) { return false; }
		do_action( 'before_delete_post', $pid );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->get_blog_prefix( $bid )}posts WHERE ID = %d", $pid ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->get_blog_prefix( $bid )}postmeta WHERE post_id = %d", $pid ) );
		return true;
	}

	global $wpdb;
	$wpdb = new T339_SQLite_WPDB();
	$wpdb->set_blog_id( 1 );

	// Load the real four modules (+ real admin module in admin child modes).
	require_once ABSPATH . 'wp-includes/sagnis/multilingual.php';
	require_once ABSPATH . 'wp-includes/sagnis/multilingual-routing.php';
	require_once ABSPATH . 'wp-includes/sagnis/multilingual-integrations.php';
	if ( $GLOBALS['is_admin_ctx'] ) {
		require_once ABSPATH . 'wp-admin/sagnis/multilingual-admin.php';
	}

	function t339_ensure_link_table() {
		global $wpdb;
		$lt = $wpdb->base_prefix . 'translation_links';
		$wpdb->pdo->exec(
			"CREATE TABLE IF NOT EXISTS {$lt} (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				group_uuid TEXT NOT NULL,
				site_group TEXT NOT NULL,
				blog_id INTEGER NOT NULL,
				post_id INTEGER NOT NULL,
				post_type TEXT NOT NULL,
				link_mode TEXT NOT NULL DEFAULT 'manual',
				source_blog_id INTEGER DEFAULT NULL,
				source_post_id INTEGER DEFAULT NULL,
				created_at TEXT NOT NULL,
				updated_at TEXT NOT NULL
			)"
		);
		$wpdb->pdo->exec( "CREATE UNIQUE INDEX IF NOT EXISTS blog_post ON {$lt} (blog_id, post_id)" );
		$wpdb->pdo->exec( "CREATE UNIQUE INDEX IF NOT EXISTS cluster_blog ON {$lt} (group_uuid, blog_id)" );
		$wpdb->pdo->exec( "CREATE INDEX IF NOT EXISTS group_site ON {$lt} (group_uuid, site_group)" );
	}

	function t339_check( $cond, $msg ) {
		++$GLOBALS['t339_assertions'];
		if ( ! $cond ) { $GLOBALS['t339_failures'][] = (string) $msg; }
	}
	function t339_same( $expected, $actual, $msg ) {
		++$GLOBALS['t339_assertions'];
		if ( $expected !== $actual ) {
			$GLOBALS['t339_failures'][] = (string) $msg . ' — expected ' . json_encode( $expected, JSON_UNESCAPED_SLASHES ) . ' got ' . json_encode( $actual, JSON_UNESCAPED_SLASHES );
		}
	}

	function t339_boot_alpha10( $main_wplang = '' ) {
		global $wpdb;
		$wpdb = new T339_SQLite_WPDB();
		$wpdb->set_blog_id( 1 );
		$GLOBALS['site_options']           = array( 'sagnis_multisite_network' => 1, 'sagnis_site_table_width' => 5, 'sagnis_translation_schema_version' => 1 );
		$GLOBALS['network_options']        = array();
		$GLOBALS['site_option_writes']     = array();
		$GLOBALS['option_write_log']       = array();
		$GLOBALS['current_blog_id']        = 1;
		$GLOBALS['blog_stack']             = array();
		$GLOBALS['next_blog_id']           = 1;
		$GLOBALS['wpmu_create_blog_calls'] = 0;
		$GLOBALS['wpmu_delete_blog_calls'] = 0;
		$GLOBALS['network_domain']         = 'example.test';
		$GLOBALS['network_path']           = '/';
		$GLOBALS['wp_blogs'] = array(
			1 => (object) array( 'blog_id' => 1, 'id' => 1, 'site_id' => 1, 'domain' => 'example.test', 'path' => '/', 'public' => 1, 'archived' => 0, 'deleted' => 0, 'spam' => 0 ),
		);
		$GLOBALS['blog_options'] = array(
			1 => array( 'WPLANG' => $main_wplang, 'home' => 'http://example.test', 'siteurl' => 'http://example.test', 'blogname' => 'Main', 'blog_public' => 1, 'permalink_structure' => '/%year%/%monthnum%/%day%/%postname%/', 'template' => 'twentytwentyfive', 'stylesheet' => 'twentytwentyfive', 'show_on_front' => 'posts', 'page_for_posts' => 0 ),
		);
		$GLOBALS['user_roles']     = array( 1 => array( 1 => 'administrator' ) );
		$GLOBALS['user_id']        = 1;
		$GLOBALS['super_admin_ids'] = array( 1 );
		$GLOBALS['users']          = array( 1 => 'admin', 2 => 'editor1', 3 => 'contributor1' );
		t339_create_blog_tables( 1 );
		$wpdb->pdo->exec( "INSERT INTO sagnis_00001_posts (ID, post_author, post_title, post_content, post_status, post_type) VALUES (1, 1, 'Starter post', 'Starter content', 'publish', 'post')" );
		t339_ensure_link_table();
		sagnis_multilingual_reset_registry_cache();
		sagnis_multilingual_reset_rest_cache();
		sagnis_multilingual_reset_routing_option_cache();
		$uc = &sagnis_multilingual_url_cache_storage();
		$uc = array();
		$GLOBALS['routing_flags'] = array( 'is_singular' => false, 'is_feed' => false, 'is_preview' => false, 'post_type' => 'post' );
		$GLOBALS['queried_object_id'] = 0;
		return $wpdb;
	}

	function t339_provision_two_groups() {
		t339_boot_alpha10( '' );
		$de  = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'de_DE', 'topology' => 'path' ), 1 );
		$fr  = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'fr_FR', 'topology' => 'subdomain', 'custom_value' => 'fr' ), 1 );
		$gB  = sagnis_multilingual_create_group( 'Brand B', 'brand-b', 1 );
		$bEn = sagnis_multilingual_provision_language( array( 'site_group' => 'brand-b', 'locale' => 'en_US', 'topology' => 'domain', 'custom_value' => 'brandb.example.test' ), 1 );
		$bDe = sagnis_multilingual_provision_language( array( 'site_group' => 'brand-b', 'locale' => 'de_DE', 'topology' => 'domain', 'custom_value' => 'brandb-de.example.test' ), 1 );
		t339_check( ! is_wp_error( $de ) && 2 === (int) ( $de['blog_id'] ?? 0 ), 'German provisioned as blog 2 via real API: ' . ( is_wp_error( $de ) ? $de->get_error_code() . ' ' . $de->get_error_message() : json_encode( $de ) ) );
		t339_check( ! is_wp_error( $fr ) && 3 === (int) ( $fr['blog_id'] ?? 0 ), 'French provisioned as blog 3 via real API' );
		t339_check( is_array( $gB ) && 'brand-b' === ( $gB['slug'] ?? '' ), 'Brand B group created via real API' );
		t339_check( ! is_wp_error( $bEn ) && 4 === (int) ( $bEn['blog_id'] ?? 0 ), 'Brand B English provisioned as blog 4 via real API' );
		t339_check( ! is_wp_error( $bDe ) && 5 === (int) ( $bDe['blog_id'] ?? 0 ), 'Brand B German provisioned as blog 5 via real API' );
		t339_same( false, wp_installing(), 'Real provisioning restores wp_installing(false) after core wpmu_create_blog sets it true' );

		$posts = array();
		$map   = array( 1 => 'EN Alpha', 2 => 'DE Alpha', 3 => 'FR Alpha', 4 => 'BrandB EN', 5 => 'BrandB DE' );
		foreach ( $map as $bid => $title ) {
			switch_to_blog( $bid );
			$pid = wp_insert_post( array( 'post_title' => $title, 'post_content' => 'Body of ' . $title, 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1 ) );
			restore_current_blog();
			$posts[ $bid ] = (int) $pid;
		}
		t339_check( 5 === count( $posts ) && ! in_array( false, array_map( 'is_numeric', $posts ), true ), 'Five seed posts inserted across blogs 1..5' );
		return array( 'blogs' => array( 1, 2, 3, 4, 5 ), 'posts' => $posts );
	}

	function t339_link_rows() {
		global $wpdb;
		$lt = $wpdb->base_prefix . 'translation_links';
		return $wpdb->get_results( "SELECT * FROM {$lt} ORDER BY id ASC" );
	}
	function t339_link_row_for( $blog_id, $post_id ) {
		global $wpdb;
		$lt = $wpdb->base_prefix . 'translation_links';
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$lt} WHERE blog_id = %d AND post_id = %d", (int) $blog_id, (int) $post_id ) );
	}
	function t339_mirror_values( $blog_id, $post_id ) {
		global $wpdb;
		$pm = $wpdb->get_blog_prefix( $blog_id ) . 'postmeta';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$pm} WHERE post_id = %d AND meta_key = %s", (int) $post_id, '_sagnis_translation_group' ) );
		return array_map( static function ( $r ) { return (string) $r->meta_value; }, is_array( $rows ) ? $rows : array() );
	}
	function t339_assert_global_mirror_invariant( $label ) {
		global $wpdb;
		$errors = array();
		$rows   = t339_link_rows();
		foreach ( $rows as $r ) {
			$mv = t339_mirror_values( $r->blog_id, $r->post_id );
			if ( 1 !== count( $mv ) || $mv[0] !== (string) $r->group_uuid ) { $errors[] = 'mirror mismatch for ' . $r->blog_id . ':' . $r->post_id; }
		}
		foreach ( array_keys( $GLOBALS['wp_blogs'] ) as $bid ) {
			$bid = (int) $bid;
			$pm  = $wpdb->get_blog_prefix( $bid ) . 'postmeta';
			$meta_rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$pm} WHERE meta_key = %s", '_sagnis_translation_group' ) );
			foreach ( is_array( $meta_rows ) ? $meta_rows : array() as $mr ) {
				$found = 0;
				foreach ( $rows as $lr ) { if ( (int) $lr->blog_id === $bid && (int) $lr->post_id === (int) $mr->post_id && (string) $lr->group_uuid === (string) $mr->meta_value ) { ++$found; } }
				if ( 1 !== $found ) { $errors[] = 'orphan mirror meta on blog ' . $bid . ' post ' . $mr->post_id; }
			}
		}
		t339_same( array(), $errors, $label . ': exact 1:1 link row <-> mirror postmeta invariant holds' );
	}
	function t339_posts_count() {
		global $wpdb;
		$sum = 0;
		foreach ( array_keys( $GLOBALS['wp_blogs'] ) as $bid ) {
			$sum += (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->get_blog_prefix( (int) $bid ) . 'posts' );
		}
		return $sum;
	}
	function t339_assert_no_form_nesting( $html, $label ) {
		preg_match_all( '/<\/?form\b[^>]*>/i', $html, $m );
		$depth = 0;
		$max   = 0;
		foreach ( $m[0] as $tag ) {
			if ( 0 === stripos( $tag, '</form' ) ) { $depth = max( 0, $depth - 1 ); }
			else { ++$depth; $max = max( $max, $depth ); }
		}
		t339_same( 0, $depth, $label . ': all <form> tags balanced' );
		t339_check( $max <= 1, $label . ': zero nested <form> elements (max depth ' . $max . ')' );
	}
	function t339_parse_hreflang_html( $html ) {
		preg_match_all( '/<link\s+rel="alternate"\s+hreflang="([^"]+)"\s+href="([^"]+)"\s*\/>/', $html, $mm, PREG_SET_ORDER );
		$map = array();
		$order = array();
		foreach ( $mm as $row ) { $map[ $row[1] ] = html_entity_decode( $row[2], ENT_QUOTES ); $order[] = $row[1]; }
		return array( 'map' => $map, 'order' => $order );
	}
	function t339_head_hreflang_for( $blog_id, $post_id ) {
		$GLOBALS['current_blog_id'] = (int) $blog_id;
		$GLOBALS['routing_flags']['is_singular'] = true;
		$GLOBALS['routing_flags']['post_type']   = 'post';
		$GLOBALS['queried_object_id'] = (int) $post_id;
		ob_start();
		do_action( 'wp_head' );
		$html = (string) ob_get_clean();
		// Reset `$wpdb` blog context too via switch/restore if needed: hreflang uses permalinks from current blog via get_permalink.
		$GLOBALS['current_blog_id'] = 1;
		global $wpdb;
		$wpdb->set_blog_id( 1 );
		return t339_parse_hreflang_html( $html );
	}
	function t339_run_handler_mode( $hook_tag, array $post_fields, array $expect, $callable = null ) {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		$_POST = $post_fields;
		$before_links = t339_link_rows();
		$before_posts = t339_posts_count();
		$before_blogs = count( $GLOBALS['wp_blogs'] );
		$before_sitemeta_switcher = get_site_option( 'sagnis_multilingual_switcher_auto', '__unset__' );
		$before_sitemeta_fallback = get_site_option( 'sagnis_multilingual_fallback_mode', '__unset__' );
		$before_registry = get_site_option( 'sagnis_multilingual_registry', null );

		$GLOBALS['t339_verify_after'] = static function () use ( $before_links, $before_posts, $before_blogs, $before_sitemeta_switcher, $before_sitemeta_fallback, $before_registry, $expect, $callable ) {
			if ( ! empty( $expect['wp_die'] ) ) {
				t339_check( is_array( $GLOBALS['wp_die_called'] ), 'Expected wp_die to reject request' );
				t339_same( (int) $expect['wp_die'], (int) ( $GLOBALS['wp_die_called']['code'] ?? 0 ), 'wp_die status code matches expected' );
				t339_same( null, $GLOBALS['redirect_url'], 'No redirect emitted after wp_die' );
			} else {
				t339_check( null === $GLOBALS['wp_die_called'], 'wp_die was NOT called: ' . (string) ( $GLOBALS['wp_die_called']['message'] ?? '' ) );
				t339_check( is_string( $GLOBALS['redirect_url'] ) && '' !== $GLOBALS['redirect_url'], 'Handler exited via redirect URL' );
			}
			if ( ! empty( $expect['zero_changes'] ) ) {
				t339_same( json_encode( $before_links ), json_encode( t339_link_rows() ), 'Zero link table row changes on rejected handler' );
				t339_same( $before_posts, t339_posts_count(), 'Zero post insert/delete changes on rejected handler' );
				t339_same( $before_blogs, count( $GLOBALS['wp_blogs'] ), 'Zero blog changes on rejected handler' );
				t339_same( $before_sitemeta_switcher, get_site_option( 'sagnis_multilingual_switcher_auto', '__unset__' ), 'Switcher placement option unchanged on rejected handler' );
				t339_same( $before_sitemeta_fallback, get_site_option( 'sagnis_multilingual_fallback_mode', '__unset__' ), 'Fallback mode option unchanged on rejected handler' );
				t339_same( $before_registry, get_site_option( 'sagnis_multilingual_registry', null ), 'Registry option unchanged on rejected handler' );
			}
			if ( is_callable( $callable ) ) { call_user_func( $callable, $before_links ); }
		};

		do_action( $hook_tag );
		t339_check( false, 'Handler ' . $hook_tag . ' returned without exiting via redirect or wp_die' );
	}

	// Shutdown verifier handles post-exit and wp_die child assertions.
	function t339_shutdown() {
		$last_err = error_get_last();
		if ( is_array( $last_err ) && in_array( (int) $last_err['type'], array( E_ERROR, E_PARSE, E_COMPILE_ERROR ), true ) ) {
			$GLOBALS['t339_failures'][] = 'PHP fatal at shutdown: ' . $last_err['message'] . ' at ' . $last_err['file'] . ':' . $last_err['line'];
		}
		$cb = $GLOBALS['t339_verify_after'];
		if ( is_callable( $cb ) ) {
			$GLOBALS['t339_verify_after'] = null;
			try {
				call_user_func( $cb );
			} catch ( \Throwable $e ) {
				$GLOBALS['t339_failures'][] = 'Verify callback threw: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine();
			}
		}
		if ( ! empty( $GLOBALS['php_warnings'] ) ) {
			$GLOBALS['t339_failures'][] = 'Unexpected PHP warnings/notices: ' . json_encode( array_slice( $GLOBALS['php_warnings'], 0, 10 ) );
		}
		if ( ! empty( $GLOBALS['doing_it_wrong'] ) ) {
			$GLOBALS['t339_failures'][] = 'Unexpected _doing_it_wrong notices: ' . json_encode( $GLOBALS['doing_it_wrong'] );
		}
		$failures = array_values( array_unique( $GLOBALS['t339_failures'] ) );
		$json = array( 'assertions' => (int) $GLOBALS['t339_assertions'], 'failures' => $failures );
		echo "\n===T339JSON===\n" . json_encode( $json ) . "\n";
		exit( empty( $failures ) ? 0 : 1 );
	}
	register_shutdown_function( 't339_shutdown' );

	// -----------------------------------------------------------------------
	// Child scenarios.
	// -----------------------------------------------------------------------
	switch ( $mode ) {
		case 'alpha10_defaults':
			foreach ( array( '' => 'en_US', 'de_DE' => 'de_DE', 'en_US' => 'en_US' ) as $wplang => $expected_locale ) {
				t339_boot_alpha10( (string) $wplang );
				$reg = sagnis_multilingual_get_registry();
				t339_same( 1, $reg['version'], 'Alpha 10 sitemeta yields registry schema v1 for WPLANG=' . $wplang );
				t339_same( array( 'default' ), $reg['group_order'], 'Default group order only' );
				t339_same( array( 'Default' ), array_values( array_map( static function ( $g ) { return $g['label']; }, $reg['groups'] ) ), 'Default group label preserved' );
				t339_same( array( 1 ), array_keys( $reg['languages'] ), 'Only blog 1 in default languages map' );
				t339_same( $expected_locale, $reg['languages'][1]['locale'], 'Blog 1 default locale derived from WPLANG ' . $wplang );
				t339_same( $expected_locale, $reg['groups']['default']['default_locale'], 'Default group default_locale matches WPLANG' );
				t339_same( 'default', $reg['languages'][1]['site_group'], 'Blog 1 belongs to default site group' );
				t339_same( 'example.test', $reg['languages'][1]['domain'], 'Default registry domain from network domain' );
				t339_same( '/', $reg['languages'][1]['path'], 'Default registry path is root' );
				t339_same( true, $reg['languages'][1]['active'], 'Default registry blog 1 active' );
			}
			t339_same( array(), $GLOBALS['site_option_writes'], 'Zero site option writes across all Alpha 10 default reads' );
			t339_same( array(), $GLOBALS['option_write_log'], 'Zero blog option writes across all Alpha 10 default reads' );
			t339_same( 0, $GLOBALS['wpmu_create_blog_calls'], 'Zero wpmu_create_blog calls on Alpha 10 registry reads' );
			t339_same( 1, count( $GLOBALS['wp_blogs'] ), 'wp_blogs count stays 1 after Alpha 10 reads' );

			t339_same( '.langtest.test', sagnis_multilingual_compute_cookie_domain( 'fr.langtest.test:8080', 'langtest.test:8080' ), 'Subdomain SSO cookie domain is .langtest.test ignoring ports' );
			t339_same( '.langtest.test', sagnis_multilingual_compute_cookie_domain( 'langtest.test:8080', 'langtest.test' ), 'Main host cookie domain is .langtest.test ignoring port' );
			t339_same( '', sagnis_multilingual_compute_cookie_domain( 'brandb.test:8080', 'langtest.test:8080' ), 'Custom domain gets host-only cookie domain (empty)' );
			t339_same( '', sagnis_multilingual_compute_cookie_domain( 'fr.langtest.test', 'langtest.test', false ), 'Explicit SSO disabled yields host-only cookie domain' );
			t339_same( '', sagnis_multilingual_compute_cookie_domain( '127.0.0.1:8080', '127.0.0.1:8080' ), 'IP literal network host yields host-only cookie domain' );
			break;

		case 'bootstrap_no_wp_network':
			// Regression for Alpha 11 Playground runPHP fatal: Class "WP_Network" not found during
			// starter post deletion before Multisite ms-settings.php loads class-wp-network.php.
			t339_boot_alpha10( '' );
			t339_check( ! class_exists( 'WP_Network' ), 'Regression precondition: WP_Network class initially not loaded in this child process' );
			$GLOBALS['t339_simulate_core_get_network'] = true;
			sagnis_multilingual_reset_registry_cache();
			$reg = sagnis_multilingual_get_registry();
			t339_check( class_exists( 'WP_Network' ), 'Safe get_network helper lazy-loads WP_Network class file when missing' );
			t339_check( is_array( $reg ) && isset( $reg['languages'][1] ), 'Default registry builds cleanly without WP_Network preloaded (no fatal)' );
			t339_check( is_string( $reg['languages'][1]['domain'] ) && '' !== $reg['languages'][1]['domain'], 'Fallback registry domain is a non-empty string' );
			$lang = sagnis_multilingual_get_language_by_blog( 1 );
			t339_check( is_array( $lang ) && (int) $lang['blog_id'] === 1, 'get_language_by_blog(1) returns blog 1 entry cleanly' );
			// Exercise the exact caller from the Playground fatal stack trace (before_delete_post hook).
			sagnis_multilingual_on_before_delete_post( 999999 );
			t339_check( true, 'before_delete_post hook completes without WP_Network fatal on unloaded-class context' );
			break;

		case 'cookie_sso_optout':
			$GLOBALS['network_domain'] = 'langtest.test:8080';
			$_SERVER['HTTP_HOST'] = 'fr.langtest.test:8080';
			add_filter( 'sagnis.multilingual_subdomain_cookie_sso', '__return_false_stub', 10, 1 );
			function __return_false_stub( $v ) { return false; }
			sagnis_multilingual_prepare_cookie_domain();
			t339_check( ! defined( 'COOKIE_DOMAIN' ), 'COOKIE_DOMAIN left undefined by opt-out filter (core defines host-only empty domain)' );
			if ( ! defined( 'COOKIE_DOMAIN' ) ) { define( 'COOKIE_DOMAIN', '' ); }
			t339_same( '', COOKIE_DOMAIN, 'Effective COOKIE_DOMAIN is empty (host-only) with SSO opt-out' );
			break;

		case 'cookie_sso_enabled':
			$GLOBALS['network_domain'] = 'langtest.test:8080';
			$_SERVER['HTTP_HOST'] = 'fr.langtest.test:8080';
			sagnis_multilingual_prepare_cookie_domain();
			t339_check( defined( 'COOKIE_DOMAIN' ), 'COOKIE_DOMAIN defined by default subdomain SSO' );
			t339_same( '.langtest.test', defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : null, 'COOKIE_DOMAIN scoped to .langtest.test (port stripped)' );
			break;

		case 'cross_flow':
			$world = t339_provision_two_groups();
			$p     = $world['posts'];
			switch_to_blog( 1 );
			$untranslatedEn = (int) wp_insert_post( array( 'post_title' => 'English only story', 'post_content' => 'Only English body', 'post_status' => 'publish', 'post_type' => 'post', 'post_author' => 1 ) );
			restore_current_blog();

			$lpA  = sagnis_multilingual_link_posts( array( 1 => $p[1], 2 => $p[2] ), 'manual', array( 2 => array( 'source_blog_id' => 1, 'source_post_id' => $p[1] ) ) );
			t339_check( is_array( $lpA ) && ! empty( $lpA['group_uuid'] ), 'link_posts linked EN+DE in group default' );
			$lpFr = sagnis_multilingual_link_into_cluster( 1, $p[1], 3, $p[3], array(), 'manual' );
			t339_check( is_array( $lpFr ) && $lpFr['group_uuid'] === $lpA['group_uuid'] && true === $lpFr['created'], 'link_into_cluster joined FR into same cluster UUID' );
			$lpB  = sagnis_multilingual_link_into_cluster( 4, $p[4], 5, $p[5], array(), 'manual' );
			t339_check( is_array( $lpB ) && $lpB['group_uuid'] !== $lpA['group_uuid'], 'Brand B linked pair has separate cluster UUID from group A' );
			t339_assert_global_mirror_invariant( 'after cross-group link setup' );

			t339_same( 'en_US', sagnis_multilingual_get_group_default_locale( 'default' ), 'Group default default_locale is en_US' );
			t339_same( 'en_US', sagnis_multilingual_get_group_default_locale( 'brand-b' ), 'Brand B default_locale is en_US' );
			t339_same( 1, (int) sagnis_multilingual_get_group_default_blog_id( 'default' ), 'Group default default blog is 1' );
			t339_same( 4, (int) sagnis_multilingual_get_group_default_blog_id( 'brand-b' ), 'Brand B default blog is 4' );

			// get_translations / batch_get_translations group-scoped agreement.
			$trEn = sagnis_multilingual_get_translations( 1, $p[1] );
			t339_same( array( 2, 3 ), array_keys( $trEn ), 'get_translations on group A English returns blogs 2 and 3 only' );
			t339_same( array( 2 => $p[2], 3 => $p[3] ), array( 2 => (int) $trEn[2]['post_id'], 3 => (int) $trEn[3]['post_id'] ), 'Group A translation post IDs match' );
			t339_check( 0 === strpos( $trEn[2]['url'], 'http://example.test/de/' ) && 0 === strpos( $trEn[3]['url'], 'http://fr.example.test/' ), 'Translation URLs are absolute with /de/ and subdomain hosts' );
			$trB = sagnis_multilingual_get_translations( 4, $p[4] );
			t339_same( array( 5 ), array_keys( $trB ), 'get_translations on Brand B English returns blog 5 only' );
			t339_check( 0 === strpos( $trB[5]['url'], 'http://brandb-de.example.test/' ), 'Brand B German URL uses Brand B custom domain host' );

			$batchEn = sagnis_multilingual_batch_get_translations( 1, array( $p[1], $untranslatedEn ) );
			t339_same( array_keys( $trEn ), array_keys( $batchEn[ $p[1] ] ), 'batch_get_translations blog 1 sibling blog IDs identical to get_translations' );
			t339_same( (int) $trEn[2]['post_id'], (int) $batchEn[ $p[1] ][2]['post_id'], 'batch_get_translations post_id matches get_translations' );
			t339_same( array(), $batchEn[ $untranslatedEn ], 'batch_get_translations on unlinked English post returns empty siblings' );
			$batchDe = sagnis_multilingual_batch_get_translations( 2, array( $p[2] ) );
			t339_same( array( 1, 3 ), array_keys( $batchDe[ $p[2] ] ), 'batch_get_translations from German blog 2 returns blogs 1 and 3 in same group only' );

			// Switcher data & HTML group boundaries.
			$swA = sagnis_multilingual_switcher_items( array( 'current_post_id' => $p[1], 'site_group' => 'brand-b' ) );
			t339_same( array( 1, 2, 3 ), array_map( static function ( $i ) { return (int) $i['blog_id']; }, $swA ), 'switcher_items ignores cross-group site_group override and returns group A blogs 1,2,3' );
			t339_same( array( 'en_US', 'de_DE', 'fr_FR' ), array_map( static function ( $i ) { return (string) $i['locale']; }, $swA ), 'Group A switcher locales exact' );
			foreach ( $swA as $item ) {
				$bid = (int) $item['blog_id'];
				$exp = ( 1 === $bid ) ? get_permalink( $p[1] ) : $trEn[ $bid ]['url'];
				t339_same( $exp, $item['url'], 'Group A switcher URL matches canonical counterpart URL for blog ' . $bid );
				t339_same( false, $item['is_fallback'], 'Linked switcher item is_fallback=false for blog ' . $bid );
			}
			$swHtmlA = sagnis_multilingual_render_switcher( array( 'current_post_id' => $p[1] ) );
			t339_check( false !== strpos( $swHtmlA, '<nav class="sagnis-language-switcher" aria-label="Languages">' ), 'Rendered switcher nav with aria-label present' );
			t339_same( 3, substr_count( $swHtmlA, '<a href=' ), 'Group A switcher HTML has 3 anchor links' );
			t339_check( false === strpos( $swHtmlA, 'brandb.example.test' ) && false === strpos( $swHtmlA, 'brandb-de.example.test' ) && false === strpos( $swHtmlA, 'href="/' ), 'Group A switcher HTML has zero Brand B URLs and zero root-relative hrefs' );

			// hreflang HTML via real wp_head hook (reciprocal & group-scoped x-default).
			$hlEn = t339_head_hreflang_for( 1, $p[1] );
			$hlDe = t339_head_hreflang_for( 2, $p[2] );
			$hlFr = t339_head_hreflang_for( 3, $p[3] );
			$expEnPerm = get_permalink( $p[1] );
			$expDePerm = (string) get_home_url( 2, '/' );
			switch_to_blog( 2 );
			$expDePerm = get_permalink( $p[2] );
			restore_current_blog();
			switch_to_blog( 3 );
			$expFrPerm = get_permalink( $p[3] );
			restore_current_blog();

			foreach ( array( 'en' => $hlEn, 'de' => $hlDe, 'fr' => $hlFr ) as $key => $set ) {
				$keys = array_keys( $set['map'] );
				sort( $keys );
				t339_same( array( 'de-DE', 'en-US', 'fr-FR', 'x-default' ), $keys, "hreflang set $key has exact 4 keys (no Brand B leak)" );
				t339_same( $expEnPerm, $set['map']['en-US'], "hreflang $key en-US points to English permalink" );
				t339_same( $expDePerm, $set['map']['de-DE'], "hreflang $key de-DE points to German permalink" );
				t339_same( $expFrPerm, $set['map']['fr-FR'], "hreflang $key fr-FR points to French permalink" );
				t339_same( $expEnPerm, $set['map']['x-default'], "hreflang $key x-default points to group default (English) counterpart" );
				t339_same( 'x-default', $set['order'][ count( $set['order'] ) - 1 ], "hreflang $key x-default rendered last" );
			}

			// Untranslated post: no hreflang to homepage, homepage fallback & omit policy in switcher.
			$hlUn = t339_head_hreflang_for( 1, $untranslatedEn );
			t339_same( array( 'en-US', 'x-default' ), array_keys( $hlUn['map'] ), 'Untranslated English post hreflang omits missing de-DE and fr-FR completely' );
			t339_same( get_permalink( $untranslatedEn ), $hlUn['map']['x-default'], 'Untranslated English post x-default is self URL' );
			$swUn = sagnis_multilingual_switcher_items( array( 'current_post_id' => $untranslatedEn ) );
			t339_same( array( 1, 2, 3 ), array_map( static function ( $i ) { return (int) $i['blog_id']; }, $swUn ), 'Default homepage fallback keeps all 3 group A items in switcher' );
			t339_same( 'http://example.test/de/', $swUn[1]['url'], 'Untranslated German switcher item links to German homepage' );
			t339_same( true, $swUn[1]['is_fallback'], 'Untranslated German switcher item flagged is_fallback=true' );

			update_site_option( 'sagnis_multilingual_fallback_mode', 'omit' );
			sagnis_multilingual_reset_routing_option_cache();
			$swOmit = sagnis_multilingual_switcher_items( array( 'current_post_id' => $untranslatedEn ) );
			t339_same( array( 1 ), array_map( static function ( $i ) { return (int) $i['blog_id']; }, $swOmit ), 'omit fallback removes untranslated German/French items from switcher' );
			t339_same( '', sagnis_multilingual_render_switcher( array( 'current_post_id' => $untranslatedEn ) ), 'Rendered switcher returns empty string when fewer than 2 items remain' );
			update_site_option( 'sagnis_multilingual_fallback_mode', 'archive' );
			sagnis_multilingual_reset_routing_option_cache();
			$swArch = sagnis_multilingual_switcher_items( array( 'current_post_id' => $untranslatedEn ) );
			t339_same( 'http://example.test/de/', $swArch[1]['url'], 'archive fallback without posts page falls back to target language home URL' );
			update_site_option( 'sagnis_multilingual_fallback_mode', 'homepage' );
			sagnis_multilingual_reset_routing_option_cache();

			// Hard cross-group negative on Brand B (both share en_US and de_DE with group A).
			switch_to_blog( 4 );
			$swB = sagnis_multilingual_switcher_items( array( 'current_post_id' => $p[4], 'site_group' => 'default' ) );
			restore_current_blog();
			t339_same( array( 4, 5 ), array_map( static function ( $i ) { return (int) $i['blog_id']; }, $swB ), 'Brand B switcher on blog 4 returns blogs 4 and 5 only even if site_group=default requested' );
			$hlBEn = t339_head_hreflang_for( 4, $p[4] );
			$hlBDe = t339_head_hreflang_for( 5, $p[5] );
			switch_to_blog( 4 );
			$expBEnPerm = get_permalink( $p[4] );
			restore_current_blog();
			switch_to_blog( 5 );
			$expBDePerm = get_permalink( $p[5] );
			restore_current_blog();
			foreach ( array( 'bEn' => $hlBEn, 'bDe' => $hlBDe ) as $label => $set ) {
				$keys = array_keys( $set['map'] );
				sort( $keys );
				t339_same( array( 'de-DE', 'en-US', 'x-default' ), $keys, "Brand B $label hreflang has ONLY en-US, de-DE, x-default (no fr-FR from group A)" );
				t339_same( $expBEnPerm, $set['map']['en-US'], "Brand B $label en-US points to Brand B English URL (not group A English)" );
				t339_same( $expBDePerm, $set['map']['de-DE'], "Brand B $label de-DE points to Brand B German URL (not group A German)" );
				t339_same( $expBEnPerm, $set['map']['x-default'], "Brand B $label x-default is Brand B group default counterpart" );
				foreach ( $set['map'] as $u ) {
					$h = (string) wp_parse_url( $u, PHP_URL_HOST );
					t339_check( 'brandb.example.test' === $h || 'brandb-de.example.test' === $h, "Brand B $label hreflang URL host restricted to Brand B domains ($h)" );
				}
			}
			foreach ( array( $hlEn, $hlDe, $hlFr, $hlUn ) as $set ) {
				foreach ( $set['map'] as $u ) {
					$h = (string) wp_parse_url( $u, PHP_URL_HOST );
					t339_check( 'brandb.example.test' !== $h && 'brandb-de.example.test' !== $h, 'Group A hreflang URL never points to Brand B host' );
				}
			}

			// REST fields via real rest_api_init hook and get_callback functions.
			$GLOBALS['rest_fields'] = array();
			do_action( 'rest_api_init' );
			$restFields = $GLOBALS['rest_fields']['post'] ?? array();
			t339_check( isset( $restFields['sagnis_language'], $restFields['sagnis_translations'] ), 'rest_api_init registered both sagnis REST fields for post' );
			t339_same( true, $restFields['sagnis_translations']['schema']['readonly'], 'sagnis_translations schema readonly=true' );
			t339_same( true, $restFields['sagnis_language']['schema']['readonly'], 'sagnis_language schema readonly=true' );
			t339_same( 'object', $restFields['sagnis_translations']['schema']['type'], 'sagnis_translations schema type object' );

			$cbLang = $restFields['sagnis_language']['get_callback'];
			$cbTr   = $restFields['sagnis_translations']['get_callback'];
			$langEn = call_user_func( $cbLang, array( 'id' => $p[1] ) );
			t339_same( array( 'locale' => 'en_US', 'site_group' => 'default' ), $langEn, 'REST sagnis_language on blog 1 exact shape' );
			$restTrEn = call_user_func( $cbTr, array( 'id' => $p[1] ) );
			t339_same( array( 'de_DE', 'fr_FR' ), array_keys( $restTrEn ), 'REST sagnis_translations on blog 1 has de_DE and fr_FR only' );
			t339_same( 2, (int) $restTrEn['de_DE']['blog_id'], 'REST group A de_DE entry blog_id is 2' );
			t339_same( $trEn[2]['url'], $restTrEn['de_DE']['url'], 'REST group A de_DE URL matches get_translations URL' );
			t339_same( $trEn[3]['url'], $restTrEn['fr_FR']['url'], 'REST group A fr_FR URL matches get_translations URL' );

			switch_to_blog( 4 );
			$langB = call_user_func( $cbLang, array( 'id' => $p[4] ) );
			$restTrB = call_user_func( $cbTr, array( 'id' => $p[4] ) );
			$restEmptyB = call_user_func( $cbTr, array( 'id' => 999999 ) );
			restore_current_blog();
			t339_same( array( 'locale' => 'en_US', 'site_group' => 'brand-b' ), $langB, 'REST sagnis_language on Brand B blog 4 reports site_group brand-b' );
			t339_same( array( 'de_DE' ), array_keys( $restTrB ), 'REST Brand B sagnis_translations has ONLY de_DE key despite group A also having de_DE' );
			t339_same( 5, (int) $restTrB['de_DE']['blog_id'], 'REST Brand B de_DE entry points to Brand B blog 5 (not group A blog 2)' );
			t339_same( $trB[5]['url'], $restTrB['de_DE']['url'], 'REST Brand B de_DE URL matches Brand B get_translations URL' );
			t339_check( $restEmptyB instanceof stdClass && '{}' === json_encode( $restEmptyB ), 'Empty REST sagnis_translations serializes as JSON {} object (not [])' );
			break;

		case 'negative_api':
			$world = t339_provision_two_groups();
			$p     = $world['posts'];
			sagnis_multilingual_link_into_cluster( 1, $p[1], 2, $p[2] );
			$linksBefore = t339_link_rows();

			$offMain = sagnis_multilingual_set_language_active( 1, false, 1 );
			t339_check( is_wp_error( $offMain ) && 'sagnis_multilingual_main_site_protected' === $offMain->get_error_code(), 'blog_id=1 deactivation refused with main_site_protected' );
			$offBrandDef = sagnis_multilingual_set_language_active( 4, false, 1 );
			t339_check( is_wp_error( $offBrandDef ) && 'sagnis_multilingual_group_default_cannot_deactivate' === $offBrandDef->get_error_code(), 'Group default language (blog 4 brand-b) deactivation refused' );
			t339_same( true, sagnis_multilingual_get_language_by_blog( 4 )['active'], 'Group default language remains active in registry' );
			$offNonAdmin = sagnis_multilingual_set_language_active( 2, false, 2 );
			t339_check( is_wp_error( $offNonAdmin ) && 'sagnis_multilingual_forbidden' === $offNonAdmin->get_error_code(), 'Non-manage_network user cannot deactivate a language' );

			$delB = sagnis_multilingual_delete_group( 'brand-b', 1 );
			$delD = sagnis_multilingual_delete_group( 'default', 1 );
			t339_check( is_wp_error( $delB ) && 'sagnis_multilingual_group_not_empty' === $delB->get_error_code(), 'Non-empty brand-b group deletion refused with WP_Error' );
			t339_check( is_wp_error( $delD ) && 'sagnis_multilingual_default_group_protected' === $delD->get_error_code(), 'Default group deletion refused with WP_Error' );
			t339_same( 5, count( $GLOBALS['wp_blogs'] ), 'Group delete refusals left all 5 blogs untouched' );
			t339_same( json_encode( $linksBefore ), json_encode( t339_link_rows() ), 'Group delete refusals caused zero link table changes' );
			t339_same( true, is_array( sagnis_multilingual_get_site_groups() ) && isset( sagnis_multilingual_get_registry()['groups']['brand-b'] ), 'Brand B group still present in registry' );

			$cg1 = sagnis_multilingual_link_into_cluster( 1, $p[1], 4, $p[4] );
			$cg2 = sagnis_multilingual_link_posts( array( 1 => $p[1], 4 => $p[4] ), 'manual' );
			$cg3 = sagnis_multilingual_link_into_cluster( 5, $p[5], 2, $p[2] );
			foreach ( array( $cg1, $cg2, $cg3 ) as $idx => $cg ) {
				t339_check( is_wp_error( $cg ) && 'sagnis_multilingual_cross_group_forbidden' === $cg->get_error_code(), "Cross-group link call $idx rejected with sagnis_multilingual_cross_group_forbidden" );
			}
			t339_same( json_encode( $linksBefore ), json_encode( t339_link_rows() ), 'Cross-group link rejections caused zero link row changes' );
			t339_assert_global_mirror_invariant( 'after negative group/link matrix' );

			// Role allowlist clamping through filter and membership provisioning.
			foreach ( array( 'administrator', 'super-admin', 'manage_options' ) as $badRole ) {
				$cbBad = static function () use ( $badRole ) { return $badRole; };
				add_filter( 'sagnis.multilingual_default_member_role', $cbBad, 10, 1 );
				t339_same( 'editor', sagnis_multilingual_get_default_member_role(), "Role filter '$badRole' coerced back to editor" );
				remove_filter( 'sagnis.multilingual_default_member_role', $cbBad, 10 );
			}
			$saveBad = sagnis_multilingual_save_default_member_role( 'administrator' );
			t339_check( is_wp_error( $saveBad ), 'save_default_member_role rejects administrator' );

			if ( ! function_exists( 'sagnis_multilingual_admin_ensure_target_membership' ) ) {
				require_once ABSPATH . 'wp-admin/sagnis/multilingual-admin.php';
			}
			$GLOBALS['user_roles'][1][2] = 'editor';
			$cbAdminFilter = static function () { return 'administrator'; };
			add_filter( 'sagnis.multilingual_default_member_role', $cbAdminFilter, 10, 1 );
			$memRes = sagnis_multilingual_admin_ensure_target_membership( 2, 2 );
			remove_filter( 'sagnis.multilingual_default_member_role', $cbAdminFilter, 10 );
			t339_same( true, $memRes, 'ensure_target_membership grants membership for non-super-admin editor' );
			t339_same( 'editor', $GLOBALS['user_roles'][2][2], 'Auto-provisioned target membership role is editor even with administrator filter' );
			switch_to_blog( 2 );
			t339_same( false, user_can( 2, 'manage_options' ), 'Auto-provisioned user has NO manage_options on target blog' );
			t339_same( false, user_can( 2, 'manage_network' ), 'Auto-provisioned user has NO manage_network on target blog' );
			restore_current_blog();

			// Reachability SSRF & permission prechecks (http_get_calls must remain 0 on blocks).
			$GLOBALS['http_get_calls'] = array();
			$rNonAdmin = sagnis_multilingual_check_language_reachability( 2, 2 );
			t339_check( is_wp_error( $rNonAdmin ) && 'sagnis_multilingual_forbidden' === $rNonAdmin->get_error_code(), 'Reachability by non-manage_network user refused before HTTP' );
			$rGhost = sagnis_multilingual_check_language_reachability( 2, 99999 );
			t339_check( is_wp_error( $rGhost ) && 'sagnis_multilingual_forbidden' === $rGhost->get_error_code(), 'Reachability by nonexistent user refused before HTTP' );
			t339_same( 0, count( $GLOBALS['http_get_calls'] ), 'Zero wp_safe_remote_get calls for unauthorized reachability actors' );

			foreach ( array( 'http://127.0.0.1:8080/', 'http://10.0.0.8/', 'http://localhost/' ) as $badHome ) {
				$GLOBALS['blog_options'][2]['home'] = $badHome;
				$res = sagnis_multilingual_check_language_reachability( 2, 1 );
				t339_check( is_wp_error( $res ), 'Reachability blocked host ' . $badHome . ' returned WP_Error' );
			}
			t339_same( 0, count( $GLOBALS['http_get_calls'] ), 'Zero wp_safe_remote_get calls for IP literal and localhost reachability targets' );

			$GLOBALS['blog_options'][2]['home'] = 'http://internal-probe.example.com/';
			foreach ( array( '10.0.0.5', '192.168.1.20', '172.16.5.4' ) as $privIp ) {
				$cbPriv = static function () use ( $privIp ) { return array( $privIp ); };
				add_filter( 'sagnis.multilingual_probe_resolved_ips', $cbPriv, 10, 2 );
				$res = sagnis_multilingual_check_language_reachability( 2, 1 );
				remove_filter( 'sagnis.multilingual_probe_resolved_ips', $cbPriv, 10 );
				t339_check( is_wp_error( $res ) && 'sagnis_multilingual_reachability_private_ip' === $res->get_error_code(), 'Private-resolved host ' . $privIp . ' rejected with reachability_private_ip before HTTP' );
			}
			t339_same( 0, count( $GLOBALS['http_get_calls'] ), 'Zero wp_safe_remote_get calls for private-IP DNS targets' );

			$GLOBALS['blog_options'][2]['home'] = 'http://example.com:8080/';
			$cbPub = static function () { return array( '93.184.216.34' ); };
			add_filter( 'sagnis.multilingual_probe_resolved_ips', $cbPub, 10, 2 );
			$rOk = sagnis_multilingual_check_language_reachability( 2, 1 );
			remove_filter( 'sagnis.multilingual_probe_resolved_ips', $cbPub, 10 );
			t339_same( 1, count( $GLOBALS['http_get_calls'] ), 'Public reachability probe invoked wp_safe_remote_get exactly once (stubbed, offline)' );
			t339_same( 0, (int) $GLOBALS['http_get_calls'][0][1]['redirection'], 'wp_safe_remote_get called with redirection => 0 (never follows redirects)' );
			t339_same( 8, (int) $GLOBALS['http_get_calls'][0][1]['timeout'], 'wp_safe_remote_get called with bounded timeout 8' );
			t339_same( true, is_array( $rOk ) && $rOk['ok'], 'Public reachability diagnostic result ok=true from stubbed HTTP 200' );
			$GLOBALS['blog_options'][2]['home'] = 'http://example.test/de';
			break;

		case 'permalink_and_unlink':
			$world = t339_provision_two_groups();
			$p     = $world['posts'];
			switch_to_blog( 2 );
			$pidThrow = (int) wp_insert_post( array( 'post_title' => 'Throw target', 'post_content' => 'x', 'post_status' => 'publish' ) );
			restore_current_blog();

			$blogBefore   = get_current_blog_id();
			$prefixBefore = $wpdb->prefix;
			$structBefore = $GLOBALS['wp_rewrite']->permalink_structure;
			$markerBefore = $GLOBALS['wp_rewrite']->blog_marker;

			$GLOBALS['throw_permalink_for'][ $pidThrow ] = true;
			$caught1 = false;
			try {
				sagnis_multilingual_get_blog_permalink( 2, $pidThrow );
			} catch ( RuntimeException $e ) {
				$caught1 = true;
			}
			t339_same( true, $caught1, 'Exception from inner get_permalink propagated out of get_blog_permalink' );
			t339_same( $blogBefore, get_current_blog_id(), 'get_current_blog_id restored after thrown permalink exception' );
			t339_same( $prefixBefore, $wpdb->prefix, '$wpdb->prefix restored after thrown permalink exception' );
			t339_same( $structBefore, $GLOBALS['wp_rewrite']->permalink_structure, '$wp_rewrite->permalink_structure restored after exception' );
			t339_same( $markerBefore, $GLOBALS['wp_rewrite']->blog_marker, '$wp_rewrite blog marker restored after exception' );
			t339_same( false, ms_is_switched(), 'ms_is_switched() false after exception' );
			t339_same( array(), $GLOBALS['blog_stack'], 'Blog switch stack empty after exception' );

			$caught2 = false;
			try {
				sagnis_multilingual_call_for_blog_urls( 2, array( $pidThrow, $p[2] ) );
			} catch ( RuntimeException $e ) {
				$caught2 = true;
			}
			t339_same( true, $caught2, 'call_for_blog_urls threw test exception' );
			t339_same( $blogBefore, get_current_blog_id(), 'call_for_blog_urls restored current blog in finally on exception' );
			t339_same( $prefixBefore, $wpdb->prefix, 'call_for_blog_urls restored $wpdb prefix in finally on exception' );
			t339_same( false, ms_is_switched(), 'ms_is_switched() false after call_for_blog_urls exception' );
			$GLOBALS['throw_permalink_for'] = array();

			// 3-member unlink leaves remaining 2 linked; neither post deleted/trashed.
			sagnis_multilingual_link_posts( array( 1 => $p[1], 2 => $p[2], 3 => $p[3] ), 'manual' );
			$okUn = sagnis_multilingual_unlink_post( 2, $p[2] );
			t339_same( true, $okUn, 'Unlink target member of 3-member cluster returns true' );
			$tr1 = sagnis_multilingual_get_translations( 1, $p[1], array( 'published_only' => false, 'with_urls' => false ) );
			t339_same( array( 3 ), array_keys( $tr1 ), 'After unlinking blog 2 of 3, blog 1 still linked to blog 3 only' );
			t339_same( array(), sagnis_multilingual_get_translations( 2, $p[2], array( 'published_only' => false ) ), 'Unlinked blog 2 post now has 0 siblings' );
			t339_same( array(), t339_mirror_values( 2, $p[2] ), 'Unlinked blog 2 post mirror postmeta removed' );
			switch_to_blog( 2 );
			$dePostStill = get_post( $p[2] );
			restore_current_blog();
			t339_check( is_object( $dePostStill ) && 'publish' === $dePostStill->post_status && 'DE Alpha' === $dePostStill->post_title, 'Unlinked post still exists unpublished-untouched (publish status & title intact)' );
			t339_assert_global_mirror_invariant( 'after 3-member unlink' );

			// 2-member unlink leaves inert 1-row cluster with exact 1:1 mirror on remaining post.
			switch_to_blog( 1 );
			$u1 = (int) wp_insert_post( array( 'post_title' => 'Pair EN', 'post_content' => 'en', 'post_status' => 'publish' ) );
			restore_current_blog();
			switch_to_blog( 3 );
			$u3 = (int) wp_insert_post( array( 'post_title' => 'Pair FR', 'post_content' => 'fr', 'post_status' => 'publish' ) );
			restore_current_blog();
			$pairRes = sagnis_multilingual_link_into_cluster( 1, $u1, 3, $u3 );
			$pairUuid = (string) $pairRes['group_uuid'];
			sagnis_multilingual_unlink_post( 3, $u3 );
			$oneRow = t339_link_row_for( 1, $u1 );
			t339_check( is_object( $oneRow ) && $pairUuid === (string) $oneRow->group_uuid, '2-member unlink leaves 1 singleton link row on remaining post' );
			t339_same( array( $pairUuid ), t339_mirror_values( 1, $u1 ), 'Remaining singleton row mirror matches link row UUID exactly once' );
			t339_same( array(), t339_mirror_values( 3, $u3 ), 'Unlinked 2nd member mirror removed completely' );
			t339_same( array(), sagnis_multilingual_get_translations( 1, $u1 ), 'Inert singleton row yields zero visible translations' );
			t339_assert_global_mirror_invariant( 'after 2-member unlink singleton' );

			// Permanent before_delete_post hook unlinks ONLY the deleted post.
			t339_same( 10, has_filter( 'before_delete_post', 'sagnis_multilingual_on_before_delete_post' ), 'Real before_delete_post hook registered by multilingual-links.php at priority 10' );
			switch_to_blog( 2 );
			$delPid = (int) wp_insert_post( array( 'post_title' => 'Delete me', 'post_content' => 'del', 'post_status' => 'publish' ) );
			restore_current_blog();
			switch_to_blog( 3 );
			$keepPid = (int) wp_insert_post( array( 'post_title' => 'Keep me', 'post_content' => 'keep', 'post_status' => 'publish' ) );
			restore_current_blog();
			$delLink = sagnis_multilingual_link_into_cluster( 2, $delPid, 3, $keepPid );
			$delUuid = (string) $delLink['group_uuid'];
			switch_to_blog( 2 );
			wp_delete_post( $delPid, true );
			restore_current_blog();
			t339_same( null, t339_link_row_for( 2, $delPid ), 'Deleted post link row removed by before_delete_post hook' );
			t339_same( array(), t339_mirror_values( 2, $delPid ), 'Deleted post mirror removed' );
			$keptRow = t339_link_row_for( 3, $keepPid );
			t339_check( is_object( $keptRow ) && $delUuid === (string) $keptRow->group_uuid, 'Surviving cluster post keeps its link row untouched' );
			t339_same( array( $delUuid ), t339_mirror_values( 3, $keepPid ), 'Surviving cluster post keeps its mirror untouched' );
			switch_to_blog( 3 );
			$keptPost = get_post( $keepPid );
			restore_current_blog();
			t339_check( is_object( $keptPost ), 'Surviving cluster post row still exists in DB' );
			t339_assert_global_mirror_invariant( 'after before_delete_post cleanup' );

			// Per-language get_locale() and language_attributes().
			$stackDepthBeforeLocale = count( $GLOBALS['blog_stack'] );
			switch_to_blog( 1 );
			t339_same( 'en_US', get_locale(), 'get_locale() on main blog 1 is en_US' );
			ob_start(); language_attributes(); $laEn = (string) ob_get_clean();
			t339_check( false !== strpos( $laEn, 'lang="en-' ) || false !== strpos( $laEn, 'lang="en"' ), 'language_attributes English starts with en' );
			restore_current_blog();
			switch_to_blog( 2 );
			t339_same( 'de_DE', get_locale(), 'get_locale() on German blog 2 returns de_DE from WPLANG' );
			ob_start(); language_attributes(); $laDe = (string) ob_get_clean();
			t339_check( false !== strpos( $laDe, 'lang="de' ), 'language_attributes German outputs de prefix (' . $laDe . ')' );
			restore_current_blog();
			t339_same( $stackDepthBeforeLocale, count( $GLOBALS['blog_stack'] ), 'Locale switch/restore stack depth balanced before blog 3 check' );
			switch_to_blog( 3 );
			t339_same( 'fr_FR', get_locale(), 'get_locale() on French blog 3 returns fr_FR' );
			restore_current_blog();
			t339_same( 'en_US', get_locale(), 'get_locale() restored to en_US after switching back' );
			break;

		case 'admin_cards_together':
			t339_same( 10, has_filter( 'sagnis.multilingual_admin_settings_cards', 'sagnis_multilingual_render_routing_settings_card' ), '#337 routing settings card hooked on sagnis.multilingual_admin_settings_cards in admin context' );
			t339_same( 10, has_filter( 'admin_post_sagnis_multilingual_switcher_settings', 'sagnis_multilingual_handle_switcher_settings' ), '#337 switcher settings handler hooked in admin context' );
			t339_same( 10, has_filter( 'admin_post_sagnis_multilingual_create_translation', 'sagnis_multilingual_admin_handle_create_translation' ), '#336 create_translation handler hooked via real admin_post action' );
			t339_same( 10, has_filter( 'admin_post_sagnis_multilingual_link_existing', 'sagnis_multilingual_admin_handle_link_existing' ), '#336 link_existing handler hooked via real admin_post action' );
			t339_same( 10, has_filter( 'admin_post_sagnis_multilingual_unlink_translation', 'sagnis_multilingual_admin_handle_unlink_translation' ), '#336 unlink_translation handler hooked via real admin_post action' );

			$world = t339_provision_two_groups();
			$p     = $world['posts'];
			sagnis_multilingual_link_into_cluster( 1, $p[1], 2, $p[2] );

			sagnis_multilingual_admin_register_metaboxes();
			t339_check( isset( $GLOBALS['meta_boxes']['sagnis-multilingual-translations'] ), 'Translations metabox registered under ID sagnis-multilingual-translations' );
			t339_same( 'Translations', $GLOBALS['meta_boxes']['sagnis-multilingual-translations']['title'], 'Translations metabox title exact' );

			$GLOBALS['php_warnings'] = array();
			ob_start();
			sagnis_multilingual_admin_render_page();
			$pageHtml = (string) ob_get_clean();
			t339_same( array(), $GLOBALS['php_warnings'], '#336 and #337 settings cards render together with zero PHP warnings/notices' );
			t339_check( false !== strpos( $pageHtml, 'Multilingual &amp; Site Groups' ), 'Settings page renders #336 H1 Multilingual & Site Groups' );
			t339_check( false !== strpos( $pageHtml, 'value="sagnis_multilingual_add_language"' ), 'Settings page contains #336 Add language form' );
			t339_check( false !== strpos( $pageHtml, 'id="sagnis-mt-new-group-label"' ), 'Settings page contains #336 Add site group form' );
			t339_check( false !== strpos( $pageHtml, 'Editorial defaults' ), 'Settings page contains #336 Editorial defaults card' );
			t339_check( false !== strpos( $pageHtml, 'sagnis-multilingual-routing-card' ), 'Settings page contains #337 switcher routing card div rendered via extension hook' );
			t339_check( false !== strpos( $pageHtml, 'Front-end language switcher and fallback' ), 'Settings page contains #337 routing card H2 heading' );
			t339_check( false !== strpos( $pageHtml, 'value="sagnis_multilingual_switcher_settings"' ), 'Settings page contains #337 switcher settings action input' );
			t339_check( false !== strpos( $pageHtml, 'id="sagnis_multilingual_switcher_auto"' ) && false !== strpos( $pageHtml, 'id="sagnis_multilingual_fallback_mode"' ), 'Settings page contains both #337 select field IDs' );
			t339_assert_no_form_nesting( $pageHtml, 'Combined #336+#337 network settings page HTML' );

			switch_to_blog( 1 );
			$srcObj = get_post( $p[1] );
			restore_current_blog();
			$GLOBALS['routing_flags']['post_type'] = 'post';
			ob_start();
			sagnis_multilingual_admin_render_metabox( $srcObj );
			$mbHtml = (string) ob_get_clean();
			t339_check( false !== strpos( $mbHtml, 'Create translation' ) && false !== strpos( $mbHtml, 'Link existing post' ), 'Metabox body renders Create translation and Link existing post buttons' );
			t339_check( false !== strpos( $mbHtml, 'Unlink' ), 'Metabox body renders Unlink button for linked German sibling' );
			t339_same( 0, substr_count( $mbHtml, '<form' ), 'Metabox body contains ZERO <form> tags (HTML5 external forms)' );

			$GLOBALS['post'] = $srcObj;
			ob_start();
			sagnis_multilingual_admin_render_editor_forms();
			$extForms = (string) ob_get_clean();
			unset( $GLOBALS['post'] );
			t339_assert_no_form_nesting( $extForms, 'External metabox forms HTML' );
			preg_match_all( '/\bform="([^"]+)"/', $mbHtml, $refs );
			$uniqueRefs = array_unique( $refs[1] );
			t339_check( count( $uniqueRefs ) >= 3, 'Metabox references external forms via form= attribute' );
			foreach ( $uniqueRefs as $fid ) {
				t339_check( false !== strpos( $extForms, '<form id="' . $fid . '" method="post" action="http://example.test/wp-admin/admin-post.php"' ), 'External form with matching ID exists posting to admin-post.php: ' . $fid );
			}
			// Verify external forms are outside the outer classic #post form.
			$combinedEditor = '<form id="post" method="post" action="post.php">' . $mbHtml . '</form>' . $extForms;
			t339_assert_no_form_nesting( $combinedEditor, 'Simulated classic #post outer form + external metabox forms' );
			preg_match( '/<form id="post"[^>]*>(.*?)<\/form>/s', $combinedEditor, $outerInner );
			t339_same( 0, substr_count( $outerInner[1] ?? '', '<form' ), 'No nested <form> tags appear inside the outer #post form inner HTML' );

			// Non-network-admin cannot render routing settings card or settings page.
			$GLOBALS['user_id'] = 2;
			$GLOBALS['user_roles'][1][2] = 'editor';
			ob_start();
			sagnis_multilingual_render_routing_settings_card();
			$unauthCard = (string) ob_get_clean();
			t339_same( '', $unauthCard, 'Routing settings card renders nothing for user without manage_network' );
			break;

		// ---------------- Exiting admin_post handler modes (real hooks) ----------------

		case 'handler_create_bad_nonce':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_create_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, 'mode' => 'duplicate', '_wpnonce' => 'bad-nonce-value',
			), array( 'wp_die' => 403, 'zero_changes' => true ) );
			break;

		case 'handler_create_bad_cap':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			$GLOBALS['user_id'] = 3; // contributor1, not allowed to edit post authored by admin (1).
			$GLOBALS['user_roles'][1][3] = 'contributor';
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_create_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, 'mode' => 'duplicate', '_wpnonce' => 'nonce-sagnis-multilingual-create-translation',
			), array( 'zero_changes' => true ), static function () {
				t339_check( ! is_user_member_of_blog( 3, 2 ), 'Unauthorized Create attempt did NOT auto-add user to target blog 2' );
			} );
			break;

		case 'handler_create_mode_create_ok':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			$GLOBALS['user_id'] = 2;
			$GLOBALS['user_roles'][1][2] = 'editor';
			$srcRow = null;
			switch_to_blog( 1 ); $srcRow = get_post( $p[1] ); restore_current_blog();
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_create_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, 'mode' => 'create', '_wpnonce' => 'nonce-sagnis-multilingual-create-translation',
			), array(), static function () use ( $p, $srcRow ) {
				global $wpdb;
				$target = $wpdb->get_row( "SELECT * FROM sagnis_00002_posts WHERE post_status = 'draft' ORDER BY ID DESC LIMIT 1" );
				t339_check( is_object( $target ) && (int) $target->ID > 0, 'Create handler inserted target draft on blog 2' );
				if ( ! is_object( $target ) ) { return; }
				t339_same( $srcRow->post_title, $target->post_title, 'Create mode copies source title' );
				t339_same( '', $target->post_content, 'Create mode leaves target content EMPTY (unlike duplicate)' );
				t339_same( 'draft', $target->post_status, 'Created translation stays draft (never auto-published)' );
				t339_same( 1, (int) $target->post_author, 'Editor with edit_others_posts preserves original post_author' );
				$lr = t339_link_row_for( 2, (int) $target->ID );
				t339_check( is_object( $lr ) && 'manual' === $lr->link_mode, 'Link row created with link_mode manual' );
				t339_same( '', (string) $lr->source_blog_id, 'Create mode provenance source_blog_id is NULL' );
				t339_same( '', (string) $lr->source_post_id, 'Create mode provenance source_post_id is NULL' );
				$srcTr = sagnis_multilingual_get_translations( 1, $p[1], array( 'published_only' => false ) );
				t339_same( (int) $target->ID, (int) ( $srcTr[2]['post_id'] ?? 0 ), 'get_translations from source sees newly created draft' );
				t339_same( 'editor', $GLOBALS['user_roles'][2][2] ?? null, 'editor1 auto-membership role is editor on target blog' );
				t339_check( ! in_array( 2, $GLOBALS['super_admin_ids'], true ), 'editor1 never added to super_admin_ids' );
				switch_to_blog( 2 );
				t339_same( false, user_can( 2, 'manage_options' ), 'editor1 has NO administrator/manage_options cap on blog 2' );
				restore_current_blog();
				$pu = wp_parse_url( (string) $GLOBALS['redirect_url'] );
				parse_str( (string) ( $pu['query'] ?? '' ), $qs );
				t339_same( '/de/wp-admin/post.php', $pu['path'], 'Browser redirect lands on German blog /de/wp-admin/post.php editor URL' );
				t339_same( (string) $target->ID, (string) ( $qs['post'] ?? '' ), 'Redirect query post ID is the new German draft' );
				t339_same( 'edit', $qs['action'] ?? '', 'Redirect query action=edit' );
				t339_assert_global_mirror_invariant( 'after create handler' );
			} );
			break;

		case 'handler_create_mode_duplicate_ok':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			$GLOBALS['user_id'] = 2;
			$GLOBALS['user_roles'][1][2] = 'editor';
			$specialContent = 'DE-style "quotes" and \'single\' plus backslash \\ and Unicode ąžuolė — exact copy';
			global $wpdb;
			$wpdb->pdo->exec( $wpdb->prepare( 'UPDATE sagnis_00001_posts SET post_content = %s WHERE ID = %d', $specialContent, $p[1] ) );
			sagnis_multilingual_link_into_cluster( 1, $p[1], 3, $p[3] ); // Source already in cluster with FR blog 3.
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_create_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, 'mode' => 'duplicate', '_wpnonce' => 'nonce-sagnis-multilingual-create-translation',
			), array(), static function () use ( $specialContent, $p ) {
				global $wpdb;
				$target = $wpdb->get_row( "SELECT * FROM sagnis_00002_posts WHERE post_status = 'draft' ORDER BY ID DESC LIMIT 1" );
				t339_check( is_object( $target ), 'Duplicate handler inserted draft on blog 2' );
				if ( ! is_object( $target ) ) { return; }
				t339_same( $specialContent, $target->post_content, 'Duplicate copies post_content byte-for-byte (quotes, backslash, UTF-8 intact)' );
				$lr = t339_link_row_for( 2, (int) $target->ID );
				t339_same( 1, (int) $lr->source_blog_id, 'Duplicate provenance source_blog_id = 1' );
				t339_same( (int) $p[1], (int) $lr->source_post_id, 'Duplicate provenance source_post_id = source post ID' );
				$srcTr = sagnis_multilingual_get_translations( 1, $p[1], array( 'published_only' => false ) );
				t339_same( array( 2, 3 ), array_keys( $srcTr ), 'New German draft joins existing cluster alongside French sibling' );
				t339_assert_global_mirror_invariant( 'after duplicate handler' );
			} );
			break;

		case 'handler_link_existing_bad_nonce':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_link_existing', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, 'existing_post_id' => $p[2], '_wpnonce' => 'forged',
			), array( 'wp_die' => 403, 'zero_changes' => true ) );
			break;

		case 'handler_link_existing_bad_cap':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			$GLOBALS['user_id'] = 3;
			$GLOBALS['user_roles'][1][3] = 'contributor';
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_link_existing', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, 'existing_post_id' => $p[2], '_wpnonce' => 'nonce-sagnis-multilingual-link-existing',
			), array( 'zero_changes' => true ), static function () {
				t339_check( ! is_user_member_of_blog( 3, 2 ), 'Bad-cap Link existing attempt granted no target blog membership' );
			} );
			break;

		case 'handler_link_existing_ok':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			$GLOBALS['user_id'] = 2;
			$GLOBALS['user_roles'][1][2] = 'editor';
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_link_existing', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, 'existing_post_id' => (string) $p[2], 'existing_post_id_manual' => '', '_wpnonce' => 'nonce-sagnis-multilingual-link-existing',
			), array(), static function () use ( $p ) {
				$l1 = t339_link_row_for( 1, $p[1] );
				$l2 = t339_link_row_for( 2, $p[2] );
				t339_check( is_object( $l1 ) && is_object( $l2 ) && $l1->group_uuid === $l2->group_uuid, 'Link existing handler linked both existing posts into one cluster' );
				t339_same( '', (string) $l2->source_blog_id, 'Link existing provenance source_blog_id is NULL (posts not modified)' );
				t339_same( '', (string) $l2->source_post_id, 'Link existing provenance source_post_id is NULL' );
				switch_to_blog( 2 ); $t = get_post( $p[2] ); restore_current_blog();
				t339_same( 'DE Alpha', $t->post_title, 'Link existing left target post title unmodified' );
				t339_same( 'publish', $t->post_status, 'Link existing left target post status unmodified' );
				$pu = wp_parse_url( (string) $GLOBALS['redirect_url'] );
				parse_str( (string) ( $pu['query'] ?? '' ), $qs );
				t339_same( '/wp-admin/post.php', $pu['path'], 'Link existing redirects back to source editor URL on blog 1' );
				t339_same( (string) $p[1], (string) ( $qs['post'] ?? '' ), 'Link existing redirect carries source post ID' );
				t339_assert_global_mirror_invariant( 'after link existing handler' );
			} );
			break;

		case 'handler_unlink_bad_nonce':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			sagnis_multilingual_link_into_cluster( 1, $p[1], 2, $p[2] );
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_unlink_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, '_wpnonce' => 'bad-nonce',
			), array( 'wp_die' => 403, 'zero_changes' => true ) );
			break;

		case 'handler_unlink_bad_cap':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			sagnis_multilingual_link_into_cluster( 1, $p[1], 2, $p[2] );
			$GLOBALS['user_id'] = 3;
			$GLOBALS['user_roles'][1][3] = 'contributor';
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_unlink_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, '_wpnonce' => 'nonce-sagnis-multilingual-unlink-translation',
			), array( 'zero_changes' => true ) );
			break;

		case 'handler_unlink_ok':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			sagnis_multilingual_link_posts( array( 1 => $p[1], 2 => $p[2], 3 => $p[3] ), 'manual' );
			$GLOBALS['user_id'] = 2;
			$GLOBALS['user_roles'][1][2] = 'editor';
			$GLOBALS['user_roles'][2][2] = 'editor';
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_unlink_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, '_wpnonce' => 'nonce-sagnis-multilingual-unlink-translation',
			), array(), static function () use ( $p ) {
				t339_same( null, t339_link_row_for( 2, $p[2] ), 'Editor handler unlinked target blog 2 row' );
				$tr1 = sagnis_multilingual_get_translations( 1, $p[1], array( 'published_only' => false ) );
				t339_same( array( 3 ), array_keys( $tr1 ), 'Editor unlink of 3-member cluster leaves remaining 2 members linked' );
				t339_assert_global_mirror_invariant( 'after editor handler 3-member unlink' );
			} );
			break;

		case 'handler_unlink_2member_singleton':
			$w = t339_provision_two_groups(); $p = $w['posts'];
			$pair = sagnis_multilingual_link_into_cluster( 1, $p[1], 2, $p[2] );
			$uuid = (string) $pair['group_uuid'];
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_unlink_translation', array(
				'source_blog_id' => 1, 'source_post_id' => $p[1], 'target_blog_id' => 2, '_wpnonce' => 'nonce-sagnis-multilingual-unlink-translation',
			), array(), static function () use ( $p, $uuid ) {
				t339_same( null, t339_link_row_for( 2, $p[2] ), '2-member editor unlink removed target link row' );
				t339_same( array(), t339_mirror_values( 2, $p[2] ), '2-member editor unlink removed target mirror postmeta' );
				$solo = t339_link_row_for( 1, $p[1] );
				t339_check( is_object( $solo ) && $uuid === (string) $solo->group_uuid, '2-member editor unlink leaves inert singleton link row with original UUID' );
				t339_same( array( $uuid ), t339_mirror_values( 1, $p[1] ), 'Inert singleton link row mirror postmeta matches UUID exactly 1:1' );
				t339_same( array(), sagnis_multilingual_get_translations( 1, $p[1] ), 'Inert singleton row has zero visible siblings' );
				t339_assert_global_mirror_invariant( 'after editor handler 2-member singleton unlink' );
			} );
			break;

		case 'handler_switcher_bad_nonce':
			t339_provision_two_groups();
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_switcher_settings', array(
				'switcher_auto' => 'none', 'fallback_mode' => 'omit', '_wpnonce' => 'wrong-nonce',
			), array( 'wp_die' => 403, 'zero_changes' => true ) );
			break;

		case 'handler_switcher_bad_cap':
			t339_provision_two_groups();
			$GLOBALS['user_id'] = 2;
			$GLOBALS['user_roles'][1][2] = 'editor';
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_switcher_settings', array(
				'switcher_auto' => 'none', 'fallback_mode' => 'omit', '_wpnonce' => 'nonce-sagnis-multilingual-switcher-settings',
			), array( 'wp_die' => 403, 'zero_changes' => true ) );
			break;

		case 'handler_switcher_good':
			t339_provision_two_groups();
			t339_run_handler_mode( 'admin_post_sagnis_multilingual_switcher_settings', array(
				'switcher_auto' => 'none', 'fallback_mode' => 'omit', '_wpnonce' => 'nonce-sagnis-multilingual-switcher-settings',
			), array(), static function () {
				t339_same( 'none', get_site_option( 'sagnis_multilingual_switcher_auto' ), '#337 settings handler persisted switcher_auto = none' );
				t339_same( 'omit', get_site_option( 'sagnis_multilingual_fallback_mode' ), '#337 settings handler persisted fallback_mode = omit' );
				t339_same( 'http://example.test/wp-admin/network/settings.php?page=sagnis-multilingual', $GLOBALS['redirect_url'], 'Switcher settings handler redirects back to Network Multilingual page' );
			} );
			break;

		default:
			$GLOBALS['t339_failures'][] = 'Unknown child mode: ' . $mode;
			break;
	}

	// Non-handler inline modes exit via shutdown function (which emits JSON and exit status).
	exit( 0 );
}

// ---------------------------------------------------------------------------
// Parent orchestrator.
// ---------------------------------------------------------------------------
$modes = array(
	'alpha10_defaults',
	'bootstrap_no_wp_network',
	'cookie_sso_optout',
	'cookie_sso_enabled',
	'cross_flow',
	'negative_api',
	'permalink_and_unlink',
	'admin_cards_together',
	'handler_create_bad_nonce',
	'handler_create_bad_cap',
	'handler_create_mode_create_ok',
	'handler_create_mode_duplicate_ok',
	'handler_link_existing_bad_nonce',
	'handler_link_existing_bad_cap',
	'handler_link_existing_ok',
	'handler_unlink_bad_nonce',
	'handler_unlink_bad_cap',
	'handler_unlink_ok',
	'handler_unlink_2member_singleton',
	'handler_switcher_bad_nonce',
	'handler_switcher_bad_cap',
	'handler_switcher_good',
);

$total    = 0;
$failures = array();

foreach ( $modes as $m ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --mode=' . escapeshellarg( $m ) . ' 2>&1';
	$lines = array();
	$rc = 0;
	exec( $cmd, $lines, $rc );
	$out = implode( "\n", $lines );
	$marker = '===T339JSON===';
	$pos = strrpos( $out, $marker );
	$parsed = false !== $pos ? json_decode( trim( substr( $out, $pos + strlen( $marker ) ) ), true ) : null;
	if ( ! is_array( $parsed ) ) {
		$failures[] = "Mode {$m} did not emit JSON summary (exit {$rc}):\n{$out}";
		continue;
	}
	$total += (int) ( $parsed['assertions'] ?? 0 );
	if ( 0 !== $rc || ! empty( $parsed['failures'] ) ) {
		$f = implode( "\n  - ", (array) ( $parsed['failures'] ?? array() ) );
		$failures[] = "Mode {$m} failed (exit {$rc}):\n  - {$f}\nRaw tail:\n" . substr( $out, max( 0, $pos - 300 ), 600 );
	}
}

$parent_check = static function ( $cond, $msg ) use ( &$total, &$failures ) {
	++$total;
	if ( ! $cond ) { $failures[] = 'Parent check failed: ' . $msg; }
};

$pkg = json_decode( (string) file_get_contents( $root . '/package.json' ), true );
$ts  = (string) ( $pkg['scripts']['test:sagnis'] ?? '' );
$parent_check( 1 === substr_count( $ts, 'php tests/sagnis/issue339-tests.php' ), 'package.json test:sagnis contains issue339-tests.php exactly once (position-independent)' );
foreach ( array( 'issue75-tests.php', 'issue331-perf-tests.php', 'issue333-structure-tests.php', 'issue335-tests.php', 'issue336-tests.php', 'issue337-tests.php', 'issue338-tests.php', 'release-workflow-tests.php', 'brand-tests.php' ) as $must ) {
	$parent_check( false !== strpos( $ts, 'php tests/sagnis/' . $must ), "package.json test:sagnis preserves existing suite {$must}" );
}
$n_suite_scripts = preg_match_all( '/php (tests\/sagnis\/[^\s&]+\.php)/', $ts, $mm );
$parent_check( $n_suite_scripts > 50 && count( array_unique( $mm[1] ) ) === count( $mm[1] ), 'test:sagnis preserves its full non-duplicated list of PHP issue suites (no dropped or duplicated suites)' );
foreach ( array_unique( $mm[1] ) as $script_rel ) {
	$parent_check( is_file( $root . '/' . $script_rel ), 'Every PHP suite referenced in test:sagnis exists on disk: ' . $script_rel );
}

exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/tools/i18n/make-pot.php' ) . ' --check 2>&1', $pot_lines, $pot_rc );
$parent_check( 0 === $pot_rc, 'php tools/i18n/make-pot.php --check exits 0 with zero diff to languages/: ' . implode( ' ', $pot_lines ) );

$patch_files = glob( $root . '/patches/core/*.patch' );
$parent_check( is_array( $patch_files ) && 13 === count( $patch_files ), '13 surviving core patch files present unchanged in count' );

$arch_doc = (string) file_get_contents( $root . '/docs/architecture.md' );
foreach ( array( 'multilingual.php', 'multilingual-links.php', 'multilingual-routing.php', 'multilingual-integrations.php', 'multilingual-admin.php' ) as $mod_file ) {
	$parent_check( false !== strpos( $arch_doc, $mod_file ), "docs/architecture.md module map lists {$mod_file}" );
}

if ( ! empty( $failures ) ) {
	fwrite( STDERR, "FAIL issue #339 tests (" . count( $failures ) . " failing checks/modes):\n" . implode( "\n", $failures ) . "\n" );
	exit( 1 );
}

echo "Sagnis issue #339 cross-ticket integration tests passed ({$total} assertions across " . count( $modes ) . " isolated child modes + parent checks).\n";
exit( 0 );
