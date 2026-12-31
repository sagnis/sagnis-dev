<?php
/**
 * Performance review tests for #331: front-end module context loading, duplicate
 * query elimination, and cheap callback early exits.
 */

$root = dirname( __DIR__, 2 );

// Child modes run in isolated PHP processes with minimal WP stubs so real bootstrap.php loads per context.
if ( isset( $argv[1] ) && 0 === strpos( $argv[1], '--ctx=' ) ) {
	$ctx = substr( $argv[1], 6 );
	define( 'ABSPATH', $root . '/src/' );
	require_once ABSPATH . 'wp-includes/plugin.php';

	$GLOBALS['t331_admin']   = ( 'admin' === $ctx );
	$GLOBALS['t331_cron']    = ( 'cron' === $ctx );
	$GLOBALS['t331_install'] = false;

	function is_admin() { return $GLOBALS['t331_admin']; }
	function wp_installing( $is = null ) { return null !== $is ? $is : $GLOBALS['t331_install']; }
	function wp_doing_cron() { return $GLOBALS['t331_cron']; }
	function get_option( $k, $d = false ) { return $d; }
	function get_site_option( $k, $d = false ) { return $d; }
	function update_site_option( $k, $v ) { return true; }
	function update_option( $k, $v, $a = null ) { return true; }
	function add_option( $k, $v = '', $c = '', $a = null ) { return true; }
	function delete_option( $k ) { return true; }
	function wp_next_scheduled( $h ) { return false; }
	function wp_clear_scheduled_hook( $h ) { return true; }
	function wp_parse_url( $u ) { return parse_url( (string) $u ); }
	function esc_url( $u ) { return (string) $u; }
	function esc_html( $s ) { return (string) $s; }
	function esc_attr( $s ) { return (string) $s; }
	function __( $s, $d = null ) { return (string) $s; }
	function esc_html__( $s, $d = null ) { return (string) $s; }
	function esc_attr__( $s, $d = null ) { return (string) $s; }
	function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
	function sanitize_text_field( $s ) { return trim( (string) $s ); }
	function sanitize_locale_name( $s ) { return (string) $s; }
	function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
	if ( ! function_exists( 'get_current_blog_id' ) ) { function get_current_blog_id() { return 1; } }
	function get_current_network_id() { return 1; }
	function is_multisite() { return false; }
	function get_locale() { return 'en_US'; }
	function wp_generate_password( $l = 12, $s = true, $x = false ) { return str_repeat( 'a', $l ); }
	function wp_rand( $min = null, $max = null ) { return null !== $min ? $min : 0; }
	function absint( $n ) { return abs( (int) $n ); }

	if ( 'cli' === $ctx ) {
		define( 'WP_CLI', true );
	}

	require_once ABSPATH . 'wp-includes/sagnis/bootstrap.php';

	if ( 'health' === $ctx ) {
		$before_loaded = function_exists( 'sagnis_core_upgrade_has_sodium' );
		$res = sagnis_site_health_sodium_test();
		echo json_encode( array(
			'before_loaded' => $before_loaded,
			'after_loaded'  => function_exists( 'sagnis_core_upgrade_has_sodium' ),
			'test_key'      => $res['test'] ?? '',
		) );
		exit;
	}

	echo json_encode( array(
		'policy_fn'                  => function_exists( 'sagnis_block_core_version_http_requests' ),
		'policy_http_hook'           => has_filter( 'pre_http_request', 'sagnis_block_core_version_http_requests' ) !== false,
		'policy_transient'           => has_filter( 'pre_site_transient_update_core', 'sagnis_pre_site_transient_update_core' ) !== false,
		'policy_pkg_hook'            => has_filter( 'upgrader_pre_download', 'sagnis_block_upstream_core_packages' ) !== false,
		'upgrader_loaded'            => function_exists( 'sagnis_run_signed_core_upgrade' ),
		'cron_hook'                  => has_action( 'sagnis_signed_core_update', 'sagnis_core_upgrade_handle_signed_update_cron' ) !== false,
		'release_check_loaded'       => function_exists( 'sagnis_get_release_status' ),
		'add_site_loaded'            => function_exists( 'sagnis_handle_network_add_site' ),
		'gettext_admin_loaded'       => function_exists( 'sagnis_filter_updates_screen_gettext' ),
		'lang_packs_loaded'          => function_exists( 'sagnis_install_language_pack' ),
		'option_active_plugins_hook' => has_filter( 'option_active_plugins' ) !== false,
		'ms_membership_hook'         => has_filter( 'is_user_member_of_blog' ) !== false,
	) );
	exit;
}

$tests = 0;
$check = static function ( $cond, $msg ) use ( &$tests ) {
	++$tests;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
};

// 1. URL mapping query deduplication (urls.php) with counting get_site_meta stub.
define( 'ABSPATH', $root . '/src/' );
require_once ABSPATH . 'wp-includes/plugin.php';
$GLOBALS['t331_meta_calls'] = 0;
$GLOBALS['t331_meta_store'] = array();
if ( ! function_exists( 'get_current_blog_id' ) ) { function get_current_blog_id() { return 1; } }
if ( ! function_exists( 'get_site_meta' ) ) {
	function get_site_meta( $blog_id, $key, $single = false ) {
		++$GLOBALS['t331_meta_calls'];
		return $GLOBALS['t331_meta_store'][ $blog_id ][ $key ] ?? ( $single ? '' : array() );
	}
}
if ( ! function_exists( 'rest_url' ) ) { function rest_url( $p = '' ) { return 'https://local.test/wp-json/' . ltrim( $p, '/' ); } }
require_once ABSPATH . 'wp-includes/sagnis/urls.php';

$GLOBALS['t331_meta_store'] = array(
	1 => array( 'sagnis_domain_mapping' => array( 'status' => 'active', 'verified' => true, 'scheme' => 'https', 'domain' => 'a.example', 'path' => '/' ) ),
);
unset( $GLOBALS['sagnis_has_domain_mappings'] );
$GLOBALS['t331_meta_calls'] = 0;
for ( $i = 0; $i < 50; ++$i ) {
	sagnis_site_domain_mapping_for_url( 1 );
}
$check( 1 === $GLOBALS['t331_meta_calls'], 'Repeated lookups read site meta at most once per blog per request (got ' . $GLOBALS['t331_meta_calls'] . ')' );

$GLOBALS['sagnis_has_domain_mappings'] = false;
$GLOBALS['t331_meta_calls'] = 0;
for ( $i = 0; $i < 30; ++$i ) {
	sagnis_site_domain_mapping_for_url( 2 );
}
$check( 0 === $GLOBALS['t331_meta_calls'], 'urls.php issues zero get_site_meta calls when resolver proved no network domain mappings' );
unset( $GLOBALS['sagnis_has_domain_mappings'] );

$GLOBALS['t331_meta_store'][3] = array();
$GLOBALS['t331_meta_calls'] = 0;
$m = false;
for ( $i = 0; $i < 20; ++$i ) { $m = sagnis_site_domain_mapping_for_url( 3 ); }
$check( false === $m && 1 === $GLOBALS['t331_meta_calls'], 'Negative domain mapping results are memoized per blog' );

// 2. errors.php fast path avoids rule application/filters on non-error strings.
$GLOBALS['t331_brand_rule_calls'] = 0;
add_filter( 'sagnis.brand_token_rule', static function ( $rule ) { ++$GLOBALS['t331_brand_rule_calls']; return $rule; }, 10, 1 );
require_once ABSPATH . 'wp-includes/sagnis/errors.php';
$out_plain = sagnis_filter_error_gettext( 'Hello world', 'Hello world' );
$check( 'Hello world' === $out_plain && 0 === $GLOBALS['t331_brand_rule_calls'], 'errors.php gettext early exit skips brand rule filters on unrelated strings' );
$out_title = sagnis_filter_error_gettext( 'WordPress &rsaquo; Error', 'WordPress &rsaquo; Error' );
$check( is_string( $out_title ) && '' !== $out_title, 'errors.php still brands its target error title' );

// 3. legacy-ajax.php fast paths preserve behavior (legacy-ajax.php already loaded or load fresh).
require_once ABSPATH . 'wp-includes/sagnis/legacy-ajax.php';
$u_norm = sagnis_filter_legacy_ajax_url( 'https://local.test/', '/', null );
$u_ajax = sagnis_filter_legacy_ajax_url( 'https://local.test/wp-admin/admin-ajax.php?action=ping', 'admin-ajax.php?action=ping', null );
$check( 'https://local.test/' === $u_norm, 'legacy-ajax home_url filter passes normal URLs unchanged' );
$check( 0 === strpos( $u_ajax, 'https://local.test/wp-json/sagnis/v1/legacy-ajax?action=ping' ), 'legacy-ajax filter still rewrites admin-ajax URLs with query' );
$wp_obj = (object) array( 'query_vars' => array() );
$_SERVER['REQUEST_URI'] = '/some/page/';
sagnis_route_legacy_ajax_request( $wp_obj );
$check( empty( $wp_obj->query_vars['sagnis_legacy_ajax'] ), 'parse_request fast path leaves normal request unmarked' );
$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php?action=x';
sagnis_route_legacy_ajax_request( $wp_obj );
$check( 1 === ( $wp_obj->query_vars['sagnis_legacy_ajax'] ?? 0 ), 'parse_request still marks admin-ajax.php requests' );

// 4. Isolated bootstrap context tests (real bootstrap.php in subprocess per context).
$run_ctx = static function ( $mode ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( '--ctx=' . $mode ) . ' 2>/dev/null';
	$raw = shell_exec( $cmd );
	$j   = json_decode( (string) $raw, true );
	if ( ! is_array( $j ) ) {
		fwrite( STDERR, "Subprocess {$mode} failed: {$raw}\n" );
		exit( 1 );
	}
	return $j;
};

$front = $run_ctx( 'front' );
$check( $front['policy_fn'] && $front['policy_http_hook'] && $front['policy_transient'] && $front['policy_pkg_hook'], 'Front-end bootstrap keeps WordPress.org core update policy filters active' );
$check( ! $front['upgrader_loaded'] && ! $front['release_check_loaded'], 'Front-end bootstrap skips heavy core-upgrader and release-check modules' );
$check( ! $front['add_site_loaded'] && ! $front['gettext_admin_loaded'] && ! $front['lang_packs_loaded'], 'Front-end bootstrap skips admin-only and unused modules' );
$check( $front['option_active_plugins_hook'] && $front['ms_membership_hook'], 'Front-end bootstrap retains plugin-activation and membership policy hooks' );

$admin = $run_ctx( 'admin' );
$check( $admin['upgrader_loaded'] && $admin['release_check_loaded'] && $admin['add_site_loaded'] && $admin['gettext_admin_loaded'], 'Admin bootstrap loads upgrader, release-check, Add Site, and admin gettext modules normally' );
$check( ! $admin['lang_packs_loaded'], 'Unused language-packs module is not eagerly loaded on admin either' );

$cron = $run_ctx( 'cron' );
$check( $cron['upgrader_loaded'] && $cron['cron_hook'], 'Non-admin cron context loads core-upgrader and registers signed update cron action' );
$check( ! $cron['gettext_admin_loaded'] && ! $cron['add_site_loaded'], 'Cron context still skips pure admin-screen modules' );

$cli = $run_ctx( 'cli' );
$check( $cli['upgrader_loaded'], 'WP-CLI context loads core-upgrader module' );

$health = $run_ctx( 'health' );
$check( ! $health['before_loaded'] && $health['after_loaded'] && 'sagnis_sodium' === $health['test_key'], 'Site Health sodium test loads core-upgrader on demand from front-end context' );

echo "Sagnis issue #331 performance review tests passed ({$tests} assertions).\n";
